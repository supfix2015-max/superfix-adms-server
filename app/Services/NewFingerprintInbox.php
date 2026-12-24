<?php

namespace App\Services;

use App\Models\EmployeeBiometric;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NewFingerprintInbox
{
    public function __construct(private FingerprintReviewService $reviews) {}

    private function pending($targets)
    {
        // Elect one registered source per badge, slot and template version.
        // Exclude historical copies and every decision, including rejections.
        $hash = FingerprintReviewService::HASH_SQL;
        $versions = DB::connection('sqlsrv')->table('adms.employee_biometrics')
            ->where('biometric_type', EmployeeBiometric::TYPE_FINGERPRINT)
            ->whereIntegerInRaw('device_id', $targets->keys()->all())
            ->whereRaw('(is_valid IS NULL OR is_valid = 1) AND DATALENGTH(template_data) > 0')
            ->whereRaw("LEN(employee_code) BETWEEN 1 AND 32 AND employee_code NOT LIKE '%[^0-9]%'")
            ->whereRaw("DATALENGTH(CONVERT(nvarchar(64), template_index)) = 2 AND UNICODE(CONVERT(nvarchar(64), template_index)) BETWEEN 48 AND 57")
            ->select(['id','device_id','employee_code','updated_at'])
            ->selectRaw("UNICODE(CONVERT(nvarchar(64), template_index)) - 48 AS template_index, $hash AS version_hash, ROW_NUMBER() OVER
                (PARTITION BY employee_code, template_index, $hash ORDER BY id) AS copy_number");

        return DB::connection('sqlsrv')->query()->fromSub($versions, 'v')
            ->where('copy_number', 1)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('adms.fingerprint_baseline as b')
                ->whereColumn('b.employee_code','v.employee_code')
                ->whereColumn('b.finger_slot','v.template_index')
                ->whereColumn('b.version_hash','v.version_hash'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from(FingerprintReviewService::TABLE.' as r')
                ->where(fn($match) => $match->whereColumn('r.employee_code','v.employee_code')
                    ->orWhereColumn('r.source_biometric_id','v.id'))
                ->whereColumn('r.finger_slot','v.template_index')
                ->whereColumn('r.version_hash','v.version_hash'));
    }

    public function count(): int
    {
        $targets = $this->reviews->ready() ? $this->reviews->targets()->keyBy('id') : collect();

        return $targets->isEmpty() ? 0 : $this->pending($targets)->count();
    }

    public function dashboard(): ?array
    {
        try {
            if (!$this->reviews->ready()) return null;
            $targets = $this->reviews->targets()->keyBy('id');
            if ($targets->isEmpty()) return null;
            $pending = $this->pending($targets)->orderByDesc('updated_at')->orderByDesc('id')
                ->simplePaginate(10, ['*'], 'fingerprints');
            $identityReady = app(FingerprintIdentityService::class)->describe($pending->getCollection());
            return compact('targets','pending','identityReady');
        } catch (\Throwable $e) {
            // Never log biometric payloads or database bindings.
            logger()->warning('Fingerprint inbox unavailable', ['exception'=>get_class($e)]);
            return null;
        }
    }

    public function identity(int $id,string $hash,string $mode,string $code,string $name,
        ?int $actor=null,?array $preview=null): array
    {
        return DB::connection('sqlsrv')->transaction(function () use ($id,$hash,$mode,$code,$name,$actor,$preview) {
            EmployeeBiometric::on('sqlsrv')->whereKey($id)->lockForUpdate()->firstOrFail(['id']);
            $targets = $this->reviews->targets()->keyBy('id');
            $row = $this->pending($targets)->where('v.id',$id)->where('v.version_hash',$hash)->first();
            if (!$row || ($actor!==null && (!$preview || (int)$row->device_id!==$preview['device']
                || (string)$row->employee_code!==$preview['source'] || (int)$row->template_index!==$preview['slot']))) {
                throw ValidationException::withMessages(['identity'=>'Fingerprint changed or reviewed. Refresh the page.']);
            }
            return app(FingerprintIdentityService::class)->resolve($row,$mode,$code,$name,$actor);
        });
    }

    public function decide(int $id, string $hash, bool $approve, bool $createUser, int $actor, ?string $expected=null): int
    {
        return DB::connection('sqlsrv')->transaction(function () use ($id,$hash,$approve,$createUser,$actor,$expected) {
            EmployeeBiometric::on('sqlsrv')->whereKey($id)->lockForUpdate()->firstOrFail(['id']);
            $targets = $this->reviews->targets()->keyBy('id');
            $row = $this->pending($targets)->where('v.id',$id)->where('v.version_hash',$hash)->first();
            if (!$row) {
                throw ValidationException::withMessages(['version'=>'Fingerprint changed or already reviewed. Refresh the page.']);
            }
            $ids = $targets->except([(int)$row->device_id])->keys()->sort()->values()->all();
            if ($approve && !$ids) {
                throw ValidationException::withMessages(['devices'=>'No other registered devices available.']);
            }
            return $this->reviews->decide($id,$hash,$approve ? 'approve' : 'reject',
                $approve ? $ids : [],$approve && $createUser,$actor,$expected);
        }, 3);
    }
}
