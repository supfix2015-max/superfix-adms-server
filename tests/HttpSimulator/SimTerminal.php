<?php

namespace Tests\HttpSimulator;

/**
 * Minimal PUSH 2.x terminal speaking plain HTTP/1.1 over a TCP socket.
 * Its memory ($users, $prints) is the ground truth the tests compare against.
 *
 * Faults are consumed one per executed command, so a script such as
 * ['lose_command', 'lose_ack'] hits the next two commands. None of this is a
 * claim about how UA300 firmware behaves.
 */
final class SimTerminal
{
    /** @var array<string,array{name:string,pri:int}> */
    public array $users = [];
    /** @var array<string,string> "pin:fid" => template */
    public array $prints = [];
    public array $wire = [];
    public array $faults = [];
    /** Requests held back by a fault, sent by flush(). */
    public array $held = [];
    /** ok | reject | ack_only | corrupt */
    public string $push = 'ok';
    public int $emptyCode = 0;
    /** Commands whose uploads get lost while the reply arrives. */
    public ?\Closure $silent = null;
    /** Reply about a finger that somebody who is there does not have; null = same as emptyCode. A real UA300 says 0. */
    public ?int $noFinger = null;
    public ?int $queryError = null;
    public bool $reportsCounts = true;
    public int $hiddenUsers = 0;
    /** As seen on a real UA300: counts are sent only after a punch or a change, and a user list brings every fingerprint too. */
    public bool $sparse = false;
    /** Reply to a question about one number that is not registered (a real UA300 says 0 and sends nothing), and whether the number is ignored. */
    public int $nobody = 0;
    public bool $ignoresPin = false;
    public bool $due = true;
    public int $batch = 3;
    public string $algorithm = '10';
    public string $firmware = 'Ver 8.0.4.3-sim';
    public string $token = '';
    /** Runs after a command was executed, to model somebody using the terminal meanwhile. */
    public ?\Closure $after = null;
    /** What the person at the scanner does when asked for a finger: ok | walk_away (error reply) | silent (no reply at all). */
    public string $person = 'ok';
    /** Every change of memory made by a server command: [verb, pin, existed before]. */
    public array $writes = [];

    public function __construct(public string $serial, public int $port, public string $ip = '203.0.113.10', public string $version = '2.4.1') {}

    public function user(string $pin, string $name = 'x', int $pri = 0): void
    {
        $this->users[$pin] = ['name' => $name, 'pri' => $pri];
    }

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

    /** The next heartbeat as a request that a test can send several times at once. */
    public function pollRequest(): array
    {
        return ['GET', '/iclock/getrequest?'.$this->query(['INFO' => $this->info()]), '', $this->ip];
    }

    public function ackRequest(int|string $id, int $code = 0): array
    {
        return ['POST', '/iclock/devicecmd?'.$this->query(), "ID=$id&Return=$code&CMD=DATA\n", $this->ip];
    }

    public function uploadRequest(string $body, string $table = 'OPERLOG'): array
    {
        return ['POST', '/iclock/cdata?'.$this->query(['table' => $table] + ($table === 'ATTLOG' ? ['Stamp' => '9999'] : ['OpStamp' => '9999'])), $body, $this->ip];
    }

    public function handshake(): array
    {
        return $this->http('GET', '/iclock/cdata?'.$this->query(['options' => 'all', 'pushver' => $this->version, 'language' => '69']));
    }

    public function punch(string $pin, string $time): array
    {
        $this->due = true;

        return $this->http('POST', '/iclock/cdata?'.$this->query(['table' => 'ATTLOG', 'Stamp' => '9999']), "$pin\t$time\t0\t1\t0\t0\t0\n");
    }

    private function post(string $table, string $body): array
    {
        return $this->http('POST', '/iclock/cdata?'.$this->query(['table' => $table, 'OpStamp' => '9999']), $body);
    }

    public function printLine(string $pin, int|string $fid, ?string $tmp = null): string
    {
        $tmp ??= $this->prints["$pin:$fid"];

        return "FP PIN=$pin\tFID=$fid\tSize=".strlen($tmp)."\tValid=1\tTMP=$tmp\n";
    }

    public function userLine(string $pin): string
    {
        return "USER PIN=$pin\tName={$this->users[$pin]['name']}\tPri={$this->users[$pin]['pri']}\tPasswd=SIMSECRET\tCard=\tGrp=1\tTZ=0000000000000000\n";
    }

    public function upload(string $pin, int $fid): array
    {
        return $this->post('OPERLOG', $this->printLine($pin, $fid));
    }

    public function reply(int|string $id, int $code, string $cmd = 'DATA'): array
    {
        return $this->http('POST', '/iclock/devicecmd?'.$this->query(), "ID=$id&Return=$code&CMD=$cmd\n");
    }

    public function info(): string
    {
        return implode(',', [$this->firmware, count($this->users) + $this->hiddenUsers, count($this->prints), 0, '10.0.0.9', $this->algorithm, 7, 0, 0, '1111']);
    }

    /** One heartbeat: fetch at most one command, run it, upload, acknowledge. Returns the command or null. */
    public function poll(): ?string
    {
        $r = $this->http('GET', '/iclock/getrequest?'.$this->query($this->reportsCounts && (! $this->sparse || $this->due) ? ['INFO' => $this->info()] : []));
        $this->due = false;
        if ($r['status'] !== 200) {
            throw new \RuntimeException("Poll refused with {$r['status']}: ".substr(trim(strip_tags($r['body'])), 0, 80));
        }

        return $this->receive($r['body']);
    }

