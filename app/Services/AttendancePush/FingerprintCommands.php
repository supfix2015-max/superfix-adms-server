<?php

declare(strict_types=1);

namespace App\Services\AttendancePush;

use InvalidArgumentException;

/** Wire formatting only. Authorization, slot checks and delivery stay with the caller. */
final class FingerprintCommands
{
    public static function enroll(int $id, string $pin, int $slot): string
    {
        self::validate($id, $pin, $slot);

        return "C:$id:ENROLL_FP PIN=$pin\tFID=$slot\tRETRY=3\tOVERWRITE=0";
    }

    public static function transfer(int $id, string $pin, int $slot, #[\SensitiveParameter] string $template, ?int $size = null): string
    {
        self::validate($id, $pin, $slot);
        $size ??= strlen($template);
        if ($size < 1 || $size > 65536 || strlen($template) > 65536
            || !preg_match('~^[A-Za-z0-9+/]+={0,2}$~D', $template)
            || base64_decode($template, true) === false) {
            throw new InvalidArgumentException('Invalid fingerprint template or size');
        }

        return "C:$id:DATA UPDATE FINGERTMP PIN=$pin\tFID=$slot\tSize=$size\tValid=1\tTMP=$template";
    }

    private static function validate(int $id, string $pin, int $slot): void
    {
        if ($id < 1 || $id > 2147483647 || !preg_match('/^[0-9]{1,32}$/D', $pin) || $slot < 0 || $slot > 9) {
            throw new InvalidArgumentException('Invalid fingerprint command fields');
        }
    }
}
