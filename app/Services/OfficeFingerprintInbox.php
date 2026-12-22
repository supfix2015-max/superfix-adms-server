<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Validation\ValidationException;

/** Review office receipts independently of HR identities and branch delivery. */
final class OfficeFingerprintInbox
{
    private const EVENTS = ['office_fp_accepted'=>'Accepted locally','office_fp_rejected'=>'Rejected locally','office_fp_source'=>'Source approved'];

    private function office(): ?int
    {
        $ids=Device::query()->where('serial_number',EmployeeEnrollment::OFFICE_SERIAL)
            ->limit(2)->pluck('id');
        return $ids->count()===1 ? (int)$ids->first() : null;
    }

    private function records(int $office)
    {
        return TerminalRegistry::db()->table('adms.employee_biometrics')
            ->where('device_id',$office)->where('biometric_type','fingerprint')
            ->whereRaw('DATALENGTH(template_data) > 0')
            ->select(['id','device_id','employee_code','template_index','is_valid','updated_at'])
            ->selectRaw(FingerprintReviewService::HASH_SQL.' AS version_hash');
    }

    public static function reference(object $row): string
    {
        return FingerprintApproval::stamp(0,'office-receipt-v1',[
            (int)$row->device_id,(int)$row->id,(string)$row->employee_code,
            (string)$row->template_index,(string)$row->is_valid,(string)$row->version_hash,
        ]);
    }

    public static function eligible(object $row): bool
    {
        return ($row->is_valid===null || (int)$row->is_valid===1)
            && preg_match('/^[0-9]{1,32}$/D',(string)$row->employee_code)===1
            && preg_match('/^[0-9]$/D',(string)$row->template_index)===1
            && preg_match('/^[A-F0-9]{64}$/D',(string)$row->version_hash)===1;
    }

    private function decisions(array $refs)
    {
        return TerminalRegistry::db()->table(TerminalRegistry::EVENTS)
            ->where('serial',EmployeeEnrollment::OFFICE_SERIAL)
            ->whereIn('event_name',array_keys(self::EVENTS))->whereIn('detail',$refs);
    }

    public function approved(int $id,string $hash,?string $reference=null): bool
    {
        $office=$this->office();
        $row=$office?$this->records($office)->where('id',$id)->first():null;
        if (!$row || !self::eligible($row) || !hash_equals((string)$row->version_hash,$hash)) return false;
        if ($reference!==null && !hash_equals(self::reference($row),$reference)) return false;
        $events=$this->decisions([self::reference($row)])->get(['event_name']);
        $ok=false;
        foreach ($events as $event) {
            if ($event->event_name==='office_fp_rejected') return false;
            if ($event->event_name==='office_fp_source') $ok=true;
        }
        return $ok;
    }

    public function dashboard(): ?array
    {
        try {
            $office=$this->office();
            if (!$office) return ['items'=>[], 'page'=>null];
            $page=$this->records($office)->orderByDesc('updated_at')->orderByDesc('id')
                ->simplePaginate(8,['*'],'office_page');
            $items=[];
            foreach ($page as $row) {
                $ref=self::reference($row);
                $items[$ref]=['id'=>(int)$row->id,'pin'=>(string)$row->employee_code,
                    'slot'=>(string)$row->template_index,'time'=>$row->updated_at,
                    'status'=>self::eligible($row)?'Pending':'Check record'];
            }
            if ($items) {
                foreach ($this->decisions(array_keys($items))->get(['detail','event_name']) as $event) {
                    if ($event->event_name==='office_fp_accepted' && $items[$event->detail]['status']!=='Pending') continue;
                    $items[$event->detail]['status']=self::EVENTS[$event->event_name];
                }
            }
            // Keep hashes out of the rendered paginator.
            $page->setCollection(collect(array_values($items)));
            return compact('items','page');
        } catch (\Throwable $e) {
            logger()->warning('Office receipts unavailable',['exception'=>get_class($e)]);
            return null;
        }
    }

    public function review(int $id,string $reference,string $choice,int $actor): void
    {
        $event=match($choice) {
            'source'=>'office_fp_source','accept'=>'office_fp_accepted','reject'=>'office_fp_rejected',default=>null,
        };
        if (!$event || $actor<1) abort(403);
        TerminalRegistry::db()->transaction(function () use ($id,$reference,$event,$actor) {
            $office=$this->office();
            $row=$office?$this->records($office)->where('id',$id)->lockForUpdate()->first():null;
            if (!$row || !self::eligible($row) || !hash_equals(self::reference($row),$reference)
                || ($event==='office_fp_source'
                    ? $this->decisions([$reference])->whereIn('event_name',['office_fp_rejected','office_fp_source'])->exists()
                    : $this->decisions([$reference])->exists())) {
                throw ValidationException::withMessages(['office'=>'Record changed or already reviewed. Refresh the dashboard.']);
            }
            TerminalRegistry::audit(EmployeeEnrollment::OFFICE_SERIAL,$event,$reference,$actor);
        },3);
    }
}
