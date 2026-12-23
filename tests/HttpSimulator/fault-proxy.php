<?php

/**
 * TCP relay between the application and the disposable SQL Server. It reads only packet
 * types and statement text (login-only encryption), to cut a connection at an exact moment.
 *
 * php fault-proxy.php <listen> <target> <dir>;  rules come from <dir>/fault.json:
 *   {"needle":"text in a statement","at":"commit","when":"before|after","times":1}
 *   {"needle":"text in a statement","at":"statement","times":1}   cut instead of forwarding it
 *   {"down":true}      refuse and drop everything
 * Every cut is appended to <dir>/fault.log.
 */

[, $listen, $target, $dir] = $argv;
if (! is_file("$dir/SIMULATOR")) {
    exit(1);
}
$server = stream_socket_server("tcp://127.0.0.1:$listen", $no, $err) ?: exit($err);
$links = [];
$rule = [];
$seen = '';
$close = function (int $i) use (&$links): void {
    @fclose($links[$i]['c']);
    @fclose($links[$i]['s']);
    unset($links[$i]);
};
$spend = function () use (&$rule, $dir): void {
    if (--$rule['times'] <= 0) {
        $rule = [];
    }
    file_put_contents("$dir/fault.log", "cut\n", FILE_APPEND);
};
/** One complete client packet, or null. TLS records occur only while signing in. */
$packet = function (string &$b): ?string {
    if (strlen($b) < 8) {
        return null;
    }
    $n = match (true) {
        in_array(ord($b[0]), [0x14, 0x15, 0x16, 0x17], true) => 5 + unpack('n', $b, 3)[1],
        $b[0] === 'S' => unpack('V', $b, 4)[1], // MARS (on by default in pdo_sqlsrv) wraps every packet
        default => unpack('n', $b, 2)[1],
    };
    if (strlen($b) < $n) {
        return null;
    }
    [$p, $b] = [substr($b, 0, $n), substr($b, $n)];

    return $p;
};
while (true) {
    $raw = (string) @file_get_contents("$dir/fault.json");
    if ($raw !== $seen) {
        $seen = $raw;
        $rule = json_decode($raw, true) ?: [];
        foreach ($links as $i => $_) {
            $links[$i]['hit'] = false;
        }
    }
    if (! empty($rule['down'])) {
        foreach (array_keys($links) as $i) {
            $close($i);
        }
    }
    $read = [$server];
    foreach ($links as $l) {
        array_push($read, $l['c'], $l['s']);
    }
    $w = $e = null;
    if (! @stream_select($read, $w, $e, 0, 20000)) {
        continue;
    }
    if (in_array($server, $read, true) && ($c = @stream_socket_accept($server, 0))) {
        $s = empty($rule['down']) ? @stream_socket_client("tcp://127.0.0.1:$target", $no, $err, 5) : false;
        if ($s) {
            stream_set_blocking($c, false);
            $links[] = ['c' => $c, 's' => $s, 'buf' => '', 'hit' => false, 'cut' => false];
        } else {
            fclose($c);
        }
    }
    foreach (array_keys($links) as $i) {
        if (in_array($links[$i]['s'], $read, true)) {
            $data = @fread($links[$i]['s'], 65536);
            if ($data === '' || $data === false) {
                $close($i);
                continue;
            }
            if ($links[$i]['cut']) {
                $spend(); // the server has answered the commit; the application never hears it
                $close($i);
                continue;
            }
            stream_set_blocking($links[$i]['c'], true);
            @fwrite($links[$i]['c'], $data);
            stream_set_blocking($links[$i]['c'], false);
        }
        if (! isset($links[$i]) || ! in_array($links[$i]['c'], $read, true)) {
            continue;
        }
        $data = @fread($links[$i]['c'], 65536);
        if ($data === '' || $data === false) {
            $close($i);
            continue;
        }
        $links[$i]['buf'] .= $data;
        while (isset($links[$i]) && ($p = $packet($links[$i]['buf'])) !== null) {
            $tds = $p[0] === 'S' ? substr($p, 16) : $p;
            $type = $tds === '' ? 0 : ord($tds[0]);
            $commit = false;
            if ($rule && isset($rule['needle']) && in_array($type, [0x01, 0x03, 0x0E], true)) {
                $text = $type === 0x0E ? '' : str_replace("\0", '', $tds);
                if ($type === 0x0E) {
                    $body = substr($tds, 8);
                    $kind = unpack('v', $body, unpack('V', $body)[1])[1];
                    $commit = $kind === 7;
                    if ($kind === 8) {
                        $links[$i]['hit'] = false;
                    }
                } elseif (stripos($text, 'COMMIT TRAN') !== false) {
                    $commit = true;
                } elseif (stripos($text, 'ROLLBACK TRAN') !== false) {
                    $links[$i]['hit'] = false;
                }
                if (stripos($text, $rule['needle']) !== false) {
                    if ($rule['at'] === 'statement') {
                        $spend();
                        $close($i);
                        continue;
                    }
                    $links[$i]['hit'] = true;
                }
            }
            if ($commit && $links[$i]['hit']) {
                if ($rule['when'] === 'before') {
                    $spend();
                    $close($i);
                    continue;
                }
                $links[$i]['cut'] = true;
            }
            if ($commit) {
                $links[$i]['hit'] = false;
            }
            @fwrite($links[$i]['s'], $p);
        }
    }
}
