<?php

namespace App\Console\Commands;

use App\Services\ZenHrDeliveryRecovery;
use App\Services\ZenHrLegacyAttendanceSender;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * One supervised automatic batch per invocation; the existing
 * zenhr-outbox worker runs it each cycle only when opted in.
 */
final class AutoSendZenHrLegacyAttendanceCommand extends Command
{
    protected $signature = 'adms:zenhr-auto-send {--limit='.ZenHrLegacyAttendanceSender::MAX_LIMIT.' : Punches per batch, max '.ZenHrLegacyAttendanceSender::MAX_LIMIT.'}';

    protected $description = 'Deliver one verified ZenHR batch and settle earlier uncertain or refused punches one by one';

    private const ALONE = 5;

    private function report(array $result): bool
    {
        $text = $result['submitted'].' punch(es), HTTP '.($result['http_status'] ?? 'none').', now '.$result['outbox_state'].($result['code'] ? ' ('.$result['code'].')' : '').'.';
        $result['accepted'] ? $this->info('ZenHR accepted '.$text) : $this->warn('ZenHR did not accept '.$text);

        return $result['accepted'];
    }

    public function handle(ZenHrLegacyAttendanceSender $sender, ZenHrDeliveryRecovery $recovery): int
    {
        try {
            if (! config('zenhr.attendance_auto_send', false)
                || ! config('zenhr.attendance_post_enabled', false)
                || ! config('zenhr.outbox_auto_collect', false)) {
                throw new RuntimeException(
                    'Auto-send disabled; require AUTO_SEND, POST_ENABLED, and OUTBOX_AUTO_COLLECT=true.'
                );
            }

            $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 1 || $limit > ZenHrLegacyAttendanceSender::MAX_LIMIT) {
                throw new RuntimeException('Invalid batch limit, must be 1-'.ZenHrLegacyAttendanceSender::MAX_LIMIT.'.');
            }

            // Uncertain and refused punches are settled one by one. They do not hold up anybody else's.
            try {
                $settled = array_filter($recovery->run($sender));
                if ($settled !== []) {
                    $this->line('ZenHR recovery: '.implode(', ', array_map(fn ($k, $n) => "$k $n", array_keys($settled), $settled)).'.');
                }
            } catch (\Throwable $exception) {
                $this->warn('ZenHR recovery postponed: '.$exception->getMessage());
            }

            $pace = ZenHrDeliveryRecovery::pace($limit);
            if ($pace['wait'] > 0) {
                $this->warn('ZenHR: waiting '.$pace['wait'].' s after '.$pace['why'].'. Punches stay in the queue.');
                return self::SUCCESS;
            }

            $plan = $sender->preview($pace['size']);
            if ($plan['selected'] === []) {
                $this->line('ZenHR: no eligible pending punches. No POST.');
            } elseif (! $this->report($sender->send($plan['selected']))) {
                return self::SUCCESS;
            }

            // Punches of an earlier unsuccessful batch travel alone, so that one bad punch names itself.
            foreach ($sender->preview(self::ALONE, true)['selected'] as $one) {
                usleep(300000);
                $result = $sender->send([$one]);
                $this->report($result);
                if ($result['outbox_state'] !== 'sent' && $result['outbox_state'] !== 'failed') {
                    break;
                }
            }
            return self::SUCCESS;
        } catch (\Throwable $exception) {
            // Errors must not include credentials or sensitive vendor JSON.
            $this->error('ZenHR auto-send: this cycle ended early, the next one starts again: '.$exception->getMessage());
            return self::FAILURE;
        }
    }
}
