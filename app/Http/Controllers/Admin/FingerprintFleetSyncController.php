<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\FingerprintFleetSync;
use App\Services\FingerprintReviewService;
use Illuminate\Http\Request;

/** Missing fingerprints per terminal: read, compare, approve all or one by one, and send chosen people from the database. */
final class FingerprintFleetSyncController extends Controller
{
    private const ROUTE = 'admin.biometrics.sync';
    private const PER_PAGE = 25;
    /** Seconds of one request spent on recording approvals. The page continues by itself. */
    private const SLICE = 10.0;

    public function __invoke(Request $request, FingerprintFleetSync $sync, FingerprintReviewService $review)
    {
        abort_unless(strcasecmp($request->getHost(), 'at2.superfix.ae') === 0, 404);
        abort_unless($review->ready(), 409);
        $actor = (int) $request->user()->getAuthIdentifier();
        if ($request->isMethod('post')) {
            return $this->act($request, $sync, $actor);
        }
        $request->validate(['device' => 'nullable|integer|min:1', 'q' => 'nullable|string|max:80', 'page' => 'nullable|integer|min:1',
            'run' => ['nullable', 'regex:/^[0-9a-f]{32}$/D'], 'tab' => 'nullable|in:missing,send,held']);
        $snapshot = $sync->snapshot();
        $tab = $request->input('tab') ?: 'missing';
        $device = (int) $request->input('device') ?: null;
        $device = isset($snapshot['devices'][$device]) ? $device : null;
        $q = trim((string) $request->input('q'));
        $matches = fn ($code) => $q === '' || mb_stripos($code.' '.$snapshot['people'][$code]['name'], $q) !== false;

        $everything = $sync->plan($snapshot);
        $offers = [];
        foreach ($snapshot['devices'] as $id => $row) {
            $plan = $sync->plan($snapshot, $id);
            $offers[$id] = ['copies' => FingerprintFleetSync::copies($plan), 'stamp' => FingerprintFleetSync::stamp($actor, $plan)]
                + $this->count($snapshot['people'], $id);
        }
        $rows = $held = [];
        foreach ($snapshot['people'] as $code => $person) {
            if (! $matches($code)) {
                continue;
            }
            $choices = $this->choices($snapshot, (string) $code, $actor);
            $shown = $device === null ? $choices : array_intersect_key($choices, [$device => 1]);
            if ($shown) {
                $rows[$code] = ['name' => $person['name'], 'choices' => $shown];
            }
            foreach ($person['slots'] as $finger => $slot) {
                if ($slot['reason'] !== '') {
                    $held[$code]['name'] = $person['name'];
                    $held[$code]['reasons'][$slot['reason']][] = $finger;
                }
            }
        }
        $total = count($rows);
        $page = min(max(1, (int) $request->input('page', 1)), max(1, (int) ceil($total / self::PER_PAGE)));

        return response()->view('admin.biometrics.sync', [
            'devices' => $snapshot['devices'], 'offers' => $offers, 'tab' => $tab, 'device' => $device, 'q' => $q,
            'all' => ['copies' => FingerprintFleetSync::copies($everything), 'stamp' => FingerprintFleetSync::stamp($actor, $everything)],
            'rows' => array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE, true), 'total' => $total, 'page' => $page, 'pages' => (int) ceil($total / self::PER_PAGE),
            'held' => $held, 'people' => $tab === 'send' ? $this->senders($snapshot, $actor) : [],
            'run' => $request->input('run') ? $sync->proceed($request->input('run'), $actor, 0) : null, 'token' => $request->input('run'),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function count(array $people, int $device): array
    {
        $n = ['present' => 0, 'missing' => 0, 'queued' => 0, 'failed' => 0, 'conflict' => 0];
        foreach ($people as $person) {
            foreach ($person['slots'] as $slot) {
                $state = $slot['cells'][$device][0];
                // What cannot be sent is listed under "On hold", not counted as missing.
                if ($slot['reason'] === '' || $state === 'present') {
                    $n[$state]++;
                }
            }
        }

        return $n;
    }

    private function digest(int $actor, string $code, array $slots): string
    {
        return substr(FingerprintFleetSync::stamp($actor, [$code, array_map(fn ($s) => [$s['source'], $s['hash'], $s['reason']], $slots)]), 0, 20);
    }

    /** Terminals that one person can be sent to: id => [fingers, state, note, value]. */
    private function choices(array $snapshot, string $code, int $actor): array
    {
        $slots = $snapshot['people'][$code]['slots'];
        $digest = $this->digest($actor, $code, $slots);
        $out = [];
        foreach ($slots as $finger => $slot) {
            foreach ($slot['reason'] === '' ? $slot['cells'] : [] as $id => [$state, $note]) {
                if (in_array($state, FingerprintFleetSync::BY_HAND, true) && $snapshot['devices'][$id]['blocker'] === null) {
                    $out[$id] ??= ['fingers' => [], 'notes' => [], 'value' => "$code|$id|$digest"];
                    $out[$id]['fingers'][] = $finger;
                    if ($state !== 'missing') {
                        $out[$id]['notes'][] = "finger $finger: ".($state === 'conflict' ? 'held, ' : 'failed, ').$note;
                    }
                }
            }
        }

        return $out;
    }

    /** Everybody with a fingerprint in the database, for "send from the database". */
    private function senders(array $snapshot, int $actor): array
    {
        $out = [];
        foreach ($snapshot['people'] as $code => $person) {
            $ready = array_filter($person['slots'], fn ($s) => $s['reason'] === '');
            $on = [];
            foreach ($ready as $slot) {
                foreach ($slot['cells'] as $id => [$state]) {
                    $on[$id] = ($on[$id] ?? true) && $state === 'present';
                }
            }
            $out[$code] = ['name' => $person['name'], 'fingers' => array_keys($ready), 'value' => $code.'|'.$this->digest($actor, (string) $code, $person['slots']),
                'reason' => $ready ? '' : ($person['reason'] ?: (string) reset($person['slots'])['reason']), 'complete' => count(array_filter($on))];
        }

        return $out;
    }

    private function act(Request $request, FingerprintFleetSync $sync, int $actor)
    {
        $action = $request->validate(['action' => 'required|in:collect,save,approve_all,approve_some,send,stop,continue'])['action'];
        $back = fn (string $message, bool $ok = true, array $query = []) => redirect()->route(self::ROUTE, array_filter($query + ['device' => $request->input('view')]))->with($ok ? 'success' : 'error', $message);
        if ($action === 'collect') {
            $names = $sync->collect($actor, $request->integer('device') ?: null);

            return $names ? $back('Reading '.count($names).' terminals: '.implode(', ', $names).'. This takes a few minutes. Do not enroll anybody on them meanwhile.')
                : $back('No terminal was asked. They are offline, not allowed to be read, or were read a moment ago.', false);
        }
        if ($action === 'save') {
            $r = $sync->save($actor);

            return $back("{$r['saved']} new fingerprints saved in the database.".($r['changed'] ? " {$r['changed']} differ from the saved copy of the same terminal and were left alone." : '')
                .($r['unrecognised'] ? " {$r['unrecognised']} were not saved, because the terminal did not return any fingerprint the server knows from it." : ''), $r['saved'] > 0);
        }
        if ($action === 'stop') {
            $n = $sync->stop((int) $request->validate(['device' => 'required|integer|min:1'])['device'], $actor);

            return $back("$n waiting copies taken back. A finger that was already started is finished.");
        }
        if ($action === 'continue') {
            return $this->proceed($request, $sync, $request->validate(['run' => ['required', 'regex:/^[0-9a-f]{32}$/D']])['run'], $actor);
        }

        $snapshot = $sync->snapshot();
        $changed = 0;
        if ($action === 'approve_all') {
            $data = $request->validate(['device' => 'nullable|integer|min:1', 'stamp' => 'required|string|size:64']);
            $plan = $sync->plan($snapshot, isset($data['device']) ? (int) $data['device'] : null);
            if (! hash_equals(FingerprintFleetSync::stamp($actor, $plan), $data['stamp'])) {
                return $back('The list changed since the page was opened. Check the new numbers and approve again.', false);
            }
        } else {
            $only = [];
            if ($action === 'approve_some') {
                $picked = $request->validate(['items' => 'required|array|max:900', 'items.*' => ['string', 'regex:/^\d{1,32}\|\d{1,9}\|[0-9a-f]{20}$/D']], ['items.required' => 'Choose at least one name.'])['items'];
                $picked = array_map(fn ($v) => explode('|', $v), $picked);
            } else {
                $data = $request->validate(['people' => 'required|array|max:900', 'people.*' => ['string', 'regex:/^\d{1,32}\|[0-9a-f]{20}$/D'], 'devices' => 'required|array|max:200', 'devices.*' => 'integer|min:1'],
                    ['people.required' => 'Choose at least one employee.', 'devices.required' => 'Choose at least one device.']);
                $picked = [];
                foreach ($data['people'] as $v) {
                    foreach ($data['devices'] as $id) {
                        $picked[] = [explode('|', $v)[0], $id, explode('|', $v)[1]];
                    }
                }
            }
            foreach ($picked as [$code, $id, $digest]) {
                $person = $snapshot['people'][$code] ?? null;
                if ($person && hash_equals($this->digest($actor, $code, $person['slots']), $digest)) {
                    $only[$code][] = (int) $id;
                } else {
                    $changed++;
                }
            }
            $plan = $sync->plan($snapshot, null, $only);
        }
        if (! $plan) {
            return $back($changed ? 'The fingerprints changed since the page was opened. Choose again.' : 'Nothing to send: the chosen devices have these fingerprints, are waiting for them, or cannot receive them.', false,
                $action === 'send' ? ['tab' => 'send'] : []);
        }

        return $this->proceed($request, $sync, $sync->begin($plan, $actor), $actor);
    }

    private function proceed(Request $request, FingerprintFleetSync $sync, string $run, int $actor)
    {
        $state = $sync->proceed($run, $actor, self::SLICE);
        $to = fn (array $query) => redirect()->route(self::ROUTE, array_filter($query + ['device' => $request->input('view')]));
        if (! $state) {
            return $to([])->with('error', 'This list expired. What was recorded so far is kept; approve the rest again.');
        }
        if ($state['left']) {
            return $to(['run' => $run]);
        }

        return $to([])->with($state['added'] ? 'success' : 'error', "{$state['added']} fingerprint copies approved and waiting for their devices."
            .($state['held'] ? " {$state['held']} were not queued: already there, on their way, or held for review." : ''));
    }
}
