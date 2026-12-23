<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\FingerprintHttpDelivery;
use App\Services\FingerprintReviewService;
use App\Services\TerminalRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Operator view of plain-HTTP fingerprint delivery. Never prints templates, hashes, tokens or employee names. */
final class FingerprintHttpDeliveryCommand extends Command
{
    protected $signature = 'adms:fp-http {action : explain, office-test or retry}
        {--serial= : Terminal serial (explain)} {--biometric= : Office TEST biometric id} {--pin= : Unused TEST number}
        {--job= : Ledger job id (retry)} {--actor= : Your admin user id} {--confirm : Required for office-test and retry}';

    protected $description = 'Explain, test or retry approved fingerprint delivery over plain HTTP';

    public function handle(FingerprintHttpDelivery $http): int
    {
        try {
            return match ($this->argument('action')) {
                'explain' => $this->explain(),
                'office-test' => $this->confirmed(fn () => $this->info('Queued job '.$http->queueOffice((int) $this->option('biometric'), (string) $this->option('pin'), (int) $this->option('actor')))),
                'retry' => $this->confirmed(fn () => [$http->retry((int) $this->option('job'), (int) $this->option('actor')), $this->info('Queued again; the slot is read first.')]),
                default => $this->fail('Unknown action.'),
            };
        } catch (ValidationException $e) {
            $this->error(implode(' ', array_merge(...array_values($e->errors()))));

            return self::FAILURE;
        }
    }

    private function confirmed(callable $run): int
    {
        if (! $this->option('confirm')) {
            $this->error('This queues a command for a physical terminal. Repeat with --confirm.');

            return self::FAILURE;
        }
        $run();

        return self::SUCCESS;
    }

    private function explain(): int
    {
        $serial = trim((string) $this->option('serial'));
        $device = Device::query()->where('serial_number', $serial)->first();
        if (! $device) {
            $this->error('Unknown serial.');

            return self::FAILURE;
        }
        $row = TerminalRegistry::row($serial);
        $poll = Cache::store('file')->get(FingerprintHttpDelivery::noteKey($device));
        $since = FingerprintHttpDelivery::notBefore();
        $this->table(['Condition', 'Value'], [
            ['Enabled and serial listed', FingerprintHttpDelivery::listed($serial) ? 'yes' : 'NO'],
            ['Not-before time (UTC)', $since ? gmdate('Y-m-d H:i:s', $since) : 'MISSING'],
            ['Registry state', $row->state ?? 'NO RECORD'],
            ['Delivery / fingerprint rights', TerminalRegistry::allows($serial, 'sync_out') && TerminalRegistry::allows($serial, 'fingerprints') ? 'yes' : 'NO'],
            ['In original directory', DB::connection('legacy_sqlsrv')->table('dbo.Device')->where('DeviceSerialNumber', $serial)->exists() ? 'yes' : 'no (office test only)'],
            ['Second address in last 24h', $row && (int) $row->overlap_at > time() - 86400 ? 'YES' : 'no'],
            ['Last poll decision', $poll ? gmdate('H:i:s', $poll['at']).' UTC · '.($poll['reason'] ?? 'allowed') : 'none recorded'],
        ]);
        $jobs = DB::connection('sqlsrv')->table(FingerprintReviewService::TABLE)->where('target_device_id', $device->id)
            ->orderByDesc('id')->limit(10)->get(['id', 'finger_slot', 'state', 'last_result', 'created_at', 'updated_at']);
        $this->table(['Job', 'Finger', 'State', 'Detail', 'Approved (UTC)', 'Updated (UTC)'],
            $jobs->map(fn ($j) => [$j->id, $j->finger_slot, $j->state, $j->last_result, $j->created_at, $j->updated_at])->all());

        return self::SUCCESS;
    }
}
