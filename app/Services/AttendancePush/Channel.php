<?php

namespace App\Services\AttendancePush;

use RuntimeException;
use Throwable;

/** Offline integration boundary. No automatic registration, transport fallback or command grants. */
final class Channel
{
    private const VERSIONS = ['2.4.0', '2.4.1'];
    private string $stage = 'setup';
    private string $version = '';

    private function __construct(private readonly string $serial, private readonly VendorSession $session) {}
    private function __clone() {}

    public static function start(string $serial, array $approvedSerials, ?VendorSession $session): ?self
    {
        if (!$session || !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $serial)
            || !in_array($serial, $approvedSerials, true)) {
            return null;
        }
        return new self($serial, $session);
    }

    /** Only offer an exact, validated version shared by both ends. */
    public function negotiate(string $deviceVersion): string
    {
        try {
            if ($this->stage !== 'setup' || !in_array($deviceVersion, self::VERSIONS, true)) {
                $this->reject();
            }
            foreach (array_reverse(self::VERSIONS) as $version) {
                if (version_compare($version, $deviceVersion, '<=') && $this->session->supports($this->serial, $version)) {
                    $this->version = $version;
                    $this->stage = 'publickey';
                    return "PushProtVer={$version}\r\n";
                }
            }
        } catch (Throwable) {
            $this->reject();
        }
        $this->reject();
    }

    /** POST /iclock/exchange. Preserve binary-safe text, including literal plus signs. */
    public function exchange(string $serial, string $type, #[\SensitiveParameter] string $body): string
    {
        if ($serial !== $this->serial || $type !== $this->stage || !in_array($type, ['publickey', 'factors'], true)) {
            $this->reject();
        }
        $prefix = $type === 'publickey' ? 'PublicKey=' : 'Factors=';
        if (!str_starts_with($body, $prefix)) {
            $this->reject();
        }
        $value = substr($body, strlen($prefix));
        if (str_ends_with($value, "\r\n")) {
            $value = substr($value, 0, -2);
        }
        $this->checkField($value);
        try {
            $reply = $type === 'publickey'
                ? $this->session->begin($serial, $this->version, $value)
                : $this->session->finish($value);
        } catch (Throwable) {
            $this->reject();
        }
        $this->checkField($reply);
        $this->stage = $type === 'publickey' ? 'factors' : 'exchanged';
        return $prefix.$reply;
    }

    /** Application authorization remains mandatory inside the handler. */
    public function handle(string $serial, string $endpoint, #[\SensitiveParameter] string $packet, callable $handler): string
    {
        if ($this->stage !== 'exchanged' || $serial !== $this->serial || $packet === ''
            || !in_array($endpoint, ['/iclock/cdata', '/iclock/getrequest', '/iclock/devicecmd'], true)) {
            $this->reject();
        }
        try {
            $plaintext = $this->session->open($endpoint, $packet);
            if (!$this->session->verifiedFor($serial, $this->version)) {
                $this->reject();
            }
            $response = $handler($plaintext);
            if (!is_string($response) || !$this->session->verifiedFor($serial, $this->version)) {
                $this->reject();
            }
            $sealed = $this->session->seal($endpoint, $response);
            if ($sealed !== '' && $sealed !== $response) {
                return $sealed;
            }
        } catch (Throwable) {
            $this->reject();
        }
        $this->reject();
    }

    private function checkField(#[\SensitiveParameter] string $value): void
    {
        if ($value === '' || strlen($value) > 16384 || preg_match('/[^!-~]|&/', $value)) {
            $this->reject();
        }
    }

    public function close(): void
    {
        if ($this->stage !== 'closed') {
            $this->stage = 'closed';
            try {
                $this->session->close();
            } catch (Throwable) {
                // The channel stays unusable even if SDK cleanup fails.
            }
        }
    }

    private function reject(): never
    {
        $this->close();
        throw new RuntimeException('PUSH session rejected');
    }
}
