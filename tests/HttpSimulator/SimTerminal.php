<?php

namespace Tests\HttpSimulator;

/**
 * Minimal PUSH 2.x terminal speaking plain HTTP/1.1 over a TCP socket.
 * Its memory is $users / $prints, so a test can check what was really stored
 * instead of trusting the acknowledgement. Behaviour switches model the
 * firmware differences reported for real terminals; none is a claim about UA300.
 */
final class SimTerminal
{
    public array $users = [];
    public array $prints = [];
    public array $wire = [];
    /** ok | reject | ack_only | silent | corrupt */
    public string $push = 'ok';
    /** Return code for a template query on an empty slot. */
    public int $emptyCode = 0;
    /** null = query supported, otherwise the error code. */
    public ?int $queryError = null;
    public bool $needsUser = true;
    public bool $duplicateAcks = false;
    public string $algorithm = '10';
    public string $token = '';

    public function __construct(public string $serial, private int $port, public string $ip = '203.0.113.10', public string $version = '2.4.1') {}

    public function http(string $method, string $uri, string $body = ''): array
    {
        $s = @stream_socket_client('tcp://127.0.0.1:'.$this->port, $no, $err, 15);
        if (! $s) {
            throw new \RuntimeException("Simulator server unavailable: $err");
        }
        stream_set_timeout($s, 30);
        fwrite($s, "$method $uri HTTP/1.1\r\nHost: at1.superfix.ae\r\nUser-Agent: iClock Proxy/1.09\r\nConnection: close\r\n"
            ."X-Forwarded-For: {$this->ip}\r\nX-Forwarded-Proto: http\r\nContent-Length: ".strlen($body)."\r\n\r\n".$body);
        $raw = stream_get_contents($s);
        fclose($s);
        [$head, $content] = explode("\r\n\r\n", $raw, 2) + ['', ''];
        preg_match('~^HTTP/\S+ (\d+)~', $head, $m);

        return ['status' => (int) ($m[1] ?? 0), 'body' => $content, 'head' => $head];
    }

    private function query(array $extra = []): string
    {
        return http_build_query(['SN' => $this->serial] + ($this->token !== '' ? ['token' => $this->token] : []) + $extra);
    }

    public function handshake(): array
    {
        return $this->http('GET', '/iclock/cdata?'.$this->query(['options' => 'all', 'pushver' => $this->version, 'language' => '69']));
    }

    public function punch(string $pin, string $time): array
    {
        return $this->http('POST', '/iclock/cdata?'.$this->query(['table' => 'ATTLOG', 'Stamp' => '9999']), "$pin\t$time\t0\t1\t0\t0\t0\n");
    }

    public function upload(string $pin, int $fid): array
    {
        $tmp = $this->prints["$pin:$fid"];

        return $this->http('POST', '/iclock/cdata?'.$this->query(['table' => 'OPERLOG', 'OpStamp' => '9999']),
            "FP PIN=$pin\tFID=$fid\tSize=".strlen($tmp)."\tValid=1\tTMP=$tmp\n");
    }

    public function reply(int|string $id, int $code, string $cmd = 'DATA'): array
    {
        return $this->http('POST', '/iclock/devicecmd?'.$this->query(), "ID=$id&Return=$code&CMD=$cmd\n");
    }

    /** One heartbeat: fetch at most one command, run it, acknowledge it. Returns the command or null. */
    public function poll(): ?string
    {
        $info = implode(',', ['Ver 8.0.4.3-sim', count($this->users), count($this->prints), 0, '10.0.0.9', $this->algorithm, 7, 0, 0, '1111']);
        $r = $this->http('GET', '/iclock/getrequest?'.$this->query(['INFO' => $info]));
        if ($r['status'] !== 200) {
            throw new \RuntimeException("Poll refused with {$r['status']}: ".trim($r['body']));
        }
        $line = rtrim($r['body'], "\r\n");
        if (! preg_match('/^C:(\d+):(.+)$/s', $line, $m)) {
            return null;
        }
        $this->wire[] = $line;
        $code = $this->execute($m[2]);
        if ($code !== null) {
            $ack = $this->reply($m[1], $code);
            $this->wire[] = "ACK $code -> HTTP {$ack['status']}";
            if ($this->duplicateAcks) {
                $this->reply($m[1], $code);
            }
        }

        return $m[2];
    }

    private function execute(string $command): ?int
    {
        [$verb, $rest] = preg_match('/^((?:DATA (?:UPDATE|QUERY) \w+)|ENROLL_FP|SET OPTIONS)\s*(.*)$/s', $command, $m) ? [$m[1], $m[2]] : [$command, ''];
        $f = [];
        foreach (explode("\t", $rest) as $pair) {
            [$k, $v] = explode('=', $pair, 2) + ['', ''];
            $f[strtoupper(trim($k))] = $v;
        }
        $slot = ($f['PIN'] ?? '').':'.($f['FID'] ?? '');
        if ($verb === 'DATA QUERY FINGERTMP') {
            if ($this->queryError !== null) {
                return $this->queryError;
            }
            if (isset($f['PIN'], $f['FID'])) {
                if (! isset($this->prints[$slot])) {
                    return $this->emptyCode;
                }
                $this->upload($f['PIN'], (int) $f['FID']);
            } else {
                foreach (array_keys($this->prints) as $key) {
                    $this->upload(...[explode(':', $key)[0], (int) explode(':', $key)[1]]);
                }
            }

            return 0;
        }
        if ($this->push === 'silent') {
            return null;
        }
        if ($verb === 'DATA UPDATE USERINFO') {
            $this->users[$f['PIN']] = $f['NAME'];

            return 0;
        }
        if ($verb === 'DATA UPDATE FINGERTMP') {
            if ($this->push === 'reject' || ($this->needsUser && ! isset($this->users[$f['PIN']]))) {
                return -9;
            }
            if ((int) $f['SIZE'] !== strlen($f['TMP']) && (int) $f['SIZE'] !== strlen((string) base64_decode($f['TMP'], true))) {
                return -9;
            }
            if ($this->push !== 'ack_only') {
                $this->prints[$slot] = $this->push === 'corrupt' ? strrev(rtrim($f['TMP'], '=')).'AA' : $f['TMP'];
            }

            return 0;
        }

        return 0;
    }
}
