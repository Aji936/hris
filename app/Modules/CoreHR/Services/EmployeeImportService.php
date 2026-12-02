<?php

declare(strict_types=1);

namespace App\Modules\CoreHR\Services;

use App\Models\User;
use App\Modules\Attendance\Enums\WorkPatternCategory;
use App\Modules\Attendance\Models\WorkPattern;
use App\Modules\Attendance\Services\WorkPatternCalendarService;
use App\Modules\CoreHR\Enums\EmploymentStatus;
use App\Modules\CoreHR\Models\Department;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\CoreHR\Models\Position;
use App\Modules\CoreHR\Support\SpreadsheetHelper;
use App\Modules\RBAC\Enums\RoleName;
use App\Modules\RBAC\Services\AuditLogService;
use App\Shared\Exceptions\DomainException;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Throwable;

class EmployeeImportService
{
    public const DEFAULT_IMPORT_PASSWORD = 'Hris@2026!';

    /**
     * Complete 20-column Master Karyawan template headers.
     *
     * @var list<string>
     */
    public const TEMPLATE_HEADERS = [
        'nik',
        'name',
        'email',
        'phone',
        'gender',
        'birth_date',
        'join_date',
        'department',
        'position',
        'work_category',
        'employment_status',
        'ktp_number',
        'npwp',
        'bpjs_kesehatan',
        'bpjs_ketenagakerjaan',
        'bank_name',
        'bank_account_number',
        'basic_salary',
        'initial_leave_balance',
        'role',
    ];

