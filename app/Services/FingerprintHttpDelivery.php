<?php

namespace App\Services;

use App\Models\Device;
use App\Models\Employee;
use App\Models\EmployeeBiometric;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Approved fingerprint delivery for terminals that only speak plain HTTP and
 * cannot send a token. OFF by default, limited to listed serials, and locked
 * until FingerprintHttpProbe has passed on that terminal.
 *
 *   user list proven complete -> slot read shows no template -> [new user] -> template -> read back -> compare
 *
 * In direct mode (FingerprintHttpChannel::direct) nobody has to punch: the address answers for a known fingerprint
 * first, and the first step asks about this one number instead of reading the whole list.
 *
 * Rules that hold for every job:
 *  - a missing answer is never evidence. It ends in unknown or failed, not in a write;
 *  - USERINFO is sent only for a number proven absent, so no existing name or privilege can change;
 *  - "done" means the terminal returned the same template, never just Return=0.
 */
final class FingerprintHttpDelivery
{
    private const TAG = '/^http:([a-z]+)(\+?):([1-3]):([ufx]):([nor])(?::([A-Za-z0-9_-]{1,40}))?$/D';
    public const MAX_ATTEMPTS = 3;
    private const TIMEOUT = 300;
    /** How long a proof may be used, and how long contradicting uploads are awaited before using it. */
    private const PROOF = 600;
    private const SETTLE = 45;
    /** Milliseconds. A delivery holds the terminal's own row, which every punch of that terminal updates. */
    private const LOCK_WAIT = 3000;
    /** Direct mode: how long an upload that contradicts a "no" is awaited. */
    private const PAUSE = 15;
    private const OPEN = ['pending_user', 'pending_fp', 'sent_user', 'sent_fp'];

    private ?array $counts = null;
    private ?string $ip = null;

    public function __construct(
        private FingerprintReviewService $review,
        private FingerprintHttpChannel $channel,
        private FingerprintHttpProbe $probe,
        private TerminalRoster $roster,
        private TerminalIdentity $identity,
        private TerminalUserQuestion $question,
        private TerminalAnswers $answers,
    ) {}

    private function rows()
    {
        return DB::connection('sqlsrv')->table(FingerprintReviewService::TABLE);
    }

    /** Only approvals recorded after this moment are eligible; older pending jobs are never released by the switch. */
    public static function notBefore(): ?int
    {
        $value = trim((string) config('zkteco.fingerprint_http_not_before', ''));
        if (! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) {
            return null;
        }
        $time = strtotime($value.' UTC');

        return $time !== false && $time <= time() ? $time : null;
    }

    // ---- Job tags: phase, waiting for data after the reply (+), attempt, user (u new, x already there, f not approved), kind

    public static function tag(?string $value): ?array
    {
        if (! preg_match(self::TAG, (string) $value, $m)) {
            return null;
        }

        return ['phase' => $m[1], 'acked' => $m[2] === '+', 'attempt' => (int) $m[3], 'user' => $m[4], 'kind' => $m[5], 'note' => $m[6] ?? null];
    }

    public static function pack(array $t): string
    {
        $note = isset($t['note']) ? substr((string) preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $t['note']), 0, 40) : '';