    /** Runs the command in a heartbeat response. */
    public function receive(string $body): ?string
    {
        if (! preg_match('/^C:(\d+):(.+)$/s', rtrim($body, "\r\n"), $m)) {
            return null;
        }
        $fault = array_shift($this->faults) ?? '';
        if ($this->silent && ($this->silent)($m[2])) {
            $fault = 'lose_upload';
        }
        $this->wire[] = ($fault ? "[$fault] " : '').rtrim($body, "\r\n");
        if ($fault === 'lose_command') {
            return $m[2];
        }
        [$code, $uploads] = $this->execute($m[2]);
        if ($code === PHP_INT_MIN) {
            return $m[2];
        }
        $ack = ['reply', [$m[1], $code]];
        $sends = array_map(fn ($u) => ['post', $u], $uploads);
        $all = match ($fault) {
            'lose_ack' => $sends,
            'lose_upload' => [$ack],
            'lose_one_upload' => [...array_slice($sends, 1), $ack],
            'lose_both' => [],
            'ack_first' => [$ack, ...$sends],
            'duplicate' => [...$sends, ...$sends, $ack, $ack],
            'late_upload', 'late_ack', 'late_both' => [],
            default => [...$sends, $ack],
        };
        if ($fault === 'late_upload') {
            [$all, $this->held] = [[$ack], [...$this->held, ...$sends]];
        } elseif ($fault === 'late_ack') {
            [$all, $this->held] = [$sends, [...$this->held, $ack]];
        } elseif ($fault === 'late_both') {
            $this->held = [...$this->held, ...$sends, $ack];
        }
        foreach ($all as [$method, $args]) {
            $this->$method(...$args);
        }
        if ($this->after) {
            ($this->after)($m[2], $this);
        }

        return $m[2];
    }

    public function flush(): void
    {
        [$held, $this->held] = [$this->held, []];
        foreach ($held as [$method, $args]) {
            $this->$method(...$args);
        }
    }

    /** @return array{int,list<array{string,string}>} reply code and uploads, not yet sent */
    public function execute(string $command): array
    {
        [$verb, $rest] = preg_match('/^((?:DATA (?:UPDATE|QUERY) \w+)|ENROLL_FP|SET OPTIONS)\s*(.*)$/s', $command, $m) ? [$m[1], $m[2]] : [$command, ''];
        $f = [];
        foreach (explode("\t", $rest) as $pair) {
            [$k, $v] = explode('=', $pair, 2) + ['', ''];
            $f[strtoupper(trim($k))] = $v;
        }
        $slot = ($f['PIN'] ?? '').':'.($f['FID'] ?? '');
        if ($verb === 'DATA QUERY USERINFO' && isset($f['PIN']) && ! $this->ignoresPin) {
            $lines = isset($this->users[$f['PIN']]) ? [$this->userLine($f['PIN'])] : [];
            if ($lines && $this->sparse) {
                $lines = [...$lines, ...array_map(fn ($k) => $this->printLine(...explode(':', (string) $k)), array_filter(array_keys($this->prints), fn ($k) => str_starts_with((string) $k, $f['PIN'].':')))];
            }

            return $lines ? [0, [['OPERLOG', implode('', $lines)]]] : [$this->nobody, []];
        }
        if ($verb === 'DATA QUERY USERINFO') {
            $lines = array_map(fn ($pin) => $this->userLine((string) $pin), array_keys($this->users));

            if ($this->sparse) {
                $lines = [...$lines, ...array_map(fn ($k) => $this->printLine(...explode(':', (string) $k)), array_keys($this->prints))];
            }

            return [0, array_map(fn ($b) => ['OPERLOG', implode('', $b)], array_chunk($lines, $this->batch))];
        }
        if ($verb === 'DATA QUERY FINGERTMP') {
            if ($this->queryError !== null) {
                return [$this->queryError, []];
            }
            if (isset($f['PIN'], $f['FID'])) {
                return isset($this->prints[$slot]) ? [0, [['OPERLOG', $this->printLine($f['PIN'], $f['FID'])]]] : [isset($this->users[$f['PIN']]) ? $this->noFinger ?? $this->emptyCode : $this->emptyCode, []];
            }

            return [0, array_map(fn ($k) => ['OPERLOG', $this->printLine(...explode(':', (string) $k))], array_keys($this->prints))];
        }
        if ($verb === 'ENROLL_FP') {
            if ($this->person === 'silent') {
                return [PHP_INT_MIN, []];
            }
            if ($this->person !== 'ok' || ! isset($this->users[$f['PIN']]) || (isset($this->prints[$slot]) && $f['OVERWRITE'] !== '1')) {
                return [-4, []];
            }
            $this->writes[] = ['ENROLL_FP', $slot, isset($this->prints[$slot])];
            $this->prints[$slot] = Harness::template(5000 + count($this->writes));

            return [0, [['OPERLOG', $this->printLine($f['PIN'], $f['FID'])]]];
        }
        if ($verb === 'DATA UPDATE USERINFO') {
            $this->due = true;
            $this->writes[] = ['USERINFO', $f['PIN'], isset($this->users[$f['PIN']])];
            $this->users[$f['PIN']] = ['name' => $f['NAME'], 'pri' => (int) $f['PRI']];

            return [0, []];
        }
        if ($verb === 'DATA UPDATE FINGERTMP') {
            $this->due = true;
            $this->writes[] = ['FINGERTMP', $slot, isset($this->prints[$slot])];
            if ($this->push === 'reject' || ! isset($this->users[$f['PIN']]) || (int) $f['SIZE'] !== strlen($f['TMP'])) {
                return [-9, []];
            }
            if ($this->push !== 'ack_only') {
                $this->prints[$slot] = $this->push === 'corrupt' ? base64_encode(strrev((string) base64_decode($f['TMP']))) : $f['TMP'];
            }

            return [0, []];
        }

        return [0, []];
    }
}