    public function __construct(
        private readonly EmployeeOnboardingService $employeeOnboardingService,
        private readonly WorkPatternCalendarService $workPatternCalendarService,
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * @return list<list<string>>
     */
    public function sampleRows(): array
    {
        return [
            [
                '20260101',
                'Budi Pratama',
                'budi.pratama@hris.local',
                '081234567890',
                'L',
                '1992-05-15',
                '2026-01-05',
                'Engineering (ENG)',
                'Supervisor',
                'Non Shift',
                'PKWTT',
                '3174011505920001',
                '123456789012345',
                '0001234567891',
                '12000012345',
                'BCA',
                '1234567890',
                '10500000',
                '12',
                'Employee',
            ],
            [
                '20260102',
                'Siti Aisyah',
                'siti.aisyah@hris.local',
                '081298765432',
                'P',
                '1994-08-15',
                '2026-02-10',
                'Injection (INJ)',
                'Operator',
                'Shift',
                'PKWT',
                '3174015508940002',
                '987654321098765',
                '0001234567892',
                '12000012346',
                'Mandiri',
                '9876543210',
                '6500000',
                '12',
                'Employee',
            ],
        ];
    }

    /**
     * @return array{
     *   total_rows: int,
     *   created_count: int,
     *   updated_count: int,
     *   failed_count: int,
     *   default_password: string,
     *   failures: list<array{row: int, nik: string, employee_no: string, name: string, reason: string}>
     * }
     */
    public function import(UploadedFile $file, int $actorId): array
    {
        $extension = $file->getClientOriginalExtension() ?: ($file->guessExtension() ?? 'csv');
        $parsedRows = SpreadsheetHelper::parse($file->getRealPath(), $extension);

        $createdCount = 0;
        $updatedCount = 0;
        $failures = [];

        foreach ($parsedRows as $entry) {
            $rowNumber = $entry['row_number'];
            $raw = $entry['data'];

            [$nikCode, $ktpNumber] = $this->extractNikAndKtp($raw);
            $fullName = trim((string) ($raw['name'] ?? $raw['full_name'] ?? ''));

            try {
                $outcome = DB::transaction(function () use ($raw, $nikCode, $ktpNumber, $fullName, $actorId): string {
                    return $this->processSingleRow($raw, $nikCode, $ktpNumber, $fullName, $actorId);
                });

                if ($outcome === 'created') {
                    $createdCount++;
                } else {
                    $updatedCount++;
                }
            } catch (Throwable $exception) {
                $displayNik = $nikCode !== '' ? $nikCode : '-';
                $failures[] = [
                    'row' => $rowNumber,
                    'nik' => $displayNik,
                    'employee_no' => $displayNik,
                    'name' => $fullName !== '' ? $fullName : '-',
                    'reason' => $exception->getMessage(),
                ];
            }
        }

        return [
            'total_rows' => count($parsedRows),
            'created_count' => $createdCount,
            'updated_count' => $updatedCount,
            'failed_count' => count($failures),
            'default_password' => self::DEFAULT_IMPORT_PASSWORD,
            'failures' => $failures,
        ];
    }

    /**
     * Resolve Nomor Induk Karyawan (`nik`) and No. KTP (`ktp_number`), staying compatible
     * with both the standardized 20-column template and legacy `employee_no` spreadsheets.
     *
     * @param  array<string, string>  $raw
     * @return array{0: string, 1: string}
     */
    private function extractNikAndKtp(array $raw): array
    {
        $legacyCode = trim((string) ($raw['employee_no'] ?? $raw['employee_code'] ?? ''));
        $ktpExplicit = trim((string) ($raw['ktp_number'] ?? $raw['national_id_number'] ?? ''));
        $nikRaw = trim((string) ($raw['nik'] ?? ''));

        if ($legacyCode !== '' && $ktpExplicit === '' && $nikRaw !== '') {
            return [$legacyCode, $nikRaw];
        }

        $nikCode = $nikRaw !== '' ? $nikRaw : $legacyCode;

        return [$nikCode, $ktpExplicit];
    }

    /**
     * @param  array<string, string>  $raw
     */
    private function processSingleRow(
        array $raw,
        string $nikCode,
        string $ktpNumber,
        string $fullName,
        int $actorId,
    ): string {
        if ($nikCode === '') {
            throw new DomainException('Kolom nik (Nomor Induk Karyawan) wajib diisi.');
        }

        if ($fullName === '') {
            throw new DomainException('Kolom name wajib diisi.');
        }

        $emailRaw = strtolower(trim((string) ($raw['email'] ?? '')));
        $email = $emailRaw !== ''
            ? $emailRaw
            : Str::slug($nikCode, '.').'@hris.local';

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException("Format email tidak valid: {$email}.");
        }

        $birthDate = SpreadsheetHelper::normalizeDate($raw['birth_date'] ?? $raw['date_of_birth'] ?? null);
        if (($raw['birth_date'] ?? '') !== '' && $birthDate === null) {
            throw new DomainException("Format birth_date tidak valid: {$raw['birth_date']}. Gunakan YYYY-MM-DD atau DD/MM/YYYY.");
        }

        $joinDate = SpreadsheetHelper::normalizeDate($raw['join_date'] ?? null) ?? now()->toDateString();
        if (($raw['join_date'] ?? '') !== '' && SpreadsheetHelper::normalizeDate($raw['join_date']) === null) {
            throw new DomainException("Format join_date tidak valid: {$raw['join_date']}.");
        }

        $retirementDate = $birthDate !== null
            ? CarbonImmutable::parse($birthDate)->startOfDay()->addYears(Employee::RETIREMENT_AGE_YEARS)->toDateString()
            : null;

        $deptName = trim((string) ($raw['department'] ?? 'GA/IT'));
        $department = $this->resolveOrCreateDepartment($deptName !== '' ? $deptName : 'GA/IT', $actorId);

        $posTitle = trim((string) ($raw['position'] ?? 'Operator'));
        $position = $this->resolveOrCreatePosition($posTitle !== '' ? $posTitle : 'Operator', $actorId);

        $workCategory = $this->normalizeWorkCategory($raw['work_category'] ?? null);
        $patterns = $this->workPatternCalendarService->ensureDefaultPatterns();
        $workPattern = $patterns
            ->where('category', WorkPatternCategory::from($workCategory))
            ->sortBy('rotation_order')
            ->first()
            ?? $patterns->first();

        $employmentStatus = $this->normalizeEmploymentStatus($raw['employment_status'] ?? $raw['status'] ?? null);
        $roleName = $this->resolveAllowedRole($raw['role'] ?? null);
        $gender = $this->normalizeGender($raw['gender'] ?? null);
        $basicSalary = $this->normalizeMoney($raw['basic_salary'] ?? null);

        $leaveRaw = trim((string) ($raw['initial_leave_balance'] ?? ''));
        $initialLeaveQuota = $leaveRaw !== '' ? (float) str_replace(',', '.', $leaveRaw) : 12.0;
        if ($initialLeaveQuota < 0 || $initialLeaveQuota > 60) {
            throw new DomainException("Saldo cuti awal tidak valid: {$leaveRaw}.");
        }

        /** @var Employee|null $existingEmployee */
        $existingEmployee = Employee::withTrashed()
            ->where('employee_code', $nikCode)
            ->first();

        if ($existingEmployee !== null && $existingEmployee->trashed()) {
            $existingEmployee->restore();
        }

        $previousWorkCategory = $existingEmployee?->work_category ?: WorkPatternCategory::NON_SHIFT->value;

        $user = $this->upsertUserAccount($existingEmployee, $email, $fullName, $roleName, $actorId);

        $npwp = trim((string) ($raw['npwp'] ?? $raw['tax_id_number'] ?? ''));
        $bpjsKes = trim((string) ($raw['bpjs_kesehatan'] ?? ''));
        $bpjsTk = trim((string) ($raw['bpjs_ketenagakerjaan'] ?? ''));
        $bankName = trim((string) ($raw['bank_name'] ?? ''));
        $bankAccount = trim((string) ($raw['bank_account_number'] ?? ''));
        $phone = trim((string) ($raw['phone'] ?? $raw['phone_number'] ?? ''));

        $attributes = [
            'user_id' => $user->id,
            'employee_code' => $nikCode,
            'fingerprint_pin' => $nikCode,
            'full_name' => $fullName,
            'gender' => $gender,
            'date_of_birth' => $birthDate,
            'retirement_date' => $retirementDate,
            'phone_number' => $phone !== '' ? $phone : $existingEmployee?->phone_number,
            'department_id' => $department->id,
            'position_id' => $position->id,
            'shift_id' => $workPattern?->shift_id ?? $existingEmployee?->shift_id,
            'work_category' => $workCategory,
            'work_pattern_id' => $workPattern?->id ?? $existingEmployee?->work_pattern_id,
            'manager_id' => null,
            'join_date' => $joinDate,
            'status' => $employmentStatus,
            'salary_grade' => $position->level ?? $existingEmployee?->salary_grade,
            'basic_salary' => $basicSalary ?? $existingEmployee?->basic_salary,
            'bank_name' => $bankName !== '' ? $bankName : $existingEmployee?->bank_name,
        ];

        if ($ktpNumber !== '') {
            $attributes['national_id_number'] = $ktpNumber;
        }
        if ($npwp !== '') {
            $attributes['tax_id_number'] = $npwp;
        }
        if ($bpjsKes !== '') {
            $attributes['bpjs_kesehatan'] = $bpjsKes;
        }
        if ($bpjsTk !== '') {
            $attributes['bpjs_ketenagakerjaan'] = $bpjsTk;
        }
        if ($bankAccount !== '') {
            $attributes['bank_account_number'] = $bankAccount;
        }

        if ($existingEmployee !== null) {
            $existingEmployee->fill($attributes)->save();
            $employee = $existingEmployee->fresh();
            $outcome = 'updated';
        } else {
            $attributes['created_by'] = $actorId;
            $attributes['updated_by'] = $actorId;
            $employee = Employee::query()->create($attributes);
            $outcome = 'created';
        }

        $this->employeeOnboardingService->syncWorkCategorySchedule(
            $employee,
            $workCategory,
            $outcome === 'created' || $previousWorkCategory !== $workCategory,
        );

        $this->employeeOnboardingService->syncAnnualLeaveBalance(
            employee: $employee,
            targetQuota: $initialLeaveQuota,
            adjustmentReason: 'Import Master Karyawan (Excel/CSV)',
        );

        $this->auditLogService->record(
            event: $outcome === 'created' ? 'employee.imported_created' : 'employee.imported_updated',
            auditable: $employee,
            oldValues: null,
            newValues: [
                'nik' => $employee->employee_code,
                'employee_code' => $employee->employee_code,
                'fingerprint_pin' => $employee->fingerprint_pin,
                'full_name' => $employee->full_name,
                'department' => $department->name,
                'position' => $position->title,
                'work_category' => $workCategory,
                'employment_status' => $employmentStatus,
                'role' => $roleName->value,
                'retirement_date' => $employee->retirement_date?->toDateString(),
                'initial_leave_balance' => $initialLeaveQuota,
                'pii_encrypted' => $ktpNumber !== '' || $npwp !== '' || $bankAccount !== '',
            ],
            actorId: $actorId,
        );

        return $outcome;
    }

