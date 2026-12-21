<?php

namespace App\Services\AttendancePush;

/**
 * One SDK session per terminal and opaque session ID, stored server-side.
 * Implementations must reject expired, replayed or unauthenticated packets.
 * Exchange success alone cannot prove the identity of a terminal.
 */
interface VendorSession
{
    public function supports(string $serial, string $version): bool;
    public function begin(string $serial, string $version, #[\SensitiveParameter] string $publicKey): string;
    public function finish(#[\SensitiveParameter] string $factors): string;
    public function verifiedFor(string $serial, string $version): bool;
    public function open(string $endpoint, #[\SensitiveParameter] string $packet): string;
    public function seal(string $endpoint, #[\SensitiveParameter] string $plaintext): string;
    public function close(): void;
}
