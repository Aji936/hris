<?php

declare(strict_types=1);

namespace App\Modules\CoreHR\Services;

use App\Models\User;
use App\Modules\Attendance\Models\LeaveBalance;
use App\Modules\Attendance\Models\LeaveRequest;
use App\Modules\Attendance\Models\LeaveType;
use App\Modules\CoreHR\Contracts\EmployeeRepositoryInterface;
use App\Modules\CoreHR\Contracts\PositionRepositoryInterface;
use App\Modules\CoreHR\Enums\EmploymentStatus;
use App\Modules\CoreHR\Enums\MaritalStatus;
use App\Modules\CoreHR\Events\EmployeeOnboarded;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\RBAC\Enums\RoleName;
use App\Modules\RBAC\Services\AuditLogService;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class EmployeeOnboardingService
{
    private const SENSITIVE_FIELDS = [
        'national_id_number',
        'tax_id_number',
        'bank_account_number',
    ];

    public function __construct(
        private readonly EmployeeRepositoryInterface $employeeRepository,
        private readonly PositionRepositoryInterface $positionRepository,
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Complete transactional employee onboarding:
     * 1. Validates department-position alignment.
     * 2. Creates or links the User account and assigns the Employee role.
     * 3. Persists the Employee record with encrypted PII.
     * 4. Records an immutable audit trail and dispatches EmployeeOnboarded.
     *
     * @param  array<string, mixed>  $payload
     */
    public function onboard(array $payload): Employee
    {
        return DB::transaction(function () use ($payload): Employee {
            $position = $this->positionRepository->findOrFail((int) $payload['position_id']);

            if ((int) $position->department_id !== (int) $payload['department_id']) {
                throw new DomainException('Selected position does not belong to the specified department.');
            }

            $user = $this->resolveOrCreateUser($payload);
            $this->assignDefaultEmployeeRole($user);

            $status = $payload['status'] ?? EmploymentStatus::PROBATION->value;
            if ($status instanceof EmploymentStatus) {
                $status = $status->value;
            }

            $maritalStatus = $payload['marital_status'] ?? MaritalStatus::SINGLE->value;
            if ($maritalStatus instanceof MaritalStatus) {
                $maritalStatus = $maritalStatus->value;
            }

            /** @var Employee $employee */
            $employee = $this->employeeRepository->create([
                'user_id' => $user->id,
                'employee_code' => $payload['employee_code'],
                'fingerprint_pin' => isset($payload['fingerprint_pin']) && trim((string) $payload['fingerprint_pin']) !== ''
                    ? trim((string) $payload['fingerprint_pin'])
                    : null,
                'full_name' => $payload['full_name'] ?? $user->name,
                'date_of_birth' => $payload['date_of_birth'] ?? null,
                'retirement_date' => $payload['retirement_date'] ?? null,
                'phone_number' => $payload['phone_number'] ?? null,
                'address' => $payload['address'] ?? null,
                'marital_status' => $maritalStatus,
                'dependents_count' => isset($payload['dependents_count']) ? (int) $payload['dependents_count'] : 0,
                'department_id' => (int) $payload['department_id'],
                'position_id' => (int) $payload['position_id'],
                'shift_id' => isset($payload['shift_id']) ? (int) $payload['shift_id'] : null,
                'manager_id' => isset($payload['manager_id']) ? (int) $payload['manager_id'] : null,
                'join_date' => $payload['join_date'],
                'status' => $status,
                'salary_grade' => $payload['salary_grade'] ?? null,
                'basic_salary' => $payload['basic_salary'] ?? null,
                'national_id_number' => $payload['national_id_number'] ?? null,
                'tax_id_number' => $payload['tax_id_number'] ?? null,
                'bank_account_number' => $payload['bank_account_number'] ?? null,
                'bank_name' => $payload['bank_name'] ?? null,
            ]);

            $this->auditLogService->record(
                event: 'employee.onboarded',
                auditable: $employee,
                oldValues: null,
                newValues: $this->sanitizeAuditPayload([
                    'user_id' => $user->id,
                    'employee_code' => $employee->employee_code,
                    'date_of_birth' => $employee->date_of_birth?->toDateString(),
                    'retirement_date' => $employee->retirement_date?->toDateString(),
                    'phone_number' => $employee->phone_number,
                    'address' => $employee->address,
                    'marital_status' => $employee->marital_status?->value,
                    'dependents_count' => $employee->dependents_count,
                    'department_id' => $employee->department_id,
                    'position_id' => $employee->position_id,
                    'manager_id' => $employee->manager_id,
                    'join_date' => $employee->join_date?->toDateString(),
                    'status' => $employee->status->value,
                    'salary_grade' => $employee->salary_grade,
                    'national_id_number' => $payload['national_id_number'] ?? null,
                    'tax_id_number' => $payload['tax_id_number'] ?? null,
                    'bank_account_number' => $payload['bank_account_number'] ?? null,
                    'bank_name' => $employee->bank_name,
                ]),
            );

            event(new EmployeeOnboarded($employee));

            $initialLeaveQuota = $payload['initial_leave_balance'] ?? $payload['annual_leave_quota'] ?? null;
            if ($initialLeaveQuota !== null && $initialLeaveQuota !== '') {
                $this->syncAnnualLeaveBalance(
                    employee: $employee,
                    targetQuota: (float) $initialLeaveQuota,
                    adjustmentReason: 'Saldo awal cuti tahunan saat onboarding karyawan baru',
                );
            }

            return $employee->load(['user', 'department', 'position', 'manager', 'leaveBalances.leaveType']);
        });
    }

    /**
     * Update an existing employee record within a transaction and record an audit trail.
     *
     * @param  array<string, mixed>  $payload
     */
    public function update(Employee $employee, array $payload): Employee
    {
        return DB::transaction(function () use ($employee, $payload): Employee {
            $departmentId = isset($payload['department_id'])
                ? (int) $payload['department_id']
                : (int) $employee->department_id;

            $positionId = isset($payload['position_id'])
                ? (int) $payload['position_id']
                : (int) $employee->position_id;

            $position = $this->positionRepository->findOrFail($positionId);

            if ((int) $position->department_id !== $departmentId) {
                throw new DomainException('Selected position does not belong to the specified department.');
            }

            if (array_key_exists('manager_id', $payload) && $payload['manager_id'] !== null && (int) $payload['manager_id'] === (int) $employee->id) {
                throw new DomainException('An employee cannot be assigned as their own manager.');
            }

            $oldSnapshot = $this->sanitizeAuditPayload([
                'employee_code' => $employee->employee_code,
                'full_name' => $employee->full_name,
                'email' => $employee->user?->email,
                'date_of_birth' => $employee->date_of_birth?->toDateString(),
                'retirement_date' => $employee->retirement_date?->toDateString(),
                'phone_number' => $employee->phone_number,
                'address' => $employee->address,
                'marital_status' => $employee->marital_status?->value,
                'dependents_count' => $employee->dependents_count,
                'department_id' => $employee->department_id,
                'position_id' => $employee->position_id,
                'shift_id' => $employee->shift_id,
                'manager_id' => $employee->manager_id,
                'status' => $employee->status->value,
                'salary_grade' => $employee->salary_grade,
                'basic_salary' => $employee->basic_salary !== null ? (string) $employee->basic_salary : null,
                'bank_name' => $employee->bank_name,
            ]);

            if (isset($payload['status']) && $payload['status'] instanceof EmploymentStatus) {
                $payload['status'] = $payload['status']->value;
            }

            if (isset($payload['marital_status']) && $payload['marital_status'] instanceof MaritalStatus) {
                $payload['marital_status'] = $payload['marital_status']->value;
            }

            if (isset($payload['name']) && ! isset($payload['full_name'])) {
                $payload['full_name'] = $payload['name'];
            }

            if (array_key_exists('retirement_date', $payload) && ($payload['retirement_date'] === null || trim((string) $payload['retirement_date']) === '')) {
                unset($payload['retirement_date']);
            }

            // Preserve existing encrypted PII & bank fields when inputs are left blank during edit
            foreach (['national_id_number', 'tax_id_number', 'bank_account_number', 'bank_name'] as $optionalSensitiveField) {
                if (array_key_exists($optionalSensitiveField, $payload) && ($payload[$optionalSensitiveField] === null || trim((string) $payload[$optionalSensitiveField]) === '')) {
                    unset($payload[$optionalSensitiveField]);
                }
            }

            $userUpdates = [];
            if (isset($payload['full_name']) && trim((string) $payload['full_name']) !== '') {
                $userUpdates['name'] = trim((string) $payload['full_name']);
            }
            if (isset($payload['email']) && trim((string) $payload['email']) !== '') {
                $userUpdates['email'] = trim((string) $payload['email']);
            }

            $leaveQuotaInput = $payload['initial_leave_balance'] ?? $payload['annual_leave_quota'] ?? null;

            $employeePayload = $payload;
            unset(
                $employeePayload['name'],
                $employeePayload['email'],
                $employeePayload['initial_leave_balance'],
                $employeePayload['annual_leave_quota'],
            );

            /** @var Employee $updated */
            $updated = $this->employeeRepository->update($employee, $employeePayload);

            if ($userUpdates !== [] && $updated->user !== null) {
                $updated->user->update($userUpdates);
            }

            if ($leaveQuotaInput !== null && $leaveQuotaInput !== '') {
                $this->syncAnnualLeaveBalance(
                    employee: $updated,
                    targetQuota: (float) $leaveQuotaInput,
                    adjustmentReason: 'Pembaruan saldo awal cuti tahunan melalui Edit Data Karyawan',
                );
            }

            $auditNewValues = $payload;
            $auditNewValues['date_of_birth'] = $updated->date_of_birth?->toDateString();
            $auditNewValues['retirement_date'] = $updated->retirement_date?->toDateString();

            $this->auditLogService->record(
                event: 'employee.updated',
                auditable: $updated,
                oldValues: $oldSnapshot,
                newValues: $this->sanitizeAuditPayload($auditNewValues),
            );

            return $updated->load(['user', 'department', 'position', 'manager', 'leaveBalances.leaveType']);
        });
    }

    /**
     * Soft-delete an employee record and record an audit log entry.
     */
    public function archive(Employee $employee): bool
    {
        return DB::transaction(function () use ($employee): bool {
            $deleted = $this->employeeRepository->delete($employee);

            $this->auditLogService->record(
                event: 'employee.archived',
                auditable: $employee,
                oldValues: ['status' => $employee->status->value],
                newValues: ['deleted_at' => now()->toIso8601String()],
            );

            return $deleted;
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveOrCreateUser(array $payload): User
    {
        if (! empty($payload['user_id'])) {
            /** @var User $existingUser */
            $existingUser = User::query()->findOrFail((int) $payload['user_id']);

            if ($this->employeeRepository->findByUserId($existingUser->id) !== null) {
                throw new DomainException('The specified user account is already linked to an active employee record.');
            }

            return $existingUser;
        }

        /** @var User $newUser */
        $newUser = User::query()->create([
            'name' => (string) ($payload['full_name'] ?? $payload['name']),
            'email' => (string) $payload['email'],
            'password' => (string) ($payload['password'] ?? Str::password(16)),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        return $newUser;
    }

    private function assignDefaultEmployeeRole(User $user): void
    {
        Role::query()->firstOrCreate([
            'name' => RoleName::EMPLOYEE->value,
            'guard_name' => 'web',
        ]);

        if (! $user->hasRole(RoleName::EMPLOYEE->value)) {
            $user->assignRole(RoleName::EMPLOYEE->value);
        }
    }

    /**
     * Mask sensitive PII before storing in JSON audit_logs.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sanitizeAuditPayload(array $data): array
    {
        unset($data['password']);

        foreach (self::SENSITIVE_FIELDS as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $data[$field] = '[ENCRYPTED]';
            }
        }

        return $data;
    }

    public function syncAnnualLeaveBalance(
        Employee $employee,
        float|int $targetQuota,
        ?string $adjustmentReason = null,
    ): LeaveBalance {
        $year = (int) now()->year;
        $normalizedQuota = LeaveRequest::normalizeDays($targetQuota) ?? 12;

        $annualType = LeaveType::query()
            ->whereIn('code', ['ANNUAL', 'ANNUAL_LEAVE'])
            ->first();

        if ($annualType === null) {
            $annualType = LeaveType::query()->create([
                'code' => 'ANNUAL',
                'name' => 'Annual Leave / Cuti Tahunan',
                'default_quota_days' => 12,
                'is_paid' => true,
                'requires_attachment' => false,
                'is_active' => true,
            ]);
        }

        /** @var LeaveBalance|null $existing */
        $existing = LeaveBalance::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $annualType->id)
            ->where('year', $year)
            ->first();

        $oldValues = $existing !== null ? [
            'year' => $existing->year,
            'total_quota' => $existing->total_quota,
            'used_quota' => $existing->used_quota,
            'pending_quota' => $existing->pending_quota,
            'remaining_quota' => $existing->remainingQuota(),
        ] : null;

        /** @var LeaveBalance $balance */
        $balance = LeaveBalance::query()->updateOrCreate(
            [
                'employee_id' => $employee->id,
                'leave_type_id' => $annualType->id,
                'year' => $year,
            ],
            [
                'total_quota' => $normalizedQuota,
                'used_quota' => $existing !== null ? $existing->used_quota : 0,
                'pending_quota' => $existing !== null ? $existing->pending_quota : 0,
            ],
        );

        $this->auditLogService->record(
            event: $oldValues === null ? 'leave_balance.initialized' : 'leave_balance.adjusted',
            auditable: $balance,
            oldValues: $oldValues,
            newValues: [
                'employee_id' => $employee->id,
                'employee_code' => $employee->employee_code,
                'year' => $year,
                'total_quota' => $balance->total_quota,
                'used_quota' => $balance->used_quota,
                'pending_quota' => $balance->pending_quota,
                'remaining_quota' => $balance->remainingQuota(),
                'adjustment_reason' => $adjustmentReason ?? 'Set via Employee Master Data',
            ],
        );

        return $balance;
    }
}
