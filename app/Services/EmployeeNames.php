<?php

namespace App\Services;

use App\Models\Employee;
use Illuminate\Support\Facades\DB;

/**
 * Names for people the terminals only know by number. A punch carries no name, so its employee record is called
 * "User 12345"; the name is read from the original directory when a page is shown. Nothing is stored: a stored copy
 * would differ from the directory after HR corrects a name there, and different names hold a person's fingerprints.
 */
final class EmployeeNames
{
    /** @var array<string,string>|null badge => name, read once per request */
    private ?array $directory = null;

    public static function placeholder(Employee $employee): bool
    {
        $badge = trim((string) $employee->employee_id);

        return $badge !== '' && strcasecmp(trim((string) $employee->name), 'User '.$badge) === 0;
    }

    public function of(Employee $employee): string
    {
        return (self::placeholder($employee) ? $this->directory()[trim((string) $employee->employee_id)] ?? null : null)
            ?? $employee->full_name;
    }

    /** @return list<string> badges whose directory name contains the text */
    public function matching(string $text): array
    {
        $found = array_filter($this->directory(), fn ($name) => mb_stripos($name, trim($text)) !== false);

        return array_slice(array_map('strval', array_keys($found)), 0, 1000); // SQL Server takes 2,100 parameters
    }

    private function directory(): array
    {
        if ($this->directory !== null) {
            return $this->directory;
        }
        $names = $twice = [];
        try {
            foreach (DB::connection('legacy_sqlsrv')->table('dbo.Employee')->whereNotNull('BadgeNumber')->get(['BadgeNumber', 'NAME']) as $row) {
                $badge = trim((string) $row->BadgeNumber);
                $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $row->NAME));
                if (isset($names[$badge]) && $names[$badge] !== $name) {
                    $twice[$badge] = true;
                }
                $names[$badge] = $name;
            }
        } catch (\Throwable) {
            // The number is still shown; a page never fails over a missing name.
            logger()->warning('Employee names unavailable from the original directory');

            return $this->directory = [];
        }

        return $this->directory = array_filter(array_diff_key($names, $twice), fn ($name) => $name !== '');
    }
}
