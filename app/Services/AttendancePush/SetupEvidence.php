<?php
declare(strict_types=1);

namespace App\Services\AttendancePush;

use App\Services\PushDiagnostics;

/** A status report only. Untrusted metadata must never authorize delivery. */
final class SetupEvidence
{
    public static function report(#[\SensitiveParameter] array $metadata, int $now): array
    {
        $init = $metadata[PushDiagnostics::INIT] ?? null;
        $poll = $metadata[PushDiagnostics::POLL] ?? null;
        $age = static fn ($t) => is_int($t) && $t > 0 && $t <= $now ? $now - $t : null;
        $initAge = $age($init['at'] ?? null);
        $pollAge = $age($poll['at'] ?? null);
        $status = match (true) {
            $initAge === null => 'setup_missing',
            $pollAge === null || $pollAge > $initAge => 'waiting_for_poll_after_setup',
            $pollAge >= 180 => 'poll_stale',
            default => 'poll_observed',
        };
        return [
            'push_version' => PushDiagnostics::display($metadata)['version'],
            'contact' => $status,
            'poll_age_seconds' => $pollAge,
            'setup_key_present' => $initAge !== null && is_bool($init['present'] ?? null) ? $init['present'] : null,
            'poll_token_matched' => $status === 'poll_observed' ? ($poll['token'] ?? null) === 'matched' : null,
            'poll_https_confirmed' => $status === 'poll_observed' ? ($poll['https'] ?? null) === true : null,
            'push_encryption' => 'unconfirmed',
        ];
    }
}
