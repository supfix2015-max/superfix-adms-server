<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/** One fixed lab prompt. No directory writes, template delivery or changes to command privileges. */
final class OfficeEnrollmentTest
{
    public const PIN = '909091';
    private const KEY = 'office-ua300:prompt:v1';
    private const TTL = 120;
    private const KEEP = 900;

    private function cache() { return Cache::store('file'); }

    public function status(): ?array
    {
        $s = $this->cache()->get(self::KEY);
        if (!$s) return null;
        if ($s['state']==='waiting' && time() >= $s['until']) $s['state']='expired';
        if ($s['state']==='sent' && time() >= $s['sent']+240) $s['state']='unconfirmed';
        return $s;
    }

    private function save(array $s): void
    {
        if (!$this->cache()->put(self::KEY,$s,self::KEEP)) throw new \RuntimeException('Test state unavailable');
    }

    public function start(Device $d,int $actor,EmployeeEnrollment $enrollment): void
    {
        $this->cache()->lock(self::KEY.':lock',30)->block(3,function () use ($d,$actor,$enrollment) {
            $previous=$this->status();
            $poll=($d->raw_config ?? [])[PushDiagnostics::POLL]['at'] ?? 0;
            $reason=match (true) {
                $actor<1 || $d->serial_number!==EmployeeEnrollment::OFFICE_SERIAL => 'Invalid office test request.',
                !is_int($poll) || $poll<=0 => 'No office command poll recorded. Wait for /iclock/getrequest.',
                $poll>time() => 'Office poll timestamp is ahead of server time.',
                $poll<=time()-180 => 'Last office command poll was '.(time()-$poll).' seconds ago. Wait for a fresh poll.',
                $previous && time()<$previous['until']+240 => 'Retry in '.($previous['until']+240-time()).' seconds.',
                default => $enrollment->officeTestBlocker($d),
            };
            if ($reason!==null) throw ValidationException::withMessages(['office_test'=>$reason]);
            $this->save(['state'=>'waiting','device'=>(int)$d->id,'actor'=>$actor,
                'wire'=>random_int(510000000,519999999),'until'=>time()+self::TTL,
                'sent'=>null,'code'=>null,'upload'=>false]);
        });
    }

    public function cancel(): void
    {
        $this->cache()->lock(self::KEY.':lock',30)->block(3,function () {
            $s=$this->status();
            if (($s['state']??null)==='waiting') {
                $s['state']='cancelled';
                $this->save($s);
            }
        });
    }

    private function matches(Device $d,?array $s): bool
    {
        return $s && $d->serial_number===EmployeeEnrollment::OFFICE_SERIAL && (int)$d->id===$s['device'];
    }

    public function poll(Device $d,EmployeeEnrollment $enrollment): ?string
    {
        if ($d->serial_number!==EmployeeEnrollment::OFFICE_SERIAL || ($this->status()['state']??null)!=='waiting') return null;
        return $this->cache()->lock(self::KEY.':lock',30)->block(2,function () use ($d,$enrollment) {
            $s=$this->status();
            if (!$this->matches($d,$s) || $s['state']!=='waiting') return null;
            if ($enrollment->officeTestBlocker($d)!==null || time()>=$s['until']) {
                $s['state']='held';
                $this->save($s);
                return null;
            }
            if (!$this->cache()->add(self::KEY.':once:'.$s['wire'],true,self::KEEP)) return null;
            $s['state']='sent';
            $s['sent']=time();
            $this->save($s);
            return "C:{$s['wire']}:ENROLL_FP PIN=".self::PIN."\tFID=2\tRETRY=3\tOVERWRITE=0";
        });
    }

    // Replies are observations only and cannot approve a registration.
    public function reply(Device $d,array $record): bool
    {
        $id=(string)($record['ID']??$record['CmdID']??$record['id']??'');
        $code=trim((string)($record['Return']??$record['return']??''));
        $cmd=strtoupper(trim((string)($record['CMD']??$record['Command']??$record['cmd']??'')));
        if (!preg_match('/^51[0-9]{7}$/D',$id) || $cmd!=='ENROLL_FP' || !preg_match('/^-?[0-9]{1,9}$/D',$code)) return false;
        return $this->cache()->lock(self::KEY.':lock',10)->block(2,function () use ($d,$id,$code) {
            $s=$this->status();
            if (!$this->matches($d,$s) || (string)$s['wire']!==$id || $s['state']!=='sent') return false;
            $s['code']=(int)$code;
            $s['state']='reply';
            $this->save($s);
            return true;
        });
    }

    public function observed(Device $d,iterable $rows): void
    {
        foreach ($rows as $row) {
            if ($row['employee_code']!==self::PIN || $row['template_index']!=='2'
                || $row['biometric_type']!=='fingerprint' || empty($row['template_data'])) continue;
            $this->cache()->lock(self::KEY.':lock',10)->block(2,function () use ($d) {
                $s=$this->status();
                if ($this->matches($d,$s) && in_array($s['state'],['sent','reply'],true)
                    && time()<$s['sent']+240 && !$s['upload']) {
                    $s['upload']=true;
                    $this->save($s);
                }
            });
            return;
        }
    }
}