    private function upsertUserAccount(
        ?Employee $existingEmployee,
        string $email,
        string $fullName,
        RoleName $roleName,
        int $actorId,
    ): User {
        Role::query()->firstOrCreate([
            'name' => $roleName->value,
            'guard_name' => 'web',
        ]);

        /** @var User|null $existingByEmail */
        $existingByEmail = User::query()->where('email', $email)->first();

        if ($existingEmployee !== null && $existingEmployee->user !== null) {
            $user = $existingEmployee->user;
            if ($existingByEmail !== null && (int) $existingByEmail->id !== (int) $user->id) {
                throw new DomainException("Email {$email} sudah dipakai oleh akun karyawan lain.");
            }
            $user->forceFill([
                'name' => $fullName,
                'email' => $email,
                'updated_by' => $actorId,
            ])->save();
        } elseif ($existingByEmail !== null) {
            $linkedEmployee = Employee::query()->where('user_id', $existingByEmail->id)->first();
            if ($linkedEmployee !== null && ($existingEmployee === null || (int) $linkedEmployee->id !== (int) $existingEmployee->id)) {
                throw new DomainException("Email {$email} sudah tertaut ke karyawan {$linkedEmployee->employee_code}.");
            }
            $user = $existingByEmail;
            $user->forceFill(['name' => $fullName, 'updated_by' => $actorId])->save();
        } else {
            $user = User::query()->create([
                'name' => $fullName,
                'email' => $email,
                'password' => self::DEFAULT_IMPORT_PASSWORD,
                'must_change_password' => true,
                'email_verified_at' => now(),
                'is_active' => true,
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ]);
        }

        $user->syncRoles([$roleName->value]);

        return $user;
    }

