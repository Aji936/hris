<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Services;

use App\Models\User;
use App\Modules\Attendance\Contracts\LeaveBalanceRepositoryInterface;
use App\Modules\Attendance\Contracts\LeaveRequestRepositoryInterface;
use App\Modules\Attendance\Contracts\LeaveTypeRepositoryInterface;
use App\Modules\Attendance\Enums\AttendancePunchType;
use App\Modules\Attendance\Enums\LeavePermitType;
use App\Modules\Attendance\Enums\LeaveRequestStatus;
use App\Modules\Attendance\Models\LeaveBalance;
use App\Modules\Attendance\Models\LeaveRequest;
use App\Modules\Attendance\Models\LeaveType;
use App\Modules\CoreHR\Contracts\EmployeeRepositoryInterface;
use App\Modules\CoreHR\Enums\EmploymentStatus;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\RBAC\Enums\PermissionName;
use App\Modules\RBAC\Enums\RoleName;
use App\Modules\RBAC\Services\AuditLogService;
use App\Shared\Exceptions\DomainException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class LeaveService
{
    public function __construct(
        private readonly LeaveRequestRepositoryInterface $leaveRequestRepository,
        private readonly LeaveBalanceRepositoryInterface $leaveBalanceRepository,
        private readonly LeaveTypeRepositoryInterface $leaveTypeRepository,
        private readonly EmployeeRepositoryInterface $employeeRepository,
        private readonly AuditLogService $auditLogService,
        private readonly FingerprintLogImportService $fingerprintLogImportService,
        private readonly ShiftScheduleService $shiftScheduleService,
    ) {}

    /**
     * Submit a Leave & Permit Application inside a transaction, snapshotting applicant identity,
     * locking annual leave quota when applicable, and recording an audit trail.
     *
     * @param  array<string, mixed>  $data
     */
    public function submitRequest(int|string $employeeId, array $data): LeaveRequest
    {
        $startDate = CarbonImmutable::parse((string) $data['start_date'])->startOfDay();
        $endDate = CarbonImmutable::parse((string) $data['end_date'])->startOfDay();

        if ($endDate->lt($startDate)) {
            throw new DomainException('Leave end date must be on or after the start date.');
        }

        if ($startDate->year !== $endDate->year) {
            throw new DomainException('Cross-year leave requests must be submitted separately per calendar year.');
        }

        $calendarSpanDays = (int) ($startDate->diffInDays($endDate) + 1);
        $durationUnit = strtoupper((string) ($data['leave_duration_unit'] ?? 'FULL_DAY'));
        $requestedHours = isset($data['requested_hours']) && $data['requested_hours'] !== ''
            ? round((float) $data['requested_hours'], 2)
            : null;

        if ($durationUnit === 'HOURLY' && $requestedHours !== null && $requestedHours > 0) {
            $totalDays = LeaveRequest::normalizeDays($requestedHours / 8) ?? 0.25;
        } else {
            $totalDays = isset($data['total_days']) && $data['total_days'] !== ''
                ? (LeaveRequest::normalizeDays((float) $data['total_days']) ?? $calendarSpanDays)
                : ($durationUnit === 'HALF_DAY' ? 0.5 : $calendarSpanDays);
        }

        if ($totalDays < 0.1 || $totalDays > $calendarSpanDays) {
            throw new DomainException("Requested leave days ({$totalDays}) must be between 0.1 and {$calendarSpanDays}.");
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            throw new DomainException('A leave reason is required.');
        }

        $status = isset($data['status']) && $data['status'] instanceof LeaveRequestStatus
            ? $data['status']
            : LeaveRequestStatus::from((string) ($data['status'] ?? LeaveRequestStatus::PENDING->value));

        $attachmentPath = isset($data['attachment_path']) && trim((string) $data['attachment_path']) !== ''
            ? trim((string) $data['attachment_path'])
            : null;

        return DB::transaction(function () use (
            $employeeId,
            $data,
            $startDate,
            $endDate,
            $totalDays,
            $durationUnit,
            $requestedHours,
            $reason,
            $status,
            $attachmentPath,
        ): LeaveRequest {
            /** @var Employee $employee */
            $employee = $this->employeeRepository->findOrFail($employeeId);

            [$leaveType, $permitType] = $this->resolveLeaveAndPermitType($data);

            if (! $leaveType->is_active) {
                throw new DomainException("Leave type '{$leaveType->name}' is currently inactive.");
            }

            if ($leaveType->requires_attachment && $attachmentPath === null) {
                throw new DomainException("Leave type '{$leaveType->name}' requires a supporting attachment.");
            }

            $balanceYear = $startDate->year;
            $leaveBalance = $this->leaveBalanceRepository->findForEmployeeYear(
                employeeId: $employee->id,
                leaveTypeId: $leaveType->id,
                year: $balanceYear,
                lockForUpdate: true,
            );

            // Support 0.5-day annual leave deduction for LATE_COMING / EARLY_LEAVING when employee opts for half-day cuti tahunan
            if (
                $leaveBalance === null
                && (float) $totalDays === 0.5
                && in_array($permitType, [LeavePermitType::LATE_COMING, LeavePermitType::EARLY_LEAVING], true)
            ) {
                $annualLeaveType = LeaveType::query()
                    ->whereIn('code', ['ANNUAL', 'ANNUAL_LEAVE'])
                    ->first();

                if ($annualLeaveType !== null) {
                    $leaveType = $annualLeaveType;
                    $leaveBalance = $this->leaveBalanceRepository->findForEmployeeYear(
                        employeeId: $employee->id,
                        leaveTypeId: $annualLeaveType->id,
                        year: $balanceYear,
                        lockForUpdate: true,
                    );
                }
            }

            $requiresBalanceQuota = in_array($permitType, [
                LeavePermitType::ANNUAL_LEAVE,
                LeavePermitType::SICK,
            ], true) || ! empty($data['leave_type_id']);

            if ($leaveBalance === null && $requiresBalanceQuota && empty($data['application_type'])) {
                throw new DomainException("No leave balance allocated for '{$leaveType->name}' in year {$balanceYear}.");
            }

            $consumesQuota = $permitType->deductsAnnualQuota()
                || (empty($data['application_type']) && $leaveBalance !== null)
                || (in_array($permitType, [LeavePermitType::LATE_COMING, LeavePermitType::EARLY_LEAVING], true) && (float) $totalDays < 1 && $leaveBalance !== null)
                || ($permitType === LeavePermitType::SICK && $leaveBalance !== null && ! empty($data['leave_type_id']));

            $previousBalance = null;
            $currentTaken = $consumesQuota ? $totalDays : 0;
            $remainingBalance = null;

            if ($status === LeaveRequestStatus::PENDING) {
                if (! $permitType->usesTimeWindow() && ! in_array($permitType, [LeavePermitType::SHIFT_CHANGE, LeavePermitType::COMPENSATORY_LEAVE], true)) {
                    $hasOverlap = $this->leaveRequestRepository->hasOverlappingActiveRequest(
                        employeeId: $employee->id,
                        startDate: $startDate->toDateString(),
                        endDate: $endDate->toDateString(),
                    );

                    if ($hasOverlap) {
                        throw new DomainException('Employee already has a pending or approved leave request overlapping the selected dates.');
                    }
                }

                if ($leaveBalance !== null) {
                    $available = $leaveBalance->remainingQuota();

                    if ($consumesQuota) {
                        $projectedUsage = $leaveBalance->used_quota + $leaveBalance->pending_quota + $totalDays;
                        if ($projectedUsage > $leaveBalance->total_quota) {
                            throw new DomainException(
                                "Insufficient leave quota. Requested {$totalDays} day(s), but only {$available} day(s) available.",
                            );
                        }

                        $previousBalance = $available;
                        $remainingBalance = LeaveRequest::normalizeDays($available - $totalDays);

                        $this->leaveBalanceRepository->update($leaveBalance, [
                            'pending_quota' => $leaveBalance->pending_quota + $totalDays,
                        ]);
                    } else {
                        $previousBalance = $available;
                        $currentTaken = 0;
                        $remainingBalance = $available;
                    }
                } elseif ($permitType === LeavePermitType::ANNUAL_LEAVE) {
                    throw new DomainException("No leave balance allocated for '{$leaveType->name}' in year {$balanceYear}.");
                }
            }

            // Compute Overtime & Late-Night Overtime minutes if OVERTIME
            $overtimeMinutes = null;
            $lateNightOvertimeMinutes = null;
            $overtimeMode = null;

            if ($permitType === LeavePermitType::OVERTIME) {
                $overtimeMode = strtoupper((string) ($data['overtime_mode'] ?? 'PRE_APPLICATION'));
                if (! in_array($overtimeMode, ['PRE_APPLICATION', 'POST_APPLICATION'], true)) {
                    throw new DomainException('Overtime mode must be PRE_APPLICATION or POST_APPLICATION.');
                }

                [$overtimeMinutes, $lateNightOvertimeMinutes] = $this->calculateOvertimeMinutes(
                    $startDate->toDateString(),
                    $data['start_time'] ?? null,
                    $data['end_time'] ?? null,
                    isset($data['overtime_minutes']) ? (int) $data['overtime_minutes'] : null,
                );
            }

            $now = CarbonImmutable::now();

            /** @var LeaveRequest $leaveRequest */
            $leaveRequest = $this->leaveRequestRepository->create([
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id,
                'application_date' => $now->toDateString(),
                'applicant_employee_code' => $employee->employee_code,
                'applicant_hire_date' => $employee->join_date?->toDateString(),
                'application_type' => $permitType->value,
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'start_time' => $data['start_time'] ?? null,
                'end_time' => $data['end_time'] ?? null,
                'total_days' => $totalDays,
                'leave_duration_unit' => $durationUnit,
                'requested_hours' => $requestedHours,
                'overtime_mode' => $overtimeMode,
                'overtime_minutes' => $overtimeMinutes,
                'late_night_overtime_minutes' => $lateNightOvertimeMinutes,
                'correction_punch_type' => $data['correction_punch_type'] ?? null,
                'original_timestamp' => ! empty($data['original_timestamp']) ? CarbonImmutable::parse((string) $data['original_timestamp']) : null,
                'corrected_timestamp' => ! empty($data['corrected_timestamp']) ? CarbonImmutable::parse((string) $data['corrected_timestamp']) : null,
                'original_work_pattern_id' => $data['original_work_pattern_id'] ?? null,
                'requested_work_pattern_id' => $data['requested_work_pattern_id'] ?? null,
                'target_employee_id' => $data['target_employee_id'] ?? null,
                'is_special_event_day' => (bool) ($data['is_special_event_day'] ?? false),
                'reason' => $reason,
                'attachment_path' => $attachmentPath,
                'previous_leave_balance' => $previousBalance,
                'current_leave_taken' => $currentTaken,
                'remaining_leave_balance' => $remainingBalance,
                'status' => $status->value,
                'is_rejected' => false,
                'applicant_signed_at' => $now,
            ]);

            $this->auditLogService->record(
                event: 'leave_request.submitted',
                auditable: $leaveRequest,
                oldValues: null,
                newValues: [
                    'employee_id' => $employee->id,
                    'applicant_employee_code' => $employee->employee_code,
                    'leave_type_id' => $leaveType->id,
                    'application_type' => $permitType->value,
                    'start_date' => $startDate->toDateString(),
                    'end_date' => $endDate->toDateString(),
                    'start_time' => $leaveRequest->start_time,
                    'end_time' => $leaveRequest->end_time,
                    'total_days' => $totalDays,
                    'status' => $status->value,
                ],
            );

            return $leaveRequest->load(['employee', 'leaveType', 'approver', 'approver1', 'approver2', 'approver3']);
        });
    }

    /**
     * Approve a Leave & Permit Application (supports both single-step approval and 3-level sequential workflow:
     * Level 1 = Assistant Head of Dept, Level 2 = Dept. Manager, Level 3 = HRD with Leave Calculation).
     *
     * @param  array<string, mixed>  $hrdPayload
     */
    public function approveRequest(
        int|string $leaveRequestId,
        int|string $approverId,
        ?int $level = null,
        array $hrdPayload = [],
    ): LeaveRequest {
        if ($level !== null) {
            return $this->approveByLevel($leaveRequestId, $approverId, $level, $hrdPayload);
        }

        return DB::transaction(function () use ($leaveRequestId, $approverId): LeaveRequest {
            $leaveRequest = $this->leaveRequestRepository->findWithRelations($leaveRequestId, lockForUpdate: true);
            if ($leaveRequest === null) {
                throw new DomainException('Leave request not found.');
            }

            if (! $leaveRequest->status->isPendingReview()) {
                throw new DomainException('Only pending leave requests can be approved.');
            }

            /** @var User $approver */
            $approver = User::query()->findOrFail($approverId);
            $this->assertApproverAuthorized($leaveRequest, $approver);

            $balanceYear = CarbonImmutable::instance($leaveRequest->start_date)->year;
            $leaveBalance = $this->leaveBalanceRepository->findForEmployeeYear(
                employeeId: $leaveRequest->employee_id,
                leaveTypeId: $leaveRequest->leave_type_id,
                year: $balanceYear,
                lockForUpdate: true,
            );

            $oldPending = 0;
            $oldUsed = 0;

            if ($leaveBalance !== null) {
                if ($leaveBalance->pending_quota < $leaveRequest->total_days) {
                    throw new DomainException('Inconsistent pending leave quota detected for this request.');
                }

                if (($leaveBalance->used_quota + $leaveRequest->total_days) > $leaveBalance->total_quota) {
                    throw new DomainException('Approving this request would exceed total allocated leave quota.');
                }

                $oldPending = $leaveBalance->pending_quota;
                $oldUsed = $leaveBalance->used_quota;

                $this->leaveBalanceRepository->update($leaveBalance, [
                    'pending_quota' => $oldPending - $leaveRequest->total_days,
                    'used_quota' => $oldUsed + $leaveRequest->total_days,
                ]);
            }

            $approvedAt = CarbonImmutable::now();

            /** @var LeaveRequest $updated */
            $updated = $this->leaveRequestRepository->update($leaveRequest, [
                'status' => LeaveRequestStatus::APPROVED->value,
                'is_rejected' => false,
                'approver_id' => $approver->id,
                'approved_at' => $approvedAt,
                'approved_3_by' => $leaveRequest->approved_3_by ?? $approver->id,
                'approved_3_at' => $leaveRequest->approved_3_at ?? $approvedAt,
                'rejection_reason' => null,
            ]);

            $this->applyAttendanceSideEffectsOnFinalApproval($updated);

            $this->auditLogService->record(
                event: 'leave_request.approved',
                auditable: $updated,
                oldValues: [
                    'status' => $leaveRequest->status->value,
                    'pending_quota' => $oldPending,
                    'used_quota' => $oldUsed,
                ],
                newValues: [
                    'status' => LeaveRequestStatus::APPROVED->value,
                    'approver_id' => $approver->id,
                    'approved_at' => $approvedAt->toIso8601String(),
                    'pending_quota' => max(0, $oldPending - $leaveRequest->total_days),
                    'used_quota' => $oldUsed + $leaveRequest->total_days,
                ],
                actorId: $approver->id,
            );

            return $updated->load(['employee', 'leaveType', 'approver', 'approver1', 'approver2', 'approver3']);
        });
    }

    /**
     * Execute sequential 3-level approval:
     * - Level 1 (Approved I): Assistant Head of Department -> APPROVED_L1
     * - Level 2 (Approved II): Dept. Manager -> APPROVED_L2
     * - Level 3 (Approved III): HRD -> APPROVED_HRD (or REJECTED if is_rejected checkbox is ticked),
     *   finalizing Calculation of Leave and deducting quota.
     *
     * @param  array<string, mixed>  $hrdPayload
     */
    public function approveByLevel(
        int|string $leaveRequestId,
        int|string $approverId,
        int $level,
        array $hrdPayload = [],
    ): LeaveRequest {
        if (! empty($hrdPayload['is_rejected'])) {
            $reason = (string) ($hrdPayload['rejection_reason'] ?? 'Rejected by HRD');

            return $this->rejectRequest(
                leaveRequestId: $leaveRequestId,
                approverId: $approverId,
                rejectionReason: $reason,
                hrdOtherNotes: isset($hrdPayload['hrd_other_notes']) ? (string) $hrdPayload['hrd_other_notes'] : null,
            );
        }

        return DB::transaction(function () use ($leaveRequestId, $approverId, $level, $hrdPayload): LeaveRequest {
            $leaveRequest = $this->leaveRequestRepository->findWithRelations($leaveRequestId, lockForUpdate: true);
            if ($leaveRequest === null) {
                throw new DomainException('Leave request not found.');
            }

            if (! $leaveRequest->status->isPendingReview()) {
                throw new DomainException('This application has already been finalized.');
            }

            /** @var User $approver */
            $approver = User::query()->findOrFail($approverId);
            $this->assertApproverAuthorized($leaveRequest, $approver);

            $now = CarbonImmutable::now();
            $oldStatus = $leaveRequest->status->value;

            if ($level === 1) {
                /** @var LeaveRequest $updated */
                $updated = $this->leaveRequestRepository->update($leaveRequest, [
                    'status' => LeaveRequestStatus::APPROVED_L1->value,
                    'approved_1_by' => $approver->id,
                    'approved_1_at' => $now,
                ]);

                $this->auditLogService->record(
                    event: 'leave_request.approved_l1',
                    auditable: $updated,
                    oldValues: ['status' => $oldStatus],
                    newValues: [
                        'status' => LeaveRequestStatus::APPROVED_L1->value,
                        'approved_1_by' => $approver->id,
                        'approved_1_at' => $now->toIso8601String(),
                    ],
                    actorId: $approver->id,
                );

                return $updated->load(['employee', 'leaveType', 'approver', 'approver1', 'approver2', 'approver3']);
            }

            if ($level === 2) {
                /** @var LeaveRequest $updated */
                $updated = $this->leaveRequestRepository->update($leaveRequest, [
                    'status' => LeaveRequestStatus::APPROVED_L2->value,
                    'approved_2_by' => $approver->id,
                    'approved_2_at' => $now,
                ]);

                $this->auditLogService->record(
                    event: 'leave_request.approved_l2',
                    auditable: $updated,
                    oldValues: ['status' => $oldStatus],
                    newValues: [
                        'status' => LeaveRequestStatus::APPROVED_L2->value,
                        'approved_2_by' => $approver->id,
                        'approved_2_at' => $now->toIso8601String(),
                    ],
                    actorId: $approver->id,
                );

                return $updated->load(['employee', 'leaveType', 'approver', 'approver1', 'approver2', 'approver3']);
            }

            // Level 3: HRD Final Approval & Leave Balance Calculation
            if (! $approver->hasRole([RoleName::HR_ADMIN->value, RoleName::SUPERADMIN->value])) {
                throw new DomainException('Only HRD (HR Admin / Superadmin) can finalize Level 3 approval and leave calculation.');
            }

            $balanceYear = CarbonImmutable::instance($leaveRequest->start_date)->year;
            $leaveBalance = $this->leaveBalanceRepository->findForEmployeeYear(
                employeeId: $leaveRequest->employee_id,
                leaveTypeId: $leaveRequest->leave_type_id,
                year: $balanceYear,
                lockForUpdate: true,
            );

            $previousBalance = isset($hrdPayload['previous_leave_balance'])
                ? LeaveRequest::normalizeDays((float) $hrdPayload['previous_leave_balance'])
                : ($leaveRequest->previous_leave_balance ?? ($leaveBalance !== null ? LeaveRequest::normalizeDays($leaveBalance->total_quota - $leaveBalance->used_quota) : 0));

            $currentTaken = isset($hrdPayload['current_leave_taken'])
                ? (LeaveRequest::normalizeDays((float) $hrdPayload['current_leave_taken']) ?? $leaveRequest->total_days)
                : ($leaveRequest->current_leave_taken ?? $leaveRequest->total_days);

            $remainingBalance = isset($hrdPayload['remaining_leave_balance'])
                ? LeaveRequest::normalizeDays((float) $hrdPayload['remaining_leave_balance'])
                : LeaveRequest::normalizeDays((float) $previousBalance - (float) $currentTaken);

            if ($leaveBalance !== null && $leaveBalance->pending_quota >= $leaveRequest->total_days) {
                $this->leaveBalanceRepository->update($leaveBalance, [
                    'pending_quota' => max(0, $leaveBalance->pending_quota - $leaveRequest->total_days),
                    'used_quota' => $leaveBalance->used_quota + $currentTaken,
                ]);
            }

            /** @var LeaveRequest $updated */
            $updated = $this->leaveRequestRepository->update($leaveRequest, [
                'status' => LeaveRequestStatus::APPROVED_HRD->value,
                'is_rejected' => false,
                'previous_leave_balance' => $previousBalance,
                'current_leave_taken' => $currentTaken,
                'remaining_leave_balance' => $remainingBalance,
                'hrd_other_notes' => $hrdPayload['hrd_other_notes'] ?? $leaveRequest->hrd_other_notes,
                'approver_id' => $approver->id,
                'approved_at' => $now,
                'approved_3_by' => $approver->id,
                'approved_3_at' => $now,
                'rejection_reason' => null,
            ]);

            $this->applyAttendanceSideEffectsOnFinalApproval($updated);

            $this->auditLogService->record(
                event: 'leave_request.approved_hrd',
                auditable: $updated,
                oldValues: ['status' => $oldStatus],
                newValues: [
                    'status' => LeaveRequestStatus::APPROVED_HRD->value,
                    'approved_3_by' => $approver->id,
                    'approved_3_at' => $now->toIso8601String(),
                    'previous_leave_balance' => $previousBalance,
                    'current_leave_taken' => $currentTaken,
                    'remaining_leave_balance' => $remainingBalance,
                    'hrd_other_notes' => $updated->hrd_other_notes,
                ],
                actorId: $approver->id,
            );

            return $updated->load(['employee', 'leaveType', 'approver', 'approver1', 'approver2', 'approver3']);
        });
    }

    /**
     * Reject a pending leave request and release its reserved pending_quota back to available balance.
     */
    public function rejectRequest(
        int|string $leaveRequestId,
        int|string $approverId,
        string $rejectionReason,
        ?string $hrdOtherNotes = null,
    ): LeaveRequest {
        $normalizedReason = trim($rejectionReason);
        if ($normalizedReason === '') {
            throw new DomainException('A rejection reason must be provided when rejecting a leave request.');
        }

        return DB::transaction(function () use ($leaveRequestId, $approverId, $normalizedReason, $hrdOtherNotes): LeaveRequest {
            $leaveRequest = $this->leaveRequestRepository->findWithRelations($leaveRequestId, lockForUpdate: true);
            if ($leaveRequest === null) {
                throw new DomainException('Leave request not found.');
            }

            if (! $leaveRequest->status->isPendingReview()) {
                throw new DomainException('Only pending leave requests can be rejected.');
            }

            /** @var User $approver */
            $approver = User::query()->findOrFail($approverId);
            $this->assertApproverAuthorized($leaveRequest, $approver);

            $balanceYear = CarbonImmutable::instance($leaveRequest->start_date)->year;
            $leaveBalance = $this->leaveBalanceRepository->findForEmployeeYear(
                employeeId: $leaveRequest->employee_id,
                leaveTypeId: $leaveRequest->leave_type_id,
                year: $balanceYear,
                lockForUpdate: true,
            );

            $oldPending = 0;
            $restoredPending = 0;

            if ($leaveBalance !== null) {
                $oldPending = $leaveBalance->pending_quota;
                $restoredPending = max(0, $oldPending - $leaveRequest->total_days);

                $this->leaveBalanceRepository->update($leaveBalance, [
                    'pending_quota' => $restoredPending,
                ]);
            }

            /** @var LeaveRequest $updated */
            $updated = $this->leaveRequestRepository->update($leaveRequest, [
                'status' => LeaveRequestStatus::REJECTED->value,
                'is_rejected' => true,
                'approver_id' => $approver->id,
                'approved_at' => null,
                'rejection_reason' => $normalizedReason,
                'hrd_other_notes' => $hrdOtherNotes ?? $leaveRequest->hrd_other_notes,
            ]);

            $this->auditLogService->record(
                event: 'leave_request.rejected',
                auditable: $updated,
                oldValues: [
                    'status' => $leaveRequest->status->value,
                    'pending_quota' => $oldPending,
                ],
                newValues: [
                    'status' => LeaveRequestStatus::REJECTED->value,
                    'is_rejected' => true,
                    'approver_id' => $approver->id,
                    'rejection_reason' => $normalizedReason,
                    'hrd_other_notes' => $updated->hrd_other_notes,
                    'pending_quota' => $restoredPending,
                ],
                actorId: $approver->id,
            );

            return $updated->load(['employee', 'leaveType', 'approver', 'approver1', 'approver2', 'approver3']);
        });
    }

    /**
     * Return an application to the employee for revision (Send Back) with comments and release pending quota.
     */
    public function returnRequest(
        int|string $leaveRequestId,
        int|string $approverId,
        string $returnReason,
    ): LeaveRequest {
        $normalizedReason = trim($returnReason);
        if ($normalizedReason === '') {
            throw new DomainException('Komentar/alasan pengembalian revisi wajib diisi.');
        }

        return DB::transaction(function () use ($leaveRequestId, $approverId, $normalizedReason): LeaveRequest {
            $leaveRequest = $this->leaveRequestRepository->findWithRelations($leaveRequestId, lockForUpdate: true);
            if ($leaveRequest === null) {
                throw new DomainException('Leave request not found.');
            }

            if (! $leaveRequest->status->isPendingReview()) {
                throw new DomainException('Hanya pengajuan yang sedang menunggu persetujuan yang dapat dikembalikan untuk revisi.');
            }

            /** @var User $approver */
            $approver = User::query()->findOrFail($approverId);
            $this->assertApproverAuthorized($leaveRequest, $approver);

            $this->releasePendingQuotaIfReserved($leaveRequest);

            $now = CarbonImmutable::now();

            /** @var LeaveRequest $updated */
            $updated = $this->leaveRequestRepository->update($leaveRequest, [
                'status' => LeaveRequestStatus::RETURNED->value,
                'return_reason' => $normalizedReason,
                'returned_by' => $approver->id,
                'returned_at' => $now,
            ]);

            $this->auditLogService->record(
                event: 'leave_request.returned',
                auditable: $updated,
                oldValues: ['status' => $leaveRequest->status->value],
                newValues: [
                    'status' => LeaveRequestStatus::RETURNED->value,
                    'returned_by' => $approver->id,
                    'return_reason' => $normalizedReason,
                ],
                actorId: $approver->id,
            );

            return $updated->load(['employee', 'leaveType', 'approver', 'approver1', 'approver2', 'approver3', 'returnedByUser']);
        });
    }

    /**
     * Cancel an application by the applicant or HR Admin, releasing any reserved pending quota.
     */
    public function cancelRequest(
        int|string $leaveRequestId,
        int|string $actorId,
        ?string $reason = null,
    ): LeaveRequest {
        return DB::transaction(function () use ($leaveRequestId, $actorId, $reason): LeaveRequest {
            $leaveRequest = $this->leaveRequestRepository->findWithRelations($leaveRequestId, lockForUpdate: true);
            if ($leaveRequest === null) {
                throw new DomainException('Leave request not found.');
            }

            if (! in_array($leaveRequest->status, [LeaveRequestStatus::PENDING, LeaveRequestStatus::RETURNED, LeaveRequestStatus::APPROVED_L1, LeaveRequestStatus::APPROVED_L2], true)) {
                throw new DomainException('Pengajuan yang sudah final (disetujui penuh/ditolak/dibatalkan) tidak dapat dibatalkan.');
            }

            /** @var User $actor */
            $actor = User::query()->findOrFail($actorId);
            $isOwner = $leaveRequest->employee?->user_id !== null && (int) $leaveRequest->employee->user_id === (int) $actor->id;
            $isHrd = $actor->hasRole([RoleName::HR_ADMIN->value, RoleName::SUPERADMIN->value]);

            if (! $isOwner && ! $isHrd) {
                throw new DomainException('Anda tidak memiliki izin untuk membatalkan pengajuan ini.');
            }

            if ($leaveRequest->status !== LeaveRequestStatus::RETURNED) {
                $this->releasePendingQuotaIfReserved($leaveRequest);
            }

            $now = CarbonImmutable::now();

            /** @var LeaveRequest $updated */
            $updated = $this->leaveRequestRepository->update($leaveRequest, [
                'status' => LeaveRequestStatus::CANCELLED->value,
                'cancelled_by' => $actor->id,
                'cancelled_at' => $now,
                'hrd_other_notes' => $reason !== null && trim($reason) !== '' ? trim($reason) : $leaveRequest->hrd_other_notes,
            ]);

            $this->auditLogService->record(
                event: 'leave_request.cancelled',
                auditable: $updated,
                oldValues: ['status' => $leaveRequest->status->value],
                newValues: [
                    'status' => LeaveRequestStatus::CANCELLED->value,
                    'cancelled_by' => $actor->id,
                    'reason' => $reason,
                ],
                actorId: $actor->id,
            );

            return $updated->load(['employee', 'leaveType', 'approver', 'approver1', 'approver2', 'approver3', 'cancelledByUser']);
        });
    }

    /**
     * Resubmit a RETURNED application after employee revises it.
     *
     * @param  array<string, mixed>  $data
     */
    public function resubmitRequest(int|string $leaveRequestId, int|string $actorId, array $data): LeaveRequest
    {
        return DB::transaction(function () use ($leaveRequestId, $actorId, $data): LeaveRequest {
            $leaveRequest = $this->leaveRequestRepository->findWithRelations($leaveRequestId, lockForUpdate: true);
            if ($leaveRequest === null) {
                throw new DomainException('Leave request not found.');
            }

            if ($leaveRequest->status !== LeaveRequestStatus::RETURNED) {
                throw new DomainException('Hanya pengajuan berstatus RETURNED yang dapat diajukan ulang.');
            }

            /** @var User $actor */
            $actor = User::query()->findOrFail($actorId);
            $isOwner = $leaveRequest->employee?->user_id !== null && (int) $leaveRequest->employee->user_id === (int) $actor->id;
            if (! $isOwner && ! $actor->hasRole([RoleName::HR_ADMIN->value, RoleName::SUPERADMIN->value])) {
                throw new DomainException('Hanya pemohon atau HRD yang dapat mengajukan ulang revisi.');
            }

            $startDate = CarbonImmutable::parse((string) ($data['start_date'] ?? $leaveRequest->start_date?->toDateString()));
            $endDate = CarbonImmutable::parse((string) ($data['end_date'] ?? $leaveRequest->end_date?->toDateString()));
            $totalDays = isset($data['total_days'])
                ? (LeaveRequest::normalizeDays((float) $data['total_days']) ?? $leaveRequest->total_days)
                : $leaveRequest->total_days;

            $leaveBalance = $this->leaveBalanceRepository->findForEmployeeYear(
                employeeId: $leaveRequest->employee_id,
                leaveTypeId: $leaveRequest->leave_type_id,
                year: $startDate->year,
                lockForUpdate: true,
            );

            $permitType = $leaveRequest->application_type ?? LeavePermitType::ANNUAL_LEAVE;
            if ($leaveBalance !== null && ($permitType->deductsAnnualQuota() || (float) $leaveRequest->current_leave_taken > 0)) {
                $available = $leaveBalance->remainingQuota();
                if (($leaveBalance->used_quota + $leaveBalance->pending_quota + $totalDays) > $leaveBalance->total_quota) {
                    throw new DomainException("Saldo cuti tidak mencukupi untuk revisi ({$totalDays} hari).");
                }
                $this->leaveBalanceRepository->update($leaveBalance, [
                    'pending_quota' => $leaveBalance->pending_quota + $totalDays,
                ]);
                $data['previous_leave_balance'] = $available;
                $data['current_leave_taken'] = $totalDays;
                $data['remaining_leave_balance'] = LeaveRequest::normalizeDays($available - $totalDays);
            }

            /** @var LeaveRequest $updated */
            $updated = $this->leaveRequestRepository->update($leaveRequest, [
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'start_time' => $data['start_time'] ?? $leaveRequest->start_time,
                'end_time' => $data['end_time'] ?? $leaveRequest->end_time,
                'total_days' => $totalDays,
                'reason' => trim((string) ($data['reason'] ?? $leaveRequest->reason)),
                'previous_leave_balance' => $data['previous_leave_balance'] ?? $leaveRequest->previous_leave_balance,
                'current_leave_taken' => $data['current_leave_taken'] ?? $leaveRequest->current_leave_taken,
                'remaining_leave_balance' => $data['remaining_leave_balance'] ?? $leaveRequest->remaining_leave_balance,
                'status' => LeaveRequestStatus::PENDING->value,
                'return_reason' => null,
            ]);

            $this->auditLogService->record(
                event: 'leave_request.resubmitted',
                auditable: $updated,
                oldValues: ['status' => LeaveRequestStatus::RETURNED->value],
                newValues: ['status' => LeaveRequestStatus::PENDING->value, 'reason' => $updated->reason],
                actorId: $actor->id,
            );

            return $updated->load(['employee', 'leaveType', 'approver', 'approver1', 'approver2', 'approver3']);
        });
    }

    private function releasePendingQuotaIfReserved(LeaveRequest $leaveRequest): void
    {
        $balanceYear = CarbonImmutable::instance($leaveRequest->start_date)->year;
        $leaveBalance = $this->leaveBalanceRepository->findForEmployeeYear(
            employeeId: $leaveRequest->employee_id,
            leaveTypeId: $leaveRequest->leave_type_id,
            year: $balanceYear,
            lockForUpdate: true,
        );

        $reservedAmount = (float) ($leaveRequest->current_leave_taken ?? $leaveRequest->total_days);
        if ($leaveBalance !== null && $reservedAmount > 0 && $leaveBalance->pending_quota >= $reservedAmount) {
            $this->leaveBalanceRepository->update($leaveBalance, [
                'pending_quota' => max(0, $leaveBalance->pending_quota - $reservedAmount),
            ]);
        }
    }

    /**
     * Calculate overtime minutes and late-night (22:00-05:00) overtime minutes.
     *
     * @return array{0: int, 1: int}
     */
    private function calculateOvertimeMinutes(string $dateStr, ?string $startTime, ?string $endTime, ?int $explicitMinutes = null): array
    {
        if ($startTime === null || $endTime === null || trim($startTime) === '' || trim($endTime) === '') {
            return [$explicitMinutes ?? 60, 0];
        }

        $start = CarbonImmutable::parse($dateStr.' '.$startTime);
        $end = CarbonImmutable::parse($dateStr.' '.$endTime);
        if ($end->lte($start)) {
            $end = $end->addDay();
        }

        $totalMinutes = (int) floor($start->diffInSeconds($end) / 60);
        $lateNightMinutes = 0;

        // Walk minute-by-minute (bounded <= 24h) to accurately compute 22:00 - 05:00 late-night hours
        $cursor = $start;
        $steps = min($totalMinutes, 1440);
        for ($i = 0; $i < $steps; $i++) {
            $hour = $cursor->hour;
            if ($hour >= 22 || $hour < 5) {
                $lateNightMinutes++;
            }
            $cursor = $cursor->addMinute();
        }

        return [$explicitMinutes ?? $totalMinutes, $lateNightMinutes];
    }

    private function applyAttendanceSideEffectsOnFinalApproval(LeaveRequest $leaveRequest): void
    {
        $permitType = $leaveRequest->application_type;
        if ($permitType === null || $leaveRequest->employee === null) {
            return;
        }

        $employee = $leaveRequest->employee;
        $dateStr = $leaveRequest->start_date->toDateString();

        if ($permitType === LeavePermitType::OVERTIME) {
            $otMinutes = (int) ($leaveRequest->overtime_minutes ?? 0);
            $lateNightMinutes = (int) ($leaveRequest->late_night_overtime_minutes ?? 0);

            $attendance = \App\Modules\Attendance\Models\Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('date', $dateStr)
                ->first();

            if ($attendance !== null) {
                $attendance->update([
                    'overtime_minutes' => $attendance->overtime_minutes + $otMinutes,
                    'late_night_overtime_minutes' => $attendance->late_night_overtime_minutes + $lateNightMinutes,
                ]);
            } else {
                $schedule = $this->shiftScheduleService->resolveEffectiveSchedule($employee, CarbonImmutable::parse($dateStr));
                \App\Modules\Attendance\Models\Attendance::query()->create([
                    'employee_id' => $employee->id,
                    'shift_id' => $schedule['shift']?->id ?? \App\Modules\Attendance\Models\Shift::query()->value('id'),
                    'work_pattern_id' => $schedule['work_pattern']?->id,
                    'date' => $dateStr,
                    'overtime_minutes' => $otMinutes,
                    'late_night_overtime_minutes' => $lateNightMinutes,
                    'status' => \App\Modules\Attendance\Enums\AttendanceStatus::PRESENT->value,
                    'source' => 'OVERTIME_REQUEST',
                ]);
            }
        } elseif ($permitType === LeavePermitType::TIMESTAMP_CORRECTION && $leaveRequest->corrected_timestamp !== null) {
            $punchType = AttendancePunchType::tryFrom((string) ($leaveRequest->correction_punch_type ?? 'CLOCK_IN'))
                ?? AttendancePunchType::CLOCK_IN;

            $this->fingerprintLogImportService->recordPunch(
                employee: $employee,
                punchType: $punchType,
                punchedAtStr: $leaveRequest->corrected_timestamp->toIso8601String(),
                source: 'CORRECTION',
            );

            \App\Modules\Attendance\Models\Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('date', $dateStr)
                ->update([
                    'is_abnormal' => false,
                    'abnormal_reason' => null,
                ]);
        } elseif ($permitType === LeavePermitType::SHIFT_CHANGE && $leaveRequest->requested_work_pattern_id !== null) {
            $this->shiftScheduleService->overrideSchedule(
                employeeId: $employee->id,
                date: $dateStr,
                workPatternId: (int) $leaveRequest->requested_work_pattern_id,
                isOffDay: false,
                source: 'SHIFT_SWAP',
                notes: 'Disetujui via Pengajuan Perubahan/Tukar Shift #'.$leaveRequest->id,
                isHolidayOverride: (bool) $leaveRequest->is_special_event_day,
            );
        }
    }

    /**
     * Update a master LeaveType definition inside a transaction and record an audit log entry.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateLeaveType(LeaveType $leaveType, array $data): LeaveType
    {
        return DB::transaction(function () use ($leaveType, $data): LeaveType {
            $oldValues = [
                'code' => $leaveType->code,
                'name' => $leaveType->name,
                'default_quota_days' => $leaveType->default_quota_days,
                'is_paid' => $leaveType->is_paid,
                'requires_attachment' => $leaveType->requires_attachment,
                'is_active' => $leaveType->is_active,
            ];

            if (isset($data['code'])) {
                $data['code'] = strtoupper(trim((string) $data['code']));
            }

            /** @var LeaveType $updated */
            $updated = $this->leaveTypeRepository->update($leaveType, $data);

            $this->auditLogService->record(
                event: 'leave_type.updated',
                auditable: $updated,
                oldValues: $oldValues,
                newValues: [
                    'code' => $updated->code,
                    'name' => $updated->name,
                    'default_quota_days' => $updated->default_quota_days,
                    'is_paid' => $updated->is_paid,
                    'requires_attachment' => $updated->requires_attachment,
                    'is_active' => $updated->is_active,
                ],
            );

            return $updated;
        });
    }

    /**
     * Set or adjust an employee's Annual Leave balance for a given year and record an immutable audit trail.
     *
     * @param  array<string, mixed>  $data
     */
    public function adjustEmployeeLeaveBalance(Employee $employee, array $data): LeaveBalance
    {
        return DB::transaction(function () use ($employee, $data): LeaveBalance {
            $year = isset($data['year']) ? (int) $data['year'] : (int) now()->year;
            $annualType = $this->resolveAnnualLeaveType();

            /** @var LeaveBalance|null $existing */
            $existing = LeaveBalance::query()
                ->where('employee_id', $employee->id)
                ->where('leave_type_id', $annualType->id)
                ->where('year', $year)
                ->lockForUpdate()
                ->first();

            $oldValues = $existing !== null ? [
                'year' => $existing->year,
                'total_quota' => $existing->total_quota,
                'used_quota' => $existing->used_quota,
                'pending_quota' => $existing->pending_quota,
                'remaining_quota' => $existing->remainingQuota(),
            ] : null;

            $totalQuota = isset($data['total_quota'])
                ? (LeaveRequest::normalizeDays((float) $data['total_quota']) ?? 12)
                : ($existing !== null ? $existing->total_quota : 12);

            $usedQuota = isset($data['used_quota']) && $data['used_quota'] !== ''
                ? (LeaveRequest::normalizeDays((float) $data['used_quota']) ?? 0)
                : ($existing !== null ? $existing->used_quota : 0);

            $pendingQuota = isset($data['pending_quota']) && $data['pending_quota'] !== ''
                ? (LeaveRequest::normalizeDays((float) $data['pending_quota']) ?? 0)
                : ($existing !== null ? $existing->pending_quota : 0);

            /** @var LeaveBalance $balance */
            $balance = LeaveBalance::query()->updateOrCreate(
                [
                    'employee_id' => $employee->id,
                    'leave_type_id' => $annualType->id,
                    'year' => $year,
                ],
                [
                    'total_quota' => $totalQuota,
                    'used_quota' => $usedQuota,
                    'pending_quota' => $pendingQuota,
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
                    'adjustment_reason' => (string) ($data['adjustment_reason'] ?? 'Penyesuaian saldo cuti tahunan oleh HRD'),
                ],
            );

            return $balance->load('leaveType');
        });
    }

    /**
     * Bulk-initialize annual leave balances for all active employees who do not have a balance record in the target year.
     */
    public function bulkInitializeAnnualLeaveBalances(
        float|int $defaultQuota = 12,
        ?int $year = null,
        bool $overwriteExisting = false,
        ?string $adjustmentReason = null,
    ): int {
        return DB::transaction(function () use ($defaultQuota, $year, $overwriteExisting, $adjustmentReason): int {
            $targetYear = $year ?? (int) now()->year;
            $normalizedQuota = LeaveRequest::normalizeDays($defaultQuota) ?? 12;
            $annualType = $this->resolveAnnualLeaveType();

            $activeEmployees = Employee::query()
                ->whereIn('status', [
                    EmploymentStatus::PERMANENT->value,
                    EmploymentStatus::PROBATION->value,
                    EmploymentStatus::CONTRACT->value,
                ])
                ->orderBy('id')
                ->get();

            $affectedCount = 0;

            foreach ($activeEmployees as $employee) {
                /** @var LeaveBalance|null $existing */
                $existing = LeaveBalance::query()
                    ->where('employee_id', $employee->id)
                    ->where('leave_type_id', $annualType->id)
                    ->where('year', $targetYear)
                    ->first();

                if ($existing !== null && ! $overwriteExisting) {
                    continue;
                }

                $oldValues = $existing !== null ? [
                    'total_quota' => $existing->total_quota,
                    'used_quota' => $existing->used_quota,
                    'pending_quota' => $existing->pending_quota,
                ] : null;

                /** @var LeaveBalance $balance */
                $balance = LeaveBalance::query()->updateOrCreate(
                    [
                        'employee_id' => $employee->id,
                        'leave_type_id' => $annualType->id,
                        'year' => $targetYear,
                    ],
                    [
                        'total_quota' => $normalizedQuota,
                        'used_quota' => $existing !== null ? $existing->used_quota : 0,
                        'pending_quota' => $existing !== null ? $existing->pending_quota : 0,
                    ],
                );

                $this->auditLogService->record(
                    event: 'leave_balance.bulk_initialized',
                    auditable: $balance,
                    oldValues: $oldValues,
                    newValues: [
                        'employee_id' => $employee->id,
                        'employee_code' => $employee->employee_code,
                        'year' => $targetYear,
                        'total_quota' => $balance->total_quota,
                        'used_quota' => $balance->used_quota,
                        'pending_quota' => $balance->pending_quota,
                        'remaining_quota' => $balance->remainingQuota(),
                        'adjustment_reason' => $adjustmentReason ?? 'Inisialisasi saldo awal cuti tahunan massal oleh HRD',
                    ],
                );

                $affectedCount++;
            }

            return $affectedCount;
        });
    }

    public function resolveAnnualLeaveType(): LeaveType
    {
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

        return $annualType;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: LeaveType, 1: LeavePermitType}
     */
    private function resolveLeaveAndPermitType(array $data): array
    {
        $requestedPermit = null;
        if (! empty($data['application_type'])) {
            $requestedPermit = $data['application_type'] instanceof LeavePermitType
                ? $data['application_type']
                : LeavePermitType::tryFrom((string) $data['application_type']);
        }

        if (! empty($data['leave_type_id'])) {
            /** @var LeaveType $leaveType */
            $leaveType = $this->leaveTypeRepository->findOrFail($data['leave_type_id']);
            $permitType = $requestedPermit ?? match (strtoupper($leaveType->code)) {
                'SICK' => LeavePermitType::SICK,
                'ANNUAL', 'ANNUAL_LEAVE' => LeavePermitType::ANNUAL_LEAVE,
                'LATE_COMING' => LeavePermitType::LATE_COMING,
                'EARLY_LEAVING' => LeavePermitType::EARLY_LEAVING,
                'NO_ABSENT_RECORD' => LeavePermitType::NO_ABSENT_RECORD,
                default => LeavePermitType::SPECIAL_PERMISSION,
            };

            return [$leaveType, $permitType];
        }

        $permitType = $requestedPermit ?? LeavePermitType::ANNUAL_LEAVE;

        $preferredCode = match ($permitType) {
            LeavePermitType::SICK => 'SICK',
            LeavePermitType::ANNUAL_LEAVE => 'ANNUAL',
            default => $permitType->value,
        };

        $existingType = LeaveType::query()
            ->whereIn('code', [$preferredCode, $permitType->value])
            ->first();

        if ($existingType === null) {
            $existingType = LeaveType::query()->create([
                'code' => $permitType->value,
                'name' => $permitType->label(),
                'default_quota_days' => $permitType === LeavePermitType::ANNUAL_LEAVE ? 12 : 14,
                'is_paid' => true,
                'requires_attachment' => false,
                'is_active' => true,
            ]);
        }

        return [$existingType, $permitType];
    }

    private function assertApproverAuthorized(LeaveRequest $leaveRequest, User $approver): void
    {
        $employee = $leaveRequest->employee;
        if ($employee === null) {
            throw new DomainException('Leave request is missing its associated employee profile.');
        }

        if ($employee->user_id !== null && (int) $employee->user_id === (int) $approver->id) {
            throw new DomainException('Employees cannot approve or reject their own leave request.');
        }

        if ($approver->hasRole(RoleName::SUPERADMIN->value)) {
            return;
        }

        if (! $approver->can(PermissionName::LEAVE_APPROVE->value)) {
            throw new DomainException('User does not have permission to approve or reject leave requests.');
        }

        $isHrAdmin = $approver->hasRole(RoleName::HR_ADMIN->value);
        $isDirectManager = $employee->manager !== null
            && $employee->manager->user_id !== null
            && (int) $employee->manager->user_id === (int) $approver->id;

        if (! $isHrAdmin && ! $isDirectManager) {
            throw new DomainException('Only the employee\'s direct manager or HR Admin is authorized to action this leave request.');
        }
    }
}
