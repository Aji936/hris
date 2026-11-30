<?php

declare(strict_types=1);

namespace App\Modules\CoreHR\Services;

use App\Models\User;
use App\Modules\Attendance\Enums\WorkPatternCategory;
use App\Modules\Attendance\Models\WorkPattern;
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
     * @var list<string>
     */
    public const TEMPLATE_HEADERS = [
        'employee_no',
        'fingerprint_pin',
        'name',
        'email',
        'phone',
        'gender',
        'birth_date',
        'join_date',
        'nik',
        'npwp',
        'bank_name',
        'bank_account_number',
        'basic_salary',
        'department',
        'position',
        'work_category',
        'role',
        'initial_leave_balance',
    ];

    public function __construct(
        private readonly EmployeeOnboardingService $employeeOnboardingService,
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * @return list<list<string>>
     */
    public function sampleRows(): array
    {
        return [
            [
                'EMP-2026-0101',
                '101',
                'Budi Pratama',
                'budi.pratama@hris.local',
                '081234567890',
                'L',
                '1992-05-15',
                '2026-01-05',
                '3174011505920001',
                '123456789012345',
                'BCA',
                '1234567890',
                '8500000',
                'Engineering',
                'Software Engineer',
                'NON_SHIFT',
                'Employee',
                '12',
            ],
            [
                'EMP-2026-0102',
                '102',
                'Siti Aisyah',
                'siti.aisyah@hris.local',
                '081298765432',
                'P',
                '15/08/1994',
                '10/02/2026',
                '3174015508940002',
                '987654321098765',
                'Mandiri',
                '9876543210',
                '9000000',
                'Finance',
                'Staff Accounting',
                'NON_SHIFT',
                'Accounting',
                '12',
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
     *   failures: list<array{row: int, employee_no: string, name: string, reason: string}>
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

            $employeeNo = trim((string) ($raw['employee_no'] ?? $raw['employee_code'] ?? ''));
            $fullName = trim((string) ($raw['name'] ?? $raw['full_name'] ?? ''));

            try {
                $outcome = DB::transaction(function () use ($raw, $employeeNo, $fullName, $actorId): string {
                    return $this->processSingleRow($raw, $employeeNo, $fullName, $actorId);
                });

                if ($outcome === 'created') {
                    $createdCount++;
                } else {
                    $updatedCount++;
                }
            } catch (Throwable $exception) {
                $failures[] = [
                    'row' => $rowNumber,
                    'employee_no' => $employeeNo !== '' ? $employeeNo : '-',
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
     * @param  array<string, string>  $raw
     */
    private function processSingleRow(array $raw, string $employeeNo, string $fullName, int $actorId): string
    {
        if ($employeeNo === '') {
            throw new DomainException('Kolom employee_no wajib diisi.');
        }

        if ($fullName === '') {
            throw new DomainException('Kolom name wajib diisi.');
        }

        $emailRaw = strtolower(trim((string) ($raw['email'] ?? '')));
        $email = $emailRaw !== ''
            ? $emailRaw
            : Str::slug($employeeNo, '.').'@hris.local';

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

        $deptName = trim((string) ($raw['department'] ?? 'General Operations'));
        $department = $this->firstOrCreateDepartment($deptName !== '' ? $deptName : 'General Operations', $actorId);

        $posTitle = trim((string) ($raw['position'] ?? 'Staff'));
        $position = $this->firstOrCreatePosition($department, $posTitle !== '' ? $posTitle : 'Staff', $actorId);

        $workCategory = $this->normalizeWorkCategory($raw['work_category'] ?? null);
        $workPattern = WorkPattern::query()
            ->where('category', $workCategory)
            ->orderBy('id')
            ->first();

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
            ->where('employee_code', $employeeNo)
            ->first();

        if ($existingEmployee !== null && $existingEmployee->trashed()) {
            $existingEmployee->restore();
        }

        $user = $this->upsertUserAccount($existingEmployee, $email, $fullName, $roleName, $actorId);

        $nik = trim((string) ($raw['nik'] ?? $raw['national_id_number'] ?? ''));
        $npwp = trim((string) ($raw['npwp'] ?? $raw['tax_id_number'] ?? ''));
        $bankName = trim((string) ($raw['bank_name'] ?? ''));
        $bankAccount = trim((string) ($raw['bank_account_number'] ?? ''));
        $phone = trim((string) ($raw['phone'] ?? $raw['phone_number'] ?? ''));
        $fingerprintPin = trim((string) ($raw['fingerprint_pin'] ?? $raw['pin'] ?? ''));

        if ($fingerprintPin !== '') {
            $pinConflict = Employee::withTrashed()
                ->where('fingerprint_pin', $fingerprintPin)
                ->when($existingEmployee !== null, static fn ($q) => $q->where('id', '!=', $existingEmployee->id))
                ->first();
            if ($pinConflict !== null) {
                throw new DomainException("Fingerprint PIN '{$fingerprintPin}' sudah digunakan oleh karyawan {$pinConflict->employee_code}.");
            }
        }

        $attributes = [
            'user_id' => $user->id,
            'employee_code' => $employeeNo,
            'fingerprint_pin' => $fingerprintPin !== '' ? $fingerprintPin : $existingEmployee?->fingerprint_pin,
            'full_name' => $fullName,
            'gender' => $gender,
            'date_of_birth' => $birthDate,
            'retirement_date' => $retirementDate,
            'phone_number' => $phone !== '' ? $phone : $existingEmployee?->phone_number,
            'department_id' => $department->id,
            'position_id' => $position->id,
            'work_category' => $workCategory,
            'work_pattern_id' => $workPattern?->id ?? $existingEmployee?->work_pattern_id,
            'join_date' => $joinDate,
            'status' => $existingEmployee?->status?->value ?? EmploymentStatus::PERMANENT->value,
            'basic_salary' => $basicSalary ?? $existingEmployee?->basic_salary,
            'bank_name' => $bankName !== '' ? $bankName : $existingEmployee?->bank_name,
        ];

        if ($nik !== '') {
            $attributes['national_id_number'] = $nik;
        }
        if ($npwp !== '') {
            $attributes['tax_id_number'] = $npwp;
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
                'employee_code' => $employee->employee_code,
                'full_name' => $employee->full_name,
                'department' => $department->name,
                'position' => $position->title,
                'role' => $roleName->value,
                'retirement_date' => $employee->retirement_date?->toDateString(),
                'initial_leave_balance' => $initialLeaveQuota,
                'pii_encrypted' => $nik !== '' || $npwp !== '' || $bankAccount !== '',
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

    private function firstOrCreateDepartment(string $name, int $actorId): Department
    {
        $existing = Department::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $baseCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $name) ?: 'DEPT');
        $baseCode = substr($baseCode, 0, 12);
        $code = $baseCode;
        $counter = 1;
        while (Department::withTrashed()->where('code', $code)->exists()) {
            $code = substr($baseCode, 0, 9).'-'.$counter++;
        }

        return Department::query()->create([
            'code' => $code,
            'name' => $name,
            'is_active' => true,
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ]);
    }

    private function firstOrCreatePosition(Department $department, string $title, int $actorId): Position
    {
        $existing = Position::query()
            ->where('department_id', $department->id)
            ->whereRaw('LOWER(title) = ?', [mb_strtolower($title)])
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
            'department_id' => $department->id,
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
        $val = strtoupper(trim((string) $raw));
        if ($val === '' || $val === 'NON_SHIFT' || $val === 'NON-SHIFT' || $val === 'REGULER') {
            return WorkPatternCategory::NON_SHIFT->value;
        }

        if ($val === 'SHIFT') {
            return WorkPatternCategory::SHIFT->value;
        }

        throw new DomainException("work_category '{$raw}' tidak valid. Gunakan NON_SHIFT atau SHIFT.");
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