    private function resolveOrCreateDepartment(string $name, int $actorId): Department
    {
        $needle = mb_strtolower(trim($name));

        $aliases = [
            'eng' => 'Engineering (ENG)',
            'engineering' => 'Engineering (ENG)',
            'acct & fin' => 'ACCT & FIN',
            'acct&fin' => 'ACCT & FIN',
            'finance' => 'ACCT & FIN',
            'accounting' => 'ACCT & FIN',
            'hr' => 'Human Resource (HRD)',
            'hrd' => 'Human Resource (HRD)',
            'human resource' => 'Human Resource (HRD)',
            'ga/it' => 'GA/IT',
            'ga' => 'GA/IT',
            'it' => 'GA/IT',
            'inj' => 'Injection (INJ)',
            'injection' => 'Injection (INJ)',
            'assy' => 'Assembly (ASSY)',
            'assembly' => 'Assembly (ASSY)',
            'tooling' => 'Tooling',
            'qa-qc' => 'QA-QC',
            'qa' => 'QA-QC',
            'qc' => 'QA-QC',
            'iso' => 'ISO',
        ];

        $canonicalName = $aliases[$needle] ?? $name;

        $existing = Department::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($canonicalName)])
            ->orWhereRaw('LOWER(name) = ?', [$needle])
            ->orWhereRaw('LOWER(code) = ?', [$needle])
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $baseCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $canonicalName) ?: 'DEPT');
        $baseCode = substr($baseCode, 0, 12);
        $code = $baseCode;
        $counter = 1;
        while (Department::withTrashed()->where('code', $code)->exists()) {
            $code = substr($baseCode, 0, 9).'-'.$counter++;
        }

        return Department::query()->create([
            'code' => $code,
            'name' => $canonicalName,
            'is_active' => true,
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ]);
    }

    private function resolveOrCreatePosition(string $title, int $actorId): Position
    {
        $needle = mb_strtolower(trim($title));

        $existing = Position::query()
            ->whereRaw('LOWER(title) = ?', [$needle])
            ->orWhereRaw('LOWER(code) = ?', [$needle])
            ->orderByRaw('CASE WHEN department_id IS NULL THEN 0 ELSE 1 END')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $baseCode = 'POS-'.strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $title) ?: 'ROLE');
        $baseCode = substr($baseCode, 0, 16);
        $code = $baseCode;
        $counter = 1;
        while (Position::withTrashed()->where('code', $code)->exists()) {
            $code = substr($baseCode, 0, 13).'-'.$counter++;
        }

        return Position::query()->create([
            'department_id' => null,
            'code' => $code,
            'title' => $title,
            'level' => 'S1',
            'is_active' => true,
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ]);
    }

    private function normalizeWorkCategory(?string $raw): string
    {
        $val = strtoupper(str_replace(['-', ' '], '_', trim((string) $raw)));
        if ($val === '' || $val === 'NON_SHIFT' || $val === 'REGULER') {
            return WorkPatternCategory::NON_SHIFT->value;
        }

        if ($val === 'SHIFT') {
            return WorkPatternCategory::SHIFT->value;
        }

        throw new DomainException("work_category '{$raw}' tidak valid. Gunakan Shift atau Non Shift.");
    }

    private function normalizeEmploymentStatus(?string $raw): string
    {
        $val = strtoupper(trim((string) $raw));
        if ($val === '') {
            return EmploymentStatus::PERMANENT->value;
        }

        return match ($val) {
            'PKWTT', 'PERMANENT', 'TETAP' => EmploymentStatus::PERMANENT->value,
            'PKWT', 'CONTRACT', 'KONTRAK' => EmploymentStatus::CONTRACT->value,
            'PROBATION', 'PERCOBAAN' => EmploymentStatus::PROBATION->value,
            'RETIRED', 'PENSIUN' => EmploymentStatus::RETIRED->value,
            'TERMINATED', 'RESIGN', 'NONAKTIF' => EmploymentStatus::TERMINATED->value,
            default => throw new DomainException("employment_status '{$raw}' tidak valid (gunakan PKWTT, PKWT, atau Probation)."),
        };
    }

    private function resolveAllowedRole(?string $raw): RoleName
    {
        $val = mb_strtolower(trim((string) $raw));
        if ($val === '' || $val === 'employee' || $val === 'karyawan' || $val === 'staff') {
            return RoleName::EMPLOYEE;
        }

        return match ($val) {
            'manager', 'atasan' => RoleName::MANAGER,
            'hr admin', 'hr_admin', 'hr', 'hrd' => RoleName::HR_ADMIN,
            'accounting', 'finance', 'keuangan' => RoleName::ACCOUNTING,
            default => throw new DomainException("Role '{$raw}' tidak diizinkan/tidak dikenali pada import (gunakan Employee, Manager, HR Admin, atau Accounting)."),
        };
    }

    private function normalizeGender(?string $raw): ?string
    {
        $val = strtoupper(trim((string) $raw));
        if ($val === '') {
            return null;
        }

        return match ($val) {
            'L', 'LAKI-LAKI', 'M', 'MALE', 'PRIA' => 'MALE',
            'P', 'PEREMPUAN', 'F', 'FEMALE', 'WANITA' => 'FEMALE',
            default => $val,
        };
    }

    private function normalizeMoney(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $clean = trim(str_ireplace(['Rp', 'IDR', ' '], '', $raw));
        if ($clean === '') {
            return null;
        }

        // Convert Indonesian thousands format like 8.500.000 to 8500000
        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $clean) === 1) {
            $clean = str_replace('.', '', $clean);
        } elseif (preg_match('/^\d{1,3}(,\d{3})+(\.\d{1,2})?$/', $clean) === 1) {
            $clean = str_replace(',', '', $clean);
        } else {
            $clean = str_replace(',', '.', $clean);
        }

        if (! is_numeric($clean)) {
            throw new DomainException("Format basic_salary tidak valid: {$raw}.");
        }

        return number_format((float) $clean, 2, '.', '');
    }
}