        return "http:{$t['phase']}".(! empty($t['acked']) ? '+' : '').":{$t['attempt']}:{$t['user']}:{$t['kind']}".($note !== '' ? ':'.$note : '');
    }

    private function save(object $job, string $state, array $change, bool $sent = false): void
    {
        $tag = $change + ['acked' => false, 'note' => null] + self::tag($job->last_result);
        $now = now('UTC');
        $values = ['state' => $state, 'last_result' => self::pack($tag), 'updated_at' => $now] + ($sent ? ['sent_at' => $now] : []);
        $this->rows()->where('id', $job->id)->update($values);
        $job->state = $state;
        $job->last_result = $values['last_result'];
        $job->updated_at = $now->format('Y-m-d H:i:s');
        if (! in_array($state, self::OPEN, true)) {
            TerminalRegistry::audit($job->target_serial, 'fp_http_'.$state, "job {$job->id} {$values['last_result']}");
        }
    }

    private static function owner(object $job): string
    {
        return 'job:'.$job->id.':'.self::tag($job->last_result)['attempt'];
    }

    // ---- Poll --------------------------------------------------------------

    /** Next command, 'OK' to hold the terminal, or null when there is nothing to do here. */
    public function poll(Request $request, Device $device): ?string
    {
        $serial = (string) $device->serial_number;
        if (! FingerprintHttpChannel::listed($serial)) {
            return null;
        }
        // Reading and writing never overlap: a running check has the terminal to itself.
        if (FingerprintHttpProbe::state($device)) {
            return $this->probe->poll($request, $device);
        }
        if (FingerprintHttpChannel::mode() !== 'deliver' || ! $this->review->ready()) {
            return null;
        }
        $this->counts = FingerprintHttpChannel::counts($request);
        $this->ip = FingerprintHttpChannel::sourceIp($request);
        if (FingerprintHttpChannel::direct()) {
            return $this->pollDirect($request, $device);
        }
        $roster = app(DeviceRosterPreviewService::class)->state($serial);
        $reason = $this->channel->denial($request, $device) ?? match (true) {
            self::notBefore() === null => 'not_before_missing',
            FingerprintHttpProbe::result($serial, $this->counts['version'] ?? null) === null => 'read_check_required',
            FingerprintScan::windowOpen(app(FingerprintScan::class)->state($device)) || ($roster && $roster['status'] !== 'closed') => 'other_read_in_progress',
            default => null,
        };
        FingerprintHttpChannel::note($device, $reason);
        if ($reason !== null) {
            return null;
        }

        return $this->locked($device);
    }

    private function locked(Device $device): ?string
    {
        // Without a limit SQL Server waits forever, and attendance from this terminal would wait with it.
        $db = DB::connection('sqlsrv');
        $db->unprepared('SET LOCK_TIMEOUT '.self::LOCK_WAIT);
        $next = $db->transaction(fn () => $this->advance($device), 3);
        $db->unprepared('SET LOCK_TIMEOUT -1');

        return $next;
    }

    /** Nothing is asked while no delivery waits. Then: is this address the terminal, how does it say no, and only then the job. */
    private function pollDirect(Request $request, Device $device): ?string
    {
        $roster = app(DeviceRosterPreviewService::class)->state((string) $device->serial_number);
        $reason = $this->channel->denial($request, $device) ?? match (true) {
            self::notBefore() === null => 'not_before_missing',
            FingerprintScan::windowOpen(app(FingerprintScan::class)->state($device)) || ($roster && $roster['status'] !== 'closed') => 'other_read_in_progress',
            ! $this->waitingFor($device) => 'nothing_to_deliver',
            $this->identity->resting($device, $this->ip) => 'terminal_not_recognised',
            default => null,
        };
        FingerprintHttpChannel::note($device, $reason);
        if ($reason !== null) {
            return null;
        }
        if (! $this->identity->trusted($device, $this->ip)) {
            return $this->identity->ask($device, (string) $this->ip);
        }
        if (! TerminalAnswers::result($device)) {
            if ($why = TerminalAnswers::failure($device)) {
                FingerprintHttpChannel::note($device, 'answers_'.$why);

                return null;
            }

            return $this->answers->poll($device);
        }

        return $this->locked($device);
    }

    private function waitingFor(Device $device): bool
    {
        return $this->rows()->where('target_device_id', $device->id)->where('target_serial', $device->serial_number)->whereIn('state', self::OPEN)
            ->where(fn ($q) => $q->where('last_result', 'like', 'http:%')->orWhere(fn ($q) => $this->unclaimed($q)))->exists();
    }

    /** Approvals nobody has started, recorded after the switch. */
    private function unclaimed($query)
    {
        return $query->whereIn('state', ['pending_user', 'pending_fp'])->where('created_at', '>=', gmdate('Y-m-d H:i:s', self::notBefore()))
            ->where(fn ($q) => $q->whereNull('last_result')->orWhereIn('last_result', FingerprintHttpChannel::direct() ? ['fleet_review', 'enrollment', FingerprintFleetSync::MARK] : ['fleet_review']));
    }

    /** Nothing was written yet: begin again with a new attempt number, or give up after the last one. */
    private function again(object $job, string $why): void
    {
        $tag = self::tag($job->last_result);
        $tag['attempt'] < self::MAX_ATTEMPTS
            ? $this->save($job, $tag['user'] === 'f' ? 'pending_fp' : 'pending_user', ['phase' => 'again', 'attempt' => $tag['attempt'] + 1, 'note' => $why])
            : $this->save($job, 'failed', ['phase' => 'noproof', 'note' => $why]);
    }

    private function advance(Device $device): ?string
    {
        $locked = Device::query()->whereKey($device->id)->lockForUpdate()->first();
        if (! $locked || $locked->serial_number !== $device->serial_number || $locked->status !== Device::STATUS_ACTIVE) {
            return null;
        }
        $queue = fn () => $this->rows()->where('target_device_id', $device->id)->where('target_serial', $device->serial_number);
        $queue()->whereIn('state', ['sent_user', 'sent_fp'])
            ->where(fn ($q) => $q->whereNull('last_result')->orWhere('last_result', 'not like', 'http:%'))
            ->where('sent_at', '<', now('UTC')->subMinutes(5))
            ->update(['state' => 'unknown', 'last_result' => 'ack_timeout_no_retry', 'updated_at' => now('UTC')]);
        $job = $queue()->whereIn('state', ['sent_user', 'sent_fp'])->orderBy('id')->lockForUpdate()->first();
        if ($job && $this->waiting($locked, $job)) {
            return 'OK';
        }
        $job = $this->pending($queue);
        if (! $job) {
            return null;
        }
        $tag = self::tag($job->last_result);
        if ($tag['phase'] === 'verify') {
            return $this->send($job, 'rb', "DATA QUERY FINGERTMP PIN={$job->employee_code}\tFID={$job->finger_slot}");
        }
        if ($tag['kind'] !== 'n') {
            return $this->office($locked, $job);
        }
        $next = $this->review->next($locked, null, false, (int) $job->id, $this->command(...));
        if ($next === null) {
            // A failed ledger check writes its own reason; keep it together with the attempt.
            $now = $this->rows()->where('id', $job->id)->first();
            if (! self::tag($now->last_result)) {
                $note = $now->last_result ?: $now->state;
                $now->last_result = self::pack($tag);
                $this->save($now, $now->state, ['phase' => 'blocked', 'note' => $note]);
            }
        }

        return $next['payload'] ?? null;
    }

    private function pending(callable $queue): ?object
    {
        $open = fn () => $queue()->whereIn('state', ['pending_user', 'pending_fp'])->orderBy('id')->lockForUpdate();
        $mine = $open()->where('last_result', 'like', 'http:%')->get();
        // Finish a started job, above all its read-back, before opening another one.
        $job = $mine->first(fn ($j) => ! in_array(self::tag($j->last_result)['phase'] ?? 'new', ['new', 'again'], true)) ?? $mine->first();
        if ($job) {
            return self::tag($job->last_result) ? $job : null;
        }
        $job = $open()->where(fn ($q) => $this->unclaimed($q))->first();
        if ($job) {
            $job->last_result = 'http:new:1:'.($job->state === 'pending_user' ? 'u' : 'f').':n';
            $this->save($job, $job->state, []);
        }

        return $job;
    }

    /** True while a sent command is still open. A deadline closes it as unknown or failed, never as a finding. */
    private function waiting(Device $device, object $job): bool
    {
        $tag = self::tag($job->last_result);
        if (! $tag) {
            return true;
        }
        $since = time() - strtotime($job->updated_at.' UTC');
        if (in_array($tag['phase'], ['ask', 'ctl', 'chk'], true)) {
            return $this->answered($device, $job, $since);
        }
        if (in_array($tag['phase'], ['pre', 'fct', 'fck'], true) && FingerprintHttpChannel::direct()) {
            $c = $this->control($device);
            if ($tag['phase'] === 'fct' && $c && $c['owner'] === self::owner($job) && $c['seen']) {
                $this->save($job, $tag['user'] === 'f' ? 'pending_fp' : 'pending_user', ['phase' => 'sound']);
            } elseif ($tag['phase'] !== 'fct' && $tag['acked'] && $since >= ($tag['note'] === 'quiet' ? self::SETTLE : self::PAUSE)) {
                // "0" and no fingerprint: empty, or a lost message. A known finger has to arrive before the second question counts.
                $this->save($job, $tag['user'] === 'f' ? 'pending_fp' : 'pending_user', ['phase' => $tag['phase'] === 'pre' && $tag['note'] === 'quiet' ? 'still' : 'clear']);
            } elseif ($since < self::TIMEOUT) {
                return true;
            } else {
                $this->again($job, 'no_reply_'.$tag['phase']);
            }

            return false;
        }
        if ($tag['phase'] === 'ros') {
            $verdict = $this->roster->verdict($device, self::owner($job), $this->counts, $this->ip);
            if ($verdict === 'proved') {
                $this->identify($device, $job);
            } elseif ($verdict !== 'waiting') {
                $this->save($job, 'failed', ['phase' => 'noproof', 'note' => $verdict]);
            }

            return $verdict === 'waiting';
        }
        if ($tag['acked'] && $tag['phase'] === 'pre' && $since >= self::SETTLE) {
            // Nothing contradicted the proof already held. The silence itself proves nothing.
            $this->save($job, $tag['user'] === 'u' ? 'pending_user' : 'pending_fp', ['phase' => 'clear']);

            return false;
        }
        if ($since >= self::TIMEOUT) {
            $this->save($job, 'unknown', ['phase' => 'timeout', 'note' => ($tag['acked'] ? 'no_template_received_' : 'no_reply_').$tag['phase']]);

            return false;
        }

        return true;
    }

    private function control(Device $device): ?array
    {
        return Cache::store('file')->get('fp-http-finger:'.$device->id);
    }

    /** Direct mode: what the terminal said about this one number. True while the answer is outstanding. */
    private function answered(Device $device, object $job, int $since): bool
    {
        $q = $this->question->state($device);
        if (! $q || $q['owner'] !== self::owner($job)) {
            $this->again($job, 'question_lost');

            return false;
        }
        $tag = self::tag($job->last_result);
        if ($q['found'] === null && ($q['code'] === null || ($q['user'] === null && time() - $q['acked'] < self::PAUSE))) {
            if ($since < self::TIMEOUT) {
                return true;
            }
            $this->again($job, 'no_reply_'.$tag['phase']);

            return false;
        }
        $rule = TerminalAnswers::result($device);
        if ($q['found'] !== null) {
            $q['found']['same']
                ? $this->save($job, 'pending_fp', ['phase' => 'proved', 'user' => $tag['user'] === 'f' ? 'f' : 'x'])
                : $this->save($job, 'conflict', ['phase' => 'blocked', 'note' => 'number_belongs_to_another_name']);
        } elseif ($tag['phase'] === 'ctl') {
            // Somebody known to be there has to be named now; otherwise the silence before meant nothing.
            $q['user'] !== null ? $this->save($job, $tag['user'] === 'f' ? 'pending_fp' : 'pending_user', ['phase' => 'heard']) : $this->again($job, 'control_not_answered');
        } elseif (! $rule || $q['code'] !== $rule['nouser']) {
            $this->again($job, 'unexpected_user_reply_'.$q['code']);
        } elseif ($rule['nouser'] === $rule['user'] && $tag['phase'] === 'ask') {
            // Same reply for "yes" and "no", only nothing is sent. A lost message looks alike: ask about a known person, then again.
            $this->save($job, $tag['user'] === 'f' ? 'pending_fp' : 'pending_user', ['phase' => 'quiet']);
        } elseif ($tag['user'] === 'f') {
            $this->save($job, 'failed', ['phase' => 'blocked', 'note' => 'user_missing_on_terminal']);
        } else {
            $this->save($job, 'pending_user', ['phase' => 'proved', 'user' => 'u']);
        }

        return false;
    }

    /** The user list is complete. Decide what it allows for this job. */
    private function identify(Device $device, object $job): void
    {
        $s = $this->roster->state($device);
        $tag = self::tag($job->last_result);
        $known = EmployeeBiometric::query()->where('device_id', $device->id)->where('biometric_type', 'fingerprint')
            ->distinct()->pluck('employee_code')->all();
        foreach (FingerprintReport::load()['slots'] ?? [] as $key => $copies) {
            if (isset($copies[$device->id])) {
                $known[] = explode(':', (string) $key, 2)[0];
            }
        }
        // The person being delivered says nothing about which terminal this is.
        if (! $this->roster->recognised($s, array_filter($known, fn ($pin) => (string) $pin !== (string) $job->employee_code))) {
            $this->save($job, 'failed', ['phase' => 'noproof', 'note' => 'recipient_not_recognised']);

            return;
        }
        $user = $this->roster->user($s, (string) $job->employee_code);
        if ($user === null) {
            $tag['user'] === 'f'
                ? $this->save($job, 'failed', ['phase' => 'blocked', 'note' => 'user_missing_on_terminal'])
                : $this->save($job, 'pending_user', ['phase' => 'proved', 'user' => 'u']);

            return;
        }
        if (! $user['same']) {
            $this->save($job, 'conflict', ['phase' => 'blocked', 'note' => 'number_belongs_to_another_name']);

            return;
        }
        // The person is already there: nothing about the account is sent. The slot needs its own proof.
        [$state, $note] = $this->slot($device, $job, $s['prints']);
        $this->save($job, $state, ['phase' => $state === 'pending_fp' ? 'proved' : 'blocked', 'note' => $note, 'user' => $tag['user'] === 'f' ? 'f' : 'x']);
    }

    /**
     * An empty slot of an existing user can only be shown by a complete fingerprint read that an
     * operator started on purpose, because it moves every template of that terminal over HTTP.
     */
    private function slot(Device $device, object $job, int $prints): array
    {
        // Firmware that sends every fingerprint along with the user list has already shown what is missing.
        if ($this->roster->slotFree($this->roster->state($device), (string) $job->employee_code, $job->finger_slot) === true) {
            return ['pending_fp', null];
        }
        $scan = app(FingerprintScan::class)->state($device);
        $slots = ($scan['reported'] ?? []) + ($scan['seen'] ?? []);
        $key = $job->employee_code.':'.$job->finger_slot;
        if (isset($slots[$key])) {
            return hash_equals(trim($job->version_hash), $slots[$key]) ? ['already_present', 'seen_in_full_read'] : ['conflict', 'slot_holds_another_template'];
        }
        $complete = $scan && $scan['sent'] && $scan['ack'] === '0' && ! $scan['invalid'] && time() - $scan['sent'] < 3600
            && time() - max($scan['last'], $scan['sent']) >= 30 && count($slots) === $prints;

        return $complete ? ['pending_fp', null] : ['failed', 'slot_not_proven_empty_run_full_read'];
    }

    /** null = the proof still holds in this very poll. 'wait' = ask again later. Anything else ends the job. */
    private function proofIssue(Device $device, object $job): ?string
    {
        $tag = self::tag($job->last_result);
        $s = $this->roster->state($device);

        return match (true) {
            ! $s || $s['owner'] !== self::owner($job) || $s['proved'] === null || time() - $s['proved'] >= self::PROOF => 'proof_expired',
            ! $this->roster->sameSource($s, $this->ip) => 'terminal_address_changed',
            $this->counts === null => 'wait',
            $this->counts['prints'] !== $s['prints'] => 'terminal_changed_since_proof',
            $this->counts['users'] === $s['users'] + ($tag['phase'] === 'made' ? 1 : 0) => null,
            $tag['phase'] === 'made' && $this->counts['users'] === $s['users'] => 'wait',
            default => 'terminal_changed_since_proof',
        };
    }

    private function send(object $job, string $phase, string $command): string
    {
        $id = FingerprintHttpChannel::jobId((int) $job->id, self::tag($job->last_result)['attempt'], $phase);
        $this->save($job, $phase === 'usr' ? 'sent_user' : 'sent_fp', ['phase' => $phase], true);

        return "C:$id:$command";
    }

    /** Runs once every ledger, identity and version check has passed for this poll. */
    private function command(object $job, EmployeeBiometric $row, Device $source, Device $target): ?string
    {
        $tag = self::tag($job->last_result);
        if ($reason = $this->templateIssue($row, $source, $target)) {
            $this->save($job, 'failed', ['phase' => 'blocked', 'note' => $reason]);

            return null;
        }
        if (FingerprintHttpChannel::direct()) {
            if (in_array($tag['phase'], ['new', 'again'], true)) {
                return $this->send($job, 'ask', $this->question->open($target, self::owner($job), (string) $job->employee_code, (string) $job->user_name));
            }
            $q = $this->question->state($target);
            if ($tag['phase'] !== 'made' && (! $q || $q['owner'] !== self::owner($job) || time() - $q['at'] >= self::PROOF)) {
                $this->again($job, 'proof_expired');

                return null;
            }
            if ($tag['phase'] !== 'made' && $q['found'] !== null && $tag['user'] === 'u') {
                // The answer came after all.
                $this->again($job, 'late_answer');

                return null;
            }
            if ($tag['phase'] === 'quiet') {
                $pins = array_diff(array_unique(array_map(fn ($r) => explode(':', $r['slot'])[0], $this->identity->known($target))), [(string) $job->employee_code]);
                if (! $pins) {
                    $this->save($job, 'failed', ['phase' => 'noproof', 'note' => 'terminal_cannot_show_absence']);

                    return null;
                }

                return $this->send($job, 'ctl', $this->question->open($target, self::owner($job), (string) $pins[array_rand($pins)], (string) $job->user_name, (string) $job->employee_code));
            }
            if ($tag['phase'] === 'heard') {
                return $this->send($job, 'chk', $this->question->open($target, self::owner($job), (string) $job->employee_code, (string) $job->user_name));
            }

            if ($tag['phase'] === 'still') {
                $own = $job->employee_code.':'.$job->finger_slot;
                if (isset(FingerprintReport::load()['slots'][$own][$target->id]) && ! EmployeeBiometric::query()->where('biometric_type', 'fingerprint')
                    ->where('device_id', $target->id)->where('employee_code', $job->employee_code)->where('template_index', $job->finger_slot)->exists()) {
                    // The comparison found a fingerprint here that this server has never received: silence is no proof that it is gone.
                    $this->save($job, 'failed', ['phase' => 'noproof', 'note' => 'finger_known_but_not_sent']);

                    return null;
                }
                $slots = array_diff(array_column($this->identity->known($target), 'slot'), [$own]);
                if (! $slots) {
                    $this->save($job, 'failed', ['phase' => 'noproof', 'note' => 'terminal_cannot_show_empty_finger']);

                    return null;
                }
                $slot = $slots[array_rand($slots)];
                Cache::store('file')->put('fp-http-finger:'.$target->id, ['owner' => self::owner($job), 'slot' => $slot, 'seen' => false], 1800);
                [$pin, $fid] = explode(':', $slot);

                return $this->send($job, 'fct', "DATA QUERY FINGERTMP PIN=$pin\tFID=$fid");
            }
            if ($tag['phase'] === 'sound') {
                return $this->send($job, 'fck', "DATA QUERY FINGERTMP PIN={$job->employee_code}\tFID={$job->finger_slot}");
            }

            return $this->step($job, $row, $tag);
        }
        if (in_array($tag['phase'], ['new', 'again'], true)) {
            if ($this->counts === null || ! $this->roster->available($target)) {
                FingerprintHttpChannel::note($target, $this->counts === null ? 'counts_not_reported' : 'roster_cooldown');

                return null;
            }
            $this->roster->start($target, self::owner($job), (string) $this->ip, $this->counts, [(string) $job->employee_code => (string) $job->user_name]);

            return $this->send($job, 'ros', 'DATA QUERY USERINFO');
        }
        $issue = $this->proofIssue($target, $job);
        if ($issue === 'wait') {
            return 'OK';
        }
        if ($issue !== null) {
            $this->save($job, 'failed', ['phase' => 'noproof', 'note' => $issue]);

            return null;
        }

        return $this->step($job, $row, $tag);
    }

    private function step(object $job, EmployeeBiometric $row, array $tag): ?string
    {
        $slot = "PIN={$job->employee_code}\tFID={$job->finger_slot}";

        return match (true) {
            $tag['phase'] === 'proved' => $this->send($job, 'pre', "DATA QUERY FINGERTMP $slot"),
            $tag['phase'] === 'clear' && $tag['user'] === 'u' => $this->send($job, 'usr', "DATA UPDATE USERINFO PIN={$job->employee_code}\tName={$job->user_name}\tPri=0"),
            in_array($tag['phase'], ['clear', 'made'], true) => $this->send($job, 'fp', "DATA UPDATE FINGERTMP $slot\tSize=".$this->size($row)."\tValid=1\tTMP={$row->template_data}"),
            default => null,
        };
    }

    private function size(EmployeeBiometric $row): int
    {
        return (int) ($row->data_size ?: strlen((string) $row->template_data));
    }

    private function templateIssue(EmployeeBiometric $row, Device $source, Device $target): ?string
    {
        $data = (string) $row->template_data;
        foreach (array_keys((array) $row->raw_payload) as $key) {
            // Unified BIODATA templates are a different wire format from FINGERTMP.
            if (stripos((string) $key, 'biodata') === 0) {
                return 'source_is_biodata_format';
            }
        }
        // Firmware documents Size as either the text or the decoded length. Re-send what
        // the source terminal reported, but never a number that matches neither.
        if (! in_array($this->size($row), [strlen($data), strlen((string) base64_decode($data, true))], true)) {
            return 'size_does_not_match_template';
        }
        if ((int) $source->id === (int) $target->id) {
            return null;
        }
        $a = FingerprintTerminalInfo::parse((array) $source->raw_config)['algorithm'];
        $b = FingerprintTerminalInfo::parse((array) $target->raw_config)['algorithm'];

        return match (true) {
            $a === null || $b === null => 'algorithm_not_reported',
            $a !== $b => 'algorithm_mismatch',
            default => null,
        };
    }

    // ---- Uploads and replies -------------------------------------------------

    /** User lines that answer our own list request. Returns how many were consumed, or null to handle the upload as usual. */
    public function capture(Request $request, Device $device, array $context): ?int
    {
        if (FingerprintHttpChannel::direct()) {
            return $this->question->state($device) !== null && $this->channel->denial($request, $device) === null
                && $this->identity->trusted($device, FingerprintHttpChannel::sourceIp($request))
                ? $this->question->capture($device, strtoupper(trim((string) ($context['table'] ?? ''))), (string) $context['raw_body']) : null;
        }
        if ($this->roster->state($device) === null || $this->channel->denial($request, $device) !== null) {
            return null;
        }

        return $this->roster->capture($request, $device, strtoupper(trim((string) ($context['table'] ?? ''))), (string) $context['raw_body']);
    }

    /** Null = not ours. True = consumed; late, duplicate, foreign or untrusted replies change nothing. */
    public function acknowledge(Request $request, Device $device, array $record): ?bool
    {
        $id = FingerprintHttpChannel::decode($record);
        if (! $id || ! FingerprintHttpChannel::listed((string) $device->serial_number)) {
            return null;
        }
        $code = trim((string) ($record['Return'] ?? $record['return'] ?? ''));
        $direct = FingerprintHttpChannel::direct();
        $trusted = ! $direct || $this->identity->trusted($device, FingerprintHttpChannel::sourceIp($request));
        if ($id[0] === 'probe' && $direct) {
            if ($this->channel->denial($request, $device) === null && preg_match('/^-?\d{1,9}$/D', $code)) {
                match (true) {
                    $id[1] > FingerprintHttpChannel::QUESTIONS => $this->identity->acknowledge($device, $id[1], $code),
                    $trusted => $this->answers->acknowledge($device, $id[1], (string) $id[2], $code),
                    default => null,
                };
            }

            return true;
        }
        if ($id[0] === 'probe') {
            $this->probe->acknowledge($request, $device, $id[1], $id[2], $code);

            return true;
        }
        [, $jobId, $attempt, $phase] = $id;

        if (! $trusted) {
            return true;
        }

        return DB::connection('sqlsrv')->transaction(function () use ($request, $device, $jobId, $attempt, $phase, $code, $direct) {
            $job = $this->rows()->where('id', $jobId)->where('target_device_id', $device->id)
                ->where('target_serial', $device->serial_number)->lockForUpdate()->first();
            $tag = self::tag($job?->last_result);
            if (! $tag || ! in_array($job->state, ['sent_user', 'sent_fp'], true) || $tag['phase'] !== $phase || $tag['attempt'] !== $attempt
                || $tag['acked'] || ! preg_match('/^-?\d{1,9}$/D', $code) || $this->channel->denial($request, $device) !== null) {
                return true;
            }
            if (in_array($phase, ['ask', 'ctl', 'chk'], true)) {
                $this->question->acknowledge($device, self::owner($job), $code);

                return true;
            }
            $roster = $direct ? null : $this->roster->state($device);
            if (! $direct && $phase !== 'rb' && (! $roster || $roster['owner'] !== self::owner($job)
                || ! $this->roster->sameSource($roster, FingerprintHttpChannel::sourceIp($request)))) {
                return true;
            }
            if ($phase === 'fct') {
                // Only the fingerprint itself counts. A clear "no" means that this one is gone: start over with another.
                if ($code !== '0') {
                    $this->again($job, 'control_not_answered');
                }

                return true;
            }
            $known = $direct ? TerminalAnswers::result($device) : FingerprintHttpProbe::result((string) $device->serial_number);
            // Without that person, and without that finger of a person who is there: firmware may say it differently.
            $empty = array_map('strval', array_filter([$known['empty'] ?? null, $known['slot'] ?? null], fn ($c) => $c !== null));
            if (in_array($phase, ['pre', 'fck'], true) && $direct && ($code === '0' || in_array($code, $empty, true))) {
                // An absent number and an empty finger of somebody who is there have their own replies on some terminals.
                // "0" is also the reply for a finger that exists: its upload decides, and a "0" that was not expected proves nothing.
                if ($code === ($tag['user'] === 'u' ? $known['empty'] ?? null : $known['slot'] ?? $known['empty'] ?? null)) {
                    $this->save($job, 'sent_fp', ['acked' => true] + ($code === '0' ? ['note' => 'quiet'] : []));
                } elseif ($code !== '0') {
                    $this->again($job, 'contradicting_slot_reply');
                }

                return true;
            }
            match (true) {
                $phase === 'ros' => $this->roster->acknowledge($device, self::owner($job), $code),
                in_array($phase, ['pre', 'fck'], true) && in_array($code, $empty, true), $phase === 'rb' && $code === '0' => $this->save($job, 'sent_fp', ['acked' => true]),
                in_array($phase, ['pre', 'fck'], true) => $this->save($job, 'failed', ['phase' => 'noproof', 'note' => 'unexpected_slot_reply_'.$code]),
                $phase === 'rb' => $this->save($job, 'unknown', ['phase' => 'unread', 'note' => 'read_back_return_'.$code]),
                $code !== '0' => $this->save($job, 'failed', ['phase' => 'rejected', 'note' => $phase.'_return_'.$code]),
                default => $this->save($job, 'pending_fp', ['phase' => $phase === 'usr' ? 'made' : 'verify']),
            };

            return true;
        }, 3);
    }

    /** Fingerprints that arrived from this terminal. Runs after normal storage; never changes it. */
    public function observe(Request $request, Device $device, iterable $rows): void
    {
        if ($this->channel->denial($request, $device) !== null) {
            return;
        }
        if (FingerprintHttpChannel::direct()) {
            $ip = FingerprintHttpChannel::sourceIp($request);
            $this->identity->observe($device, $ip, $rows);
            if (! $this->identity->trusted($device, $ip)) {
                return;
            }
            $this->answers->observe($device, $rows);
            if (($c = $this->control($device)) && ! $c['seen']) {
                foreach ($rows as $row) {
                    if ($row['biometric_type'] === 'fingerprint' && ! empty($row['template_data']) && $row['employee_code'].':'.$row['template_index'] === $c['slot']) {
                        Cache::store('file')->put('fp-http-finger:'.$device->id, ['seen' => true] + $c, 1800);
                    }
                }
            }
        } else {
            $this->probe->observe($device, $rows);
        }
        if (! $this->review->ready()) {
            return;
        }
        DB::connection('sqlsrv')->transaction(function () use ($device, $rows) {
            $jobs = $this->rows()->where('target_device_id', $device->id)->where('target_serial', $device->serial_number)
                ->whereIn('state', self::OPEN)->where('last_result', 'like', 'http:%')->orderBy('id')->lockForUpdate()->get();
            foreach ($jobs as $job) {
                $tag = self::tag($job->last_result);
                foreach ($rows as $row) {
                    if ($tag && $row['biometric_type'] === 'fingerprint' && ! empty($row['template_data'])
                        && TerminalRoster::digest((string) $row['employee_code']) === TerminalRoster::digest((string) $job->employee_code)
                        && (string) $row['template_index'] === (string) $job->finger_slot) {
                        $source = EmployeeBiometric::query()->find($job->source_biometric_id);
                        $this->conclude($job, $tag['phase'], $row['is_valid'] === false ? 'differs'
                            : FingerprintHttpChannel::compare((string) $row['template_data'], trim((string) $job->version_hash), (string) $source?->template_data));
                        break;
                    }
                }
            }
        }, 3);
    }

    /** The slot is occupied. Depending on when that is learned, it confirms the job or stops it. */
    private function conclude(object $job, string $phase, string $result): void
    {
        $same = $result !== 'differs';
        match (true) {
            in_array($phase, ['new', 'again'], true) => null,
            $phase === 'rb' => $same
                ? $this->save($job, 'done', ['phase' => 'verified', 'note' => $result])
                : $this->save($job, 'unknown', ['phase' => 'mismatch', 'note' => 'stored_template_differs']),
            // Between sending and read-back a matching upload is only an echo; the read-back still follows.
            in_array($phase, ['fp', 'verify'], true) => $same ? null
                : $this->save($job, 'unknown', ['phase' => 'mismatch', 'note' => 'other_template_after_sending']),
            default => $same
                ? $this->save($job, 'already_present', ['phase' => 'present', 'note' => $result])
                : $this->save($job, 'conflict', ['phase' => 'occupied', 'note' => 'slot_holds_another_template']),
        };
    }

    // ---- Operator actions --------------------------------------------------

    private function require(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['fp_http' => $message]);
        }
    }

    private function requireUnlocked(string $serial): void
    {
        $this->require(FingerprintHttpChannel::mode() === 'deliver' && FingerprintHttpChannel::listed($serial) && self::notBefore() !== null,
            'HTTP delivery is not enabled for this terminal.');
        $this->require(FingerprintHttpChannel::direct() || FingerprintHttpProbe::result($serial) !== null, 'Run the read check on this terminal first.');
    }

    /** A retry starts from the beginning: every proof is collected again before anything is sent. */
    public function retry(int $id, int $actor): void
    {
        $this->require($actor > 0, 'An operator is required.');
        DB::connection('sqlsrv')->transaction(function () use ($id, $actor) {
            $job = $this->rows()->where('id', $id)->lockForUpdate()->first();
            $this->require($job && in_array($job->state, ['failed', 'unknown', 'stale'], true), 'Only failed, unknown or stale jobs can be retried.');
            $this->requireUnlocked($job->target_serial);
            $tag = self::tag($job->last_result) ?? ['attempt' => 1, 'user' => 'f', 'kind' => 'n'];
            $this->require(FingerprintHttpChannel::direct() || $tag['attempt'] < self::MAX_ATTEMPTS, 'Attempt limit reached. Investigate the terminal.');
            $job->last_result = self::pack(['phase' => 'again'] + $tag);
            $this->save($job, $tag['user'] === 'f' ? 'pending_fp' : 'pending_user', ['phase' => 'again', 'attempt' => $tag['attempt'] % self::MAX_ATTEMPTS + 1]);
            TerminalRegistry::audit($job->target_serial, 'fp_http_retry', "job $id", $actor);
        });
    }

    /**
     * Office loop: copies the reviewed TEST finger of the office terminal to a second,
     * unused TEST number on that same terminal. No branch and no employee is involved.
     */
    public function queueOffice(int $biometric, string $pin, int $actor): int
    {
        $this->require($actor > 0 && $this->review->ready(), 'Delivery unavailable.');
        $this->requireUnlocked(EmployeeEnrollment::OFFICE_SERIAL);

        return DB::connection('sqlsrv')->transaction(function () use ($biometric, $pin, $actor) {
            $device = Device::query()->where('serial_number', EmployeeEnrollment::OFFICE_SERIAL)->lockForUpdate()->limit(2)->get();
            $this->require($device->count() === 1 && $device->first()->status === Device::STATUS_ACTIVE, 'Office terminal is not active.');
            $device = $device->first();
            $row = EmployeeBiometric::query()->whereKey($biometric)->lockForUpdate()->first();
            $this->require($row && $this->officeSource($row, $device), 'Use the office TEST finger after approving it as a source on the dashboard.');
            $this->require($pin !== (string) $row->employee_code && app(EmployeeEnrollment::class)->officePinFree($pin), 'Choose an unused TEST number.');
            $this->require(! $this->rows()->where('target_device_id', $device->id)->whereIn('state', self::OPEN)->exists(), 'Another office delivery is open.');
            $hash = strtoupper(hash('sha256', (string) $row->template_data));
            $this->require(! $this->rows()->where('source_biometric_id', $row->id)->where('version_hash', $hash)
                ->where('target_device_id', $device->id)->exists(), 'This template was already used. Retry that job or capture a new TEST finger.');
            $id = (int) $this->rows()->insertGetId([
                'source_biometric_id' => $row->id, 'version_hash' => $hash, 'source_device_id' => $device->id,
                'target_device_id' => $device->id, 'target_serial' => $device->serial_number, 'employee_code' => $pin,
                'user_name' => 'TEST HTTP', 'finger_slot' => (int) $row->template_index, 'approved_by' => $actor, 'state' => 'pending_user',
                'last_result' => 'http:new:1:u:o', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            TerminalRegistry::audit($device->serial_number, 'fp_http_office_test', "job $id", $actor);

            return $id;
        });
    }

    private function officeSource(EmployeeBiometric $row, Device $device): bool
    {
        // A punch with the TEST number leaves a "User 9090xx" placeholder. Any real name means a real person.
        $person = $row->employee_id ? Employee::withTrashed()->find($row->employee_id) : null;
        if ($row->employee_id && $person?->name !== 'User '.$row->employee_code) {
            return false;
        }

        return (int) $row->device_id === (int) $device->id && $row->biometric_type === 'fingerprint'
            && in_array((string) $row->employee_code, OfficeEnrollmentTest::CANDIDATES, true)
            && preg_match('/^[0-9]$/D', (string) $row->template_index) === 1 && $row->is_valid !== false
            && app(OfficeFingerprintInbox::class)->approved((int) $row->id, strtoupper(hash('sha256', (string) $row->template_data)));
    }

    /**
     * Puts a stored fingerprint back on the terminal it came from, for a person who is in the directory.
     * Same proofs as any delivery: nothing is sent over an existing user or an occupied slot.
     */
    public function queueRestore(int $biometric, int $actor): int
    {
        $this->require($actor > 0 && $this->review->ready(), 'Delivery unavailable.');
        $this->requireUnlocked(EmployeeEnrollment::OFFICE_SERIAL);

        return DB::connection('sqlsrv')->transaction(function () use ($biometric, $actor) {
            $device = Device::query()->where('serial_number', EmployeeEnrollment::OFFICE_SERIAL)->lockForUpdate()->limit(2)->get();
            $this->require($device->count() === 1 && $device->first()->status === Device::STATUS_ACTIVE, 'Office terminal is not active.');
            $device = $device->first();
            $row = EmployeeBiometric::query()->whereKey($biometric)->lockForUpdate()->first();
            $name = $row ? $this->restorable($row, $device) : null;
            $this->require($name !== null, 'This fingerprint cannot be sent back: check the employee record and the stored copy.');
            $this->require(! $this->rows()->where('target_device_id', $device->id)->whereIn('state', self::OPEN)->exists(), 'Another delivery is open on this terminal.');
            $this->require(! app(EmployeeEnrollment::class)->occupied($device), 'An enrollment is open on this terminal.');
            $hash = strtoupper(hash('sha256', (string) $row->template_data));
            $values = ['employee_code' => (string) $row->employee_code, 'user_name' => $name, 'finger_slot' => (int) $row->template_index,
                'approved_by' => $actor, 'state' => 'pending_user', 'updated_at' => now('UTC')];
            $old = $this->rows()->where('source_biometric_id', $row->id)->where('version_hash', $hash)->where('target_device_id', $device->id)->lockForUpdate()->first();
            if ($old) {
                // The next attempt number keeps late replies of the previous run from being taken for this one.
                $attempt = (self::tag($old->last_result)['attempt'] ?? 0) % self::MAX_ATTEMPTS + 1;
                $this->rows()->where('id', $old->id)->update($values + ['last_result' => "http:again:$attempt:u:r"]);
                $id = (int) $old->id;
            } else {
                $id = (int) $this->rows()->insertGetId($values + ['source_biometric_id' => $row->id, 'version_hash' => $hash, 'source_device_id' => $device->id,
                    'target_device_id' => $device->id, 'target_serial' => $device->serial_number, 'last_result' => 'http:new:1:u:r', 'created_at' => now('UTC')]);
            }
            TerminalRegistry::audit($device->serial_number, 'fp_http_restore', "job $id", $actor);

            return $id;
        });
    }

    /** The directory name to send, or null when this copy must not go back. */
    private function restorable(EmployeeBiometric $row, Device $device): ?string
    {
        if ((int) $row->device_id !== (int) $device->id || $row->biometric_type !== 'fingerprint' || $row->is_valid === false || ! $row->template_data
            || ! preg_match('/^[1-9]\d{0,23}$/D', (string) $row->employee_code) || ! preg_match('/^[0-9]$/D', (string) $row->template_index)) {
            return null;
        }
        $person = app(EmployeeEnrollment::class)->lookup((string) $row->employee_code);

        return $person && $person['issue'] === '' ? $person['label'] : null;
    }

    /** Distribution to this terminal is switched on. Whether it can take a particular finger is decided by its own answers. */
    public static function delivers(string $serial): bool
    {
        return FingerprintHttpChannel::mode() === 'deliver' && FingerprintHttpChannel::direct() && FingerprintHttpChannel::listed($serial) && self::notBefore() !== null;
    }

    /** One line per branch for a finger: ['id', 'device', 'open', 'ok', 'retry', 'text']. */
    public function branches(int $biometric, int $source): array
    {
        $steps = ['ask' => 'Checking the employee', 'quiet' => 'Checking the employee', 'ctl' => 'Checking the employee', 'heard' => 'Checking the employee', 'chk' => 'Checking the employee', 'proved' => 'Checking the finger', 'pre' => 'Checking the finger', 'still' => 'Checking the finger', 'fct' => 'Checking the finger', 'sound' => 'Checking the finger', 'fck' => 'Checking the finger', 'clear' => 'Ready to write',
            'usr' => 'Adding the employee', 'made' => 'Sending the fingerprint', 'fp' => 'Sending the fingerprint', 'verify' => 'Reading it back', 'rb' => 'Reading it back'];
        $ends = ['done' => 'Done · read back and identical', 'already_present' => 'Already there', 'conflict' => 'Held · something else is stored there', 'rejected' => 'Rejected'];

        return $this->rows()->where('source_biometric_id', $biometric)->where('target_device_id', '<>', $source)->where('target_device_id', '>', 0)->orderBy('id')->get()
            ->map(function ($job) use ($steps, $ends) {
                $tag = self::tag($job->last_result);
                $open = in_array($job->state, self::OPEN, true);
                $wait = $open && in_array($tag['phase'] ?? 'new', ['new', 'again'], true) ? FingerprintHttpChannel::lastNote((new Device)->forceFill(['id' => $job->target_device_id])) : null;

                return ['id' => (int) $job->id, 'device' => (int) $job->target_device_id, 'open' => $open, 'ok' => in_array($job->state, ['done', 'already_present'], true),
                    'retry' => $tag && in_array($job->state, ['failed', 'unknown', 'stale'], true),
                    'text' => $open ? ($steps[$tag['phase'] ?? ''] ?? 'Waiting for the terminal').($wait && $wait['reason'] ? ' · '.str_replace('_', ' ', $wait['reason']) : '')
                        : ($ends[$job->state] ?? 'Not completed').(in_array($job->state, ['done', 'already_present'], true) || empty($tag['note']) ? '' : ' · '.str_replace('_', ' ', $tag['note']))];
            })->all();
    }

    public function retryBranches(int $biometric, int $source, int $actor): int
    {
        $ids = array_column(array_filter($this->branches($biometric, $source), fn ($b) => $b['retry']), 'id');
        foreach ($ids as $id) {
            $this->retry($id, $actor);
        }

        return count($ids);
    }

    /** Whether the page may offer it, without revealing why not. */
    public static function restores(string $serial): bool
    {
        return $serial === EmployeeEnrollment::OFFICE_SERIAL && FingerprintHttpChannel::mode() === 'deliver'
            && FingerprintHttpChannel::listed($serial) && self::notBefore() !== null;
    }

    /** Progress for the page: what is happening and whether a punch is needed for it to continue. */
    public function restoreStatus(int $biometric, int $device): array
    {
        $job = $this->rows()->where('source_biometric_id', $biometric)->where('target_device_id', $device)->orderByDesc('id')->first();
        if (! $job) {
            return ['open' => false, 'state' => null, 'phase' => '', 'note' => null, 'punch' => false];
        }
        $tag = self::tag($job->last_result);
        $open = in_array($job->state, self::OPEN, true);
        $age = time() - strtotime($job->updated_at.' UTC');

        return ['open' => $open, 'state' => $job->state, 'phase' => $tag['phase'] ?? '', 'note' => $tag['note'] ?? null,
            // The terminal reports its user count only after a punch or a change of its own.
            'punch' => $open && $tag && ! FingerprintHttpChannel::direct() && (in_array($tag['phase'], ['new', 'again', 'clear'], true) || ($tag['phase'] === 'ros' && $age >= 30) || ($tag['phase'] === 'made' && $age >= 45))];
    }

    private function office(Device $device, object $job): ?string
    {
        $row = EmployeeBiometric::query()->whereKey($job->source_biometric_id)->lockForUpdate()->first();
        if (self::tag($job->last_result)['kind'] === 'r') {
            if (! $row || $device->serial_number !== EmployeeEnrollment::OFFICE_SERIAL || (string) $row->employee_code !== (string) $job->employee_code
                || $this->restorable($row, $device) !== $job->user_name || ! hash_equals(trim($job->version_hash), strtoupper(hash('sha256', (string) $row->template_data)))) {
                $this->save($job, 'stale', ['phase' => 'blocked', 'note' => 'stored_copy_or_person_changed']);

                return null;
            }

            return $this->command($job, $row, $device, $device);
        }
        $pin = (string) $job->employee_code;
        $safe = $device->serial_number === EmployeeEnrollment::OFFICE_SERIAL && $row && $this->officeSource($row, $device)
            && hash_equals(trim($job->version_hash), strtoupper(hash('sha256', (string) $row->template_data)))
            && in_array($pin, OfficeEnrollmentTest::CANDIDATES, true) && $pin !== (string) $row->employee_code
            && ! DB::connection('legacy_sqlsrv')->table('dbo.Employee')->where('BadgeNumber', $pin)->exists()
            && ! EmployeeBiometric::query()->where('device_id', $device->id)->where('employee_code', $pin)->exists();
        if (! $safe) {
            $this->save($job, 'stale', ['phase' => 'blocked', 'note' => 'office_test_changed']);

            return null;
        }

        return $this->command($job, $row, $device, $device);
    }
}
