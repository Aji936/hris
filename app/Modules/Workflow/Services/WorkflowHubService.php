<?php

declare(strict_types=1);

namespace App\Modules\Workflow\Services;

use App\Models\User;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\LeaveRequestStatus;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\LeaveRequest;
use App\Modules\CoreHR\Models\Announcement;
use App\Modules\CoreHR\Models\Department;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\Expense\Enums\ExpenseClaimStatus;
use App\Modules\Expense\Enums\SettlementStatus;
use App\Modules\Expense\Models\ExpenseClaim;
use App\Modules\Expense\Models\ExpenseReceipt;
use App\Modules\Expense\Models\Settlement;
use App\Modules\Payroll\Models\Payslip;
use App\Modules\RBAC\Enums\PermissionName;
use App\Modules\RBAC\Models\AuditLog;
use App\Modules\RBAC\Services\AuditLogService;
use App\Modules\Workflow\Models\ApprovalRoute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

class WorkflowHubService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function getPendingApprovals(User $actor, array $filters = []): array
    {
        $items = [];
        $moduleFilter = strtoupper(trim((string) ($filters['module'] ?? 'ALL')));
        $departmentId = ! empty($filters['department_id']) ? (int) $filters['department_id'] : null;
        $urgencyFilter = strtoupper(trim((string) ($filters['urgency'] ?? 'ALL')));
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));

        // 1. Attendance / Leave / Shift / Overtime Requests
        if (($moduleFilter === 'ALL' || $moduleFilter === 'ATTENDANCE') && Schema::hasTable('leave_requests')) {
            $leaves = LeaveRequest::query()
                ->with(['employee.department', 'employee.manager.user', 'leaveType', 'approver'])
                ->whereIn('status', [
                    LeaveRequestStatus::PENDING->value,
                    LeaveRequestStatus::APPROVED_L1->value,
                    LeaveRequestStatus::APPROVED_L2->value,
                ])
                ->when($departmentId !== null, static function (Builder $q) use ($departmentId): void {
                    $q->whereHas('employee', static fn (Builder $emp) => $emp->where('department_id', $departmentId));
                })
                ->latest('id')
                ->limit(100)
                ->get();

            foreach ($leaves as $leave) {
                $statusVal = $leave->status instanceof LeaveRequestStatus ? $leave->status->value : (string) $leave->status;
                $level = match ($statusVal) {
                    LeaveRequestStatus::PENDING->value => 1,
                    LeaveRequestStatus::APPROVED_L1->value => 2,
                    default => 3,
                };

                if (! Gate::forUser($actor)->allows('approve', $leave)) {
                    continue;
                }

                $submittedAt = $leave->application_date ?? $leave->start_date ?? $leave->created_at;
                $isUrgent = $submittedAt !== null && Carbon::parse($submittedAt)->diffInHours(now()) >= 48;
                $urgency = $isUrgent ? 'HIGH' : 'NORMAL';

                if ($urgencyFilter !== 'ALL' && $urgency !== $urgencyFilter) {
                    continue;
                }

                $attachments = [];
                if ($leave->attachment_path) {
                    $attachments[] = [
                        'name' => basename($leave->attachment_path),
                        'url' => "/workflow/attachments/leave/{$leave->id}",
                    ];
                }

                $approvalSteps = [
                    [
                        'step' => 'Pengajuan Karyawan',
                        'actor' => $leave->employee?->full_name ?? '-',
                        'at' => $leave->created_at?->format('Y-m-d H:i') ?? '-',
                        'done' => true,
                    ],
                    [
                        'step' => 'Persetujuan Atasan (L1/L2)',
                        'actor' => $leave->approver?->name ?? ($level > 1 ? 'Atasan Langsung' : 'Menunggu'),
                        'at' => $leave->approved_at?->format('Y-m-d H:i') ?? '-',
                        'done' => $level > 1,
                    ],
                    [
                        'step' => 'Verifikasi HR Admin (L3)',
                        'actor' => 'HR Admin',
                        'at' => '-',
                        'done' => false,
                    ],
                ];

                $items[] = [
                    'uid' => "ATTENDANCE-{$leave->id}",
                    'id' => $leave->id,
                    'module' => 'ATTENDANCE',
                    'module_label' => 'Kehadiran / Cuti / Shift',
                    'reference_number' => 'LV-'.str_pad((string) $leave->id, 5, '0', STR_PAD_LEFT),
                    'title' => ($leave->leaveType?->name ?? (string) $leave->application_type).' ('.$leave->total_days.' hari)',
                    'description' => $leave->reason,
                    'requester_name' => $leave->employee?->full_name ?? '-',
                    'requester_code' => $leave->employee?->employee_code ?? '-',
                    'department_id' => $leave->employee?->department_id,
                    'department_name' => $leave->employee?->department?->name ?? '-',
                    'submitted_date' => $leave->application_date?->toDateString() ?? $leave->start_date?->toDateString() ?? '-',
                    'period_label' => ($leave->start_date?->toDateString() ?? '-').' s/d '.($leave->end_date?->toDateString() ?? '-'),
                    'amount' => null,
                    'urgency' => $urgency,
                    'urgency_label' => $urgency === 'HIGH' ? 'Mendesak (>=48j)' : 'Normal',
                    'status' => $statusVal,
                    'status_label' => "Level {$level} ({$statusVal})",
                    'returned_note' => $leave->return_reason,
                    'detail_url' => '/attendance/leave-requests',
                    'approve_endpoint' => "/attendance/leave-requests/{$leave->id}/approve",
                    'approve_payload' => ['level' => $level],
                    'return_endpoint' => "/attendance/leave-requests/{$leave->id}/return",
                    'reject_endpoint' => "/attendance/leave-requests/{$leave->id}/reject",
                    'attachments' => $attachments,
                    'approval_steps' => $approvalSteps,
                    'audit_history' => $this->loadAuditTrail(LeaveRequest::class, $leave->id),
                ];
            }
        }

        // 2. Expense Claims
        if (($moduleFilter === 'ALL' || $moduleFilter === 'EXPENSE') && Schema::hasTable('expense_claims')) {
            $claims = ExpenseClaim::query()
                ->with(['employee.department', 'employee.manager.user', 'receipts', 'managerApprover', 'accountingApprover'])
                ->whereIn('status', [
                    ExpenseClaimStatus::PENDING_MANAGER->value,
                    ExpenseClaimStatus::PENDING_ACCOUNTING->value,
                ])
                ->when($departmentId !== null, static fn (Builder $q) => $q->where('department_id', $departmentId))
                ->latest('id')
                ->limit(100)
                ->get();

            foreach ($claims as $claim) {
                $canAct = ($claim->status === ExpenseClaimStatus::PENDING_MANAGER && Gate::forUser($actor)->allows('approveAsManager', $claim))
                    || ($claim->status === ExpenseClaimStatus::PENDING_ACCOUNTING && Gate::forUser($actor)->allows('verifyAsAccounting', $claim));

                if (! $canAct) {
                    continue;
                }

                $isUrgent = $claim->claim_type->value === 'CASH_ADVANCE'
                    || ($claim->submitted_at !== null && $claim->submitted_at->diffInHours(now()) >= 48);
                $urgency = $isUrgent ? 'HIGH' : 'NORMAL';

                if ($urgencyFilter !== 'ALL' && $urgency !== $urgencyFilter) {
                    continue;
                }

                $attachments = $claim->receipts->map(static fn (ExpenseReceipt $r): array => [
                    'name' => $r->original_name.' ('.$r->verification_status->label().')',
                    'url' => "/expenses/receipts/{$r->id}/download",
                ])->values()->all();

                $approvalSteps = [
                    [
                        'step' => 'Pengajuan Klaim',
                        'actor' => $claim->employee?->full_name ?? '-',
                        'at' => $claim->submitted_at?->format('Y-m-d H:i') ?? '-',
                        'done' => true,
                    ],
                    [
                        'step' => 'Persetujuan Atasan',
                        'actor' => $claim->managerApprover?->name ?? ($claim->manager_approved_at ? 'Atasan' : 'Menunggu'),
                        'at' => $claim->manager_approved_at?->format('Y-m-d H:i') ?? '-',
                        'done' => $claim->manager_approved_at !== null,
                    ],
                    [
                        'step' => 'Verifikasi Accounting',
                        'actor' => $claim->accountingApprover?->name ?? 'Accounting',
                        'at' => $claim->accounting_approved_at?->format('Y-m-d H:i') ?? '-',
                        'done' => $claim->accounting_approved_at !== null,
                    ],
                ];

                $items[] = [
                    'uid' => "EXPENSE-{$claim->id}",
                    'id' => $claim->id,
                    'module' => 'EXPENSE',
                    'module_label' => 'Klaim Pengeluaran',
                    'reference_number' => $claim->claim_number,
                    'title' => $claim->title,
                    'description' => $claim->description,
                    'requester_name' => $claim->employee?->full_name ?? '-',
                    'requester_code' => $claim->employee?->employee_code ?? '-',
                    'department_id' => $claim->department_id,
                    'department_name' => $claim->employee?->department?->name ?? '-',
                    'submitted_date' => $claim->claim_date->toDateString(),
                    'period_label' => $claim->claim_type->label(),
                    'amount' => (string) ($claim->claim_type->value === 'CASH_ADVANCE' ? $claim->cash_advance_amount : $claim->actual_amount),
                    'urgency' => $urgency,
                    'urgency_label' => $urgency === 'HIGH' ? 'Mendesak' : 'Normal',
                    'status' => $claim->status->value,
                    'status_label' => $claim->status->label(),
                    'returned_note' => $claim->returned_reason,
                    'detail_url' => '/expenses',
                    'approve_endpoint' => "/expenses/{$claim->id}/approve",
                    'approve_payload' => [],
                    'return_endpoint' => "/expenses/{$claim->id}/return",
                    'reject_endpoint' => "/expenses/{$claim->id}/reject",
                    'attachments' => $attachments,
                    'approval_steps' => $approvalSteps,
                    'audit_history' => $this->loadAuditTrail(ExpenseClaim::class, $claim->id),
                ];
            }
        }

        // 3. Settlements (Accounting / Finance)
        if (($moduleFilter === 'ALL' || $moduleFilter === 'SETTLEMENT')
            && Schema::hasTable('settlements')
            && Gate::forUser($actor)->allows('manage', Settlement::class)) {
            $settlements = Settlement::query()
                ->with(['employee.department', 'claim.receipts', 'claim.accountingApprover'])
                ->whereIn('status', [
                    SettlementStatus::UNPAID->value,
                    SettlementStatus::PROCESSING->value,
                    SettlementStatus::DIFFERENCE->value,
                ])
                ->when($departmentId !== null, static function (Builder $q) use ($departmentId): void {
                    $q->whereHas('claim', static fn (Builder $c) => $c->where('department_id', $departmentId));
                })
                ->latest('id')
                ->limit(100)
                ->get();

            foreach ($settlements as $settlement) {
                $urgency = $settlement->status === SettlementStatus::DIFFERENCE
                    || ($settlement->created_at !== null && $settlement->created_at->diffInHours(now()) >= 48)
                    ? 'HIGH'
                    : 'NORMAL';

                if ($urgencyFilter !== 'ALL' && $urgency !== $urgencyFilter) {
                    continue;
                }

                $attachments = ($settlement->claim?->receipts ?? collect())->map(static fn (ExpenseReceipt $r): array => [
                    'name' => $r->original_name,
                    'url' => "/expenses/receipts/{$r->id}/download",
                ])->values()->all();

                $items[] = [
                    'uid' => "SETTLEMENT-{$settlement->id}",
                    'id' => $settlement->id,
                    'module' => 'SETTLEMENT',
                    'module_label' => 'Penyelesaian & Pembayaran',
                    'reference_number' => $settlement->settlement_number,
                    'title' => $settlement->claim?->title ?? 'Settlement Pengeluaran',
                    'description' => "Uang Muka: Rp {$settlement->cash_advance_amount} · Aktual: Rp {$settlement->actual_expense_amount}",
                    'requester_name' => $settlement->employee?->full_name ?? '-',
                    'requester_code' => $settlement->employee?->employee_code ?? '-',
                    'department_id' => $settlement->claim?->department_id,
                    'department_name' => $settlement->employee?->department?->name ?? '-',
                    'submitted_date' => $settlement->created_at?->toDateString() ?? '-',
                    'period_label' => $settlement->claim?->expense_account ?? '-',
                    'amount' => (string) ($settlement->payable_amount > 0 ? $settlement->payable_amount : $settlement->difference_amount),
                    'urgency' => $urgency,
                    'urgency_label' => $urgency === 'HIGH' ? 'Mendesak / Selisih' : 'Normal',
                    'status' => $settlement->status->value,
                    'status_label' => $settlement->status->label(),
                    'returned_note' => $settlement->accounting_notes,
                    'detail_url' => '/settlements',
                    'approve_endpoint' => null,
                    'approve_payload' => [],
                    'return_endpoint' => null,
                    'reject_endpoint' => null,
                    'attachments' => $attachments,
                    'approval_steps' => [
                        [
                            'step' => 'Disetujui Accounting',
                            'actor' => $settlement->claim?->accountingApprover?->name ?? 'Accounting',
                            'at' => $settlement->claim?->accounting_approved_at?->format('Y-m-d H:i') ?? '-',
                            'done' => true,
                        ],
                        [
                            'step' => 'Pencairan / Pelunasan',
                            'actor' => 'Accounting',
                            'at' => $settlement->settled_at?->format('Y-m-d H:i') ?? 'Menunggu Pembayaran',
                            'done' => false,
                        ],
                    ],
                    'audit_history' => $this->loadAuditTrail(Settlement::class, $settlement->id),
                ];
            }
        }

        if ($search !== '') {
            $items = array_values(array_filter($items, static function (array $item) use ($search): bool {
                return str_contains(mb_strtolower((string) $item['reference_number']), $search)
                    || str_contains(mb_strtolower((string) $item['title']), $search)
                    || str_contains(mb_strtolower((string) $item['requester_name']), $search)
                    || str_contains(mb_strtolower((string) $item['department_name']), $search);
            }));
        }

        return $items;
    }

    /**
     * Ensure baseline global routing templates exist and return all approval routes.
     *
     * @return list<ApprovalRoute>
     */
    public function getApprovalRoutes(): array
    {
        if (Schema::hasTable('approval_routes') && ApprovalRoute::query()->count() === 0) {
            $defaults = [
                [
                    'module_key' => 'ATTENDANCE_LEAVE',
                    'department_id' => null,
                    'route_name' => 'Rute Persetujuan Kehadiran, Lembur, Shift & Cuti',
                    'tier_1_role' => 'Manager',
                    'tier_2_role' => 'HR Admin',
                    'tier_3_role' => 'Superadmin',
                    'require_direct_manager' => true,
                    'auto_escalate_hours' => 48,
                    'is_active' => true,
                    'notes' => 'Alur standar: Karyawan -> Atasan Langsung -> Verifikasi HR Admin.',
                ],
                [
                    'module_key' => 'EXPENSE_CLAIM',
                    'department_id' => null,
                    'route_name' => 'Rute Persetujuan Klaim Biaya & Cash Advance',
                    'tier_1_role' => 'Manager',
                    'tier_2_role' => 'Accounting',
                    'tier_3_role' => null,
                    'require_direct_manager' => true,
                    'auto_escalate_hours' => 48,
                    'is_active' => true,
                    'notes' => 'Alur standar: Karyawan -> Atasan Langsung -> Verifikasi Kuitansi & Persetujuan Accounting.',
                ],
                [
                    'module_key' => 'SETTLEMENT',
                    'department_id' => null,
                    'route_name' => 'Rute Penyelesaian & Pencairan Dana (Settlement)',
                    'tier_1_role' => 'Accounting',
                    'tier_2_role' => 'Superadmin',
                    'tier_3_role' => null,
                    'require_direct_manager' => false,
                    'auto_escalate_hours' => 72,
                    'is_active' => true,
                    'notes' => 'Alur standar: Pencairan Bank/Tunai atau Refund dikelola langsung oleh tim Accounting.',
                ],
            ];

            foreach ($defaults as $row) {
                ApprovalRoute::query()->create($row);
            }
        }

        return ApprovalRoute::query()
            ->with('department:id,name')
            ->orderBy('module_key')
            ->orderBy('department_id')
            ->get()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function upsertApprovalRoute(User $actor, array $data): ApprovalRoute
    {
        $departmentId = ! empty($data['department_id']) ? (int) $data['department_id'] : null;

        /** @var ApprovalRoute|null $existing */
        $existing = ApprovalRoute::query()
            ->where('module_key', (string) $data['module_key'])
            ->when(
                $departmentId === null,
                static fn (Builder $q) => $q->whereNull('department_id'),
                static fn (Builder $q) => $q->where('department_id', $departmentId),
            )
            ->first();

        $oldValues = $existing?->only(['route_name', 'tier_1_role', 'tier_2_role', 'tier_3_role', 'require_direct_manager', 'auto_escalate_hours', 'is_active']);

        $payload = [
            'module_key' => (string) $data['module_key'],
            'department_id' => $departmentId,
            'route_name' => trim((string) $data['route_name']),
            'tier_1_role' => (string) $data['tier_1_role'],
            'tier_2_role' => (string) $data['tier_2_role'],
            'tier_3_role' => ! empty($data['tier_3_role']) ? (string) $data['tier_3_role'] : null,
            'require_direct_manager' => (bool) ($data['require_direct_manager'] ?? true),
            'auto_escalate_hours' => isset($data['auto_escalate_hours']) ? (int) $data['auto_escalate_hours'] : 48,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
        ];

        if ($existing !== null) {
            $existing->fill($payload)->save();
            $route = $existing->fresh('department');
        } else {
            $route = ApprovalRoute::query()->create($payload)->fresh('department');
        }

        $this->auditLogService->record('approval_route.upserted', $route, $oldValues, $payload, $actor->id);

        return $route;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getNotifications(User $actor): array
    {
        $prefs = $actor->resolvedNotificationPreferences();
        $notifications = [];
        $employee = Employee::query()->where('user_id', $actor->id)->first();
        $today = now()->toDateString();

        if ($employee !== null) {
            if ($prefs['returned_revisions']) {
                LeaveRequest::query()
                    ->where('employee_id', $employee->id)
                    ->where('status', LeaveRequestStatus::RETURNED->value)
                    ->latest('updated_at')
                    ->limit(10)
                    ->get()
                    ->each(function (LeaveRequest $leave) use (&$notifications): void {
                        $notifications[] = [
                            'id' => "ret-leave-{$leave->id}",
                            'category' => 'RETURNED',
                            'category_label' => 'Perlu Revisi',
                            'severity' => 'warning',
                            'title' => "Pengajuan Izin/Cuti #LV-{$leave->id} Dikembalikan",
                            'message' => $leave->return_reason ?: 'Mohon periksa kembali rincian pengajuan Anda.',
                            'url' => '/attendance/leave-requests',
                            'timestamp' => $leave->updated_at?->toDateTimeString() ?? '-',
                        ];
                    });

                ExpenseClaim::query()
                    ->where('employee_id', $employee->id)
                    ->where('status', ExpenseClaimStatus::RETURNED->value)
                    ->latest('updated_at')
                    ->limit(10)
                    ->get()
                    ->each(function (ExpenseClaim $claim) use (&$notifications): void {
                        $notifications[] = [
                            'id' => "ret-exp-{$claim->id}",
                            'category' => 'RETURNED',
                            'category_label' => 'Perlu Revisi',
                            'severity' => 'warning',
                            'title' => "Klaim {$claim->claim_number} Dikembalikan",
                            'message' => $claim->returned_reason ?: 'Silakan lengkapi data atau kuitansi yang diminta.',
                            'url' => '/expenses',
                            'timestamp' => $claim->updated_at?->toDateTimeString() ?? '-',
                        ];
                    });
            }

            if ($prefs['approval_results']) {
                LeaveRequest::query()
                    ->where('employee_id', $employee->id)
                    ->whereIn('status', [LeaveRequestStatus::APPROVED->value, LeaveRequestStatus::APPROVED_HRD->value, LeaveRequestStatus::REJECTED->value])
                    ->where('updated_at', '>=', now()->subDays(30))
                    ->latest('updated_at')
                    ->limit(8)
                    ->get()
                    ->each(function (LeaveRequest $leave) use (&$notifications): void {
                        $statusVal = $leave->status instanceof LeaveRequestStatus ? $leave->status->value : (string) $leave->status;
                        $rejected = $statusVal === LeaveRequestStatus::REJECTED->value;
                        $notifications[] = [
                            'id' => "res-leave-{$leave->id}",
                            'category' => 'APPROVAL_RESULT',
                            'category_label' => $rejected ? 'Ditolak' : 'Disetujui',
                            'severity' => $rejected ? 'danger' : 'success',
                            'title' => "Pengajuan #LV-{$leave->id} ({$leave->start_date?->toDateString()})",
                            'message' => $rejected
                                ? ($leave->rejection_reason ?: 'Pengajuan izin/cuti Anda ditolak.')
                                : 'Pengajuan izin/cuti Anda telah disetujui.',
                            'url' => '/attendance/leave-requests',
                            'timestamp' => $leave->updated_at?->toDateTimeString() ?? '-',
                        ];
                    });

                ExpenseClaim::query()
                    ->where('employee_id', $employee->id)
                    ->whereIn('status', [ExpenseClaimStatus::APPROVED->value, ExpenseClaimStatus::REJECTED->value])
                    ->where('updated_at', '>=', now()->subDays(30))
                    ->latest('updated_at')
                    ->limit(8)
                    ->get()
                    ->each(function (ExpenseClaim $claim) use (&$notifications): void {
                        $approved = $claim->status === ExpenseClaimStatus::APPROVED;
                        $notifications[] = [
                            'id' => "res-exp-{$claim->id}",
                            'category' => 'APPROVAL_RESULT',
                            'category_label' => $approved ? 'Disetujui' : 'Ditolak',
                            'severity' => $approved ? 'success' : 'danger',
                            'title' => "Klaim {$claim->claim_number}: {$claim->title}",
                            'message' => $approved
                                ? 'Klaim Anda telah disetujui Accounting dan masuk ke proses Settlement.'
                                : ($claim->rejection_reason ?: 'Klaim Anda ditolak oleh approver.'),
                            'url' => '/expenses',
                            'timestamp' => $claim->updated_at?->toDateTimeString() ?? '-',
                        ];
                    });
            }

            if ($prefs['settlement_updates']) {
                Settlement::query()
                    ->with('claim:id,claim_number,title')
                    ->where('employee_id', $employee->id)
                    ->where('updated_at', '>=', now()->subDays(30))
                    ->latest('updated_at')
                    ->limit(8)
                    ->get()
                    ->each(function (Settlement $settlement) use (&$notifications): void {
                        $notifications[] = [
                            'id' => "stl-{$settlement->id}",
                            'category' => 'SETTLEMENT_PROGRESS',
                            'category_label' => 'Progres Settlement',
                            'severity' => $settlement->status === SettlementStatus::SETTLED ? 'success' : 'info',
                            'title' => "{$settlement->settlement_number} ({$settlement->claim?->claim_number})",
                            'message' => "Status penyelesaian: {$settlement->status->label()} (Dibayar: Rp {$settlement->paid_amount}).",
                            'url' => '/expenses',
                            'timestamp' => $settlement->updated_at?->toDateTimeString() ?? '-',
                        ];
                    });
            }

            if ($prefs['attendance_anomalies']) {
                Attendance::query()
                    ->where('employee_id', $employee->id)
                    ->whereDate('date', '<', $today)
                    ->where(function (Builder $q): void {
                        $q->where(static fn (Builder $sub) => $sub->whereNotNull('clock_in')->whereNull('clock_out'))
                            ->orWhere('is_abnormal', true)
                            ->orWhere('status', AttendanceStatus::ABSENT->value);
                    })
                    ->orderByDesc('date')
                    ->limit(8)
                    ->get()
                    ->each(function (Attendance $att) use (&$notifications): void {
                        $notifications[] = [
                            'id' => "att-err-{$att->id}",
                            'category' => 'ATTENDANCE_ERROR',
                            'category_label' => 'Error Kehadiran',
                            'severity' => 'danger',
                            'title' => 'Absensi Tidak Lengkap / Anomali ('.$att->date->toDateString().')',
                            'message' => $att->abnormal_reason ?: 'Belum ada clock-out atau tercatat tidak hadir. Ajukan koreksi di menu Cuti/Izin.',
                            'url' => '/attendance',
                            'timestamp' => $att->date->toDateString().' 23:59:00',
                        ];
                    });
            }
        }

        if ($prefs['attendance_anomalies'] && $actor->can(PermissionName::ATTENDANCE_MANAGE->value)) {
            $abnormalCount = Attendance::query()
                ->whereDate('date', '<', $today)
                ->where(function (Builder $q): void {
                    $q->where(static fn (Builder $sub) => $sub->whereNotNull('clock_in')->whereNull('clock_out'))
                        ->orWhere('is_abnormal', true);
                })
                ->count();

            if ($abnormalCount > 0) {
                $notifications[] = [
                    'id' => 'hr-att-anomalies',
                    'category' => 'ATTENDANCE_ERROR',
                    'category_label' => 'Monitoring HR',
                    'severity' => 'warning',
                    'title' => "{$abnormalCount} Log Kehadiran Belum Lengkap / Anomali",
                    'message' => 'Tinjau ketidaksesuaian tap sidik jari atau lupa clock-out karyawan di Konsol Kehadiran.',
                    'url' => '/attendance/admin',
                    'timestamp' => now()->toDateTimeString(),
                ];
            }
        }

        if ($prefs['policy_announcements'] && Schema::hasTable('announcements') && Schema::hasTable('announcement_reads')) {
            Announcement::query()
                ->visible()
                ->where('category', 'POLICY')
                ->whereDoesntHave('reads', static fn (Builder $q) => $q->where('user_id', $actor->id)->whereNotNull('acknowledged_at'))
                ->limit(5)
                ->get()
                ->each(function (Announcement $ann) use (&$notifications): void {
                    $notifications[] = [
                        'id' => "ann-pol-{$ann->id}",
                        'category' => 'ANNOUNCEMENT',
                        'category_label' => 'Kebijakan HR',
                        'severity' => 'info',
                        'title' => "Wajib Konfirmasi: {$ann->title}",
                        'message' => 'Buka detail pengumuman dan tekan "Saya Sudah Membaca & Memahami".',
                        'url' => '/dashboard',
                        'timestamp' => $ann->published_at?->toDateTimeString() ?? $ann->created_at?->toDateTimeString() ?? '-',
                    ];
                });
        }

        usort($notifications, static fn (array $a, array $b): int => strcmp((string) $b['timestamp'], (string) $a['timestamp']));

        return $notifications;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function getAttachments(User $actor, array $filters = []): array
    {
        $items = [];
        $moduleFilter = strtoupper(trim((string) ($filters['module'] ?? 'ALL')));
        $startDate = trim((string) ($filters['start_date'] ?? ''));
        $endDate = trim((string) ($filters['end_date'] ?? ''));
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));

        if ($moduleFilter === 'ALL' || $moduleFilter === 'ANNOUNCEMENT') {
            Announcement::query()
                ->visible()
                ->whereNotNull('attachment_path')
                ->when($startDate !== '', static fn (Builder $q) => $q->whereDate('created_at', '>=', $startDate))
                ->when($endDate !== '', static fn (Builder $q) => $q->whereDate('created_at', '<=', $endDate))
                ->limit(60)
                ->get()
                ->each(function (Announcement $ann) use (&$items): void {
                    $items[] = [
                        'uid' => "ANN-{$ann->id}",
                        'module' => 'ANNOUNCEMENT',
                        'module_label' => 'Pengumuman Perusahaan',
                        'reference_number' => "ANN-{$ann->id}",
                        'title' => $ann->title,
                        'file_name' => basename((string) $ann->attachment_path),
                        'owner_name' => 'HR / Perusahaan',
                        'status_label' => $ann->category?->value ?? 'INFO',
                        'uploaded_at' => $ann->created_at?->toDateString() ?? '-',
                        'download_url' => "/announcements/{$ann->id}/attachment",
                    ];
                });
        }

        if ($moduleFilter === 'ALL' || $moduleFilter === 'EXPENSE') {
            ExpenseReceipt::query()
                ->with(['claim.employee.manager.user'])
                ->when($startDate !== '', static fn (Builder $q) => $q->whereDate('created_at', '>=', $startDate))
                ->when($endDate !== '', static fn (Builder $q) => $q->whereDate('created_at', '<=', $endDate))
                ->latest('id')
                ->limit(100)
                ->get()
                ->each(function (ExpenseReceipt $receipt) use ($actor, &$items): void {
                    if ($receipt->claim === null || ! Gate::forUser($actor)->allows('view', $receipt->claim)) {
                        return;
                    }
                    $items[] = [
                        'uid' => "EXP-RCP-{$receipt->id}",
                        'module' => 'EXPENSE',
                        'module_label' => 'Kuitansi Pengeluaran',
                        'reference_number' => $receipt->claim->claim_number,
                        'title' => $receipt->claim->title,
                        'file_name' => $receipt->original_name,
                        'owner_name' => $receipt->claim->employee?->full_name ?? '-',
                        'status_label' => $receipt->verification_status->label(),
                        'uploaded_at' => $receipt->created_at?->toDateString() ?? '-',
                        'download_url' => "/expenses/receipts/{$receipt->id}/download",
                    ];
                });
        }

        if ($moduleFilter === 'ALL' || $moduleFilter === 'ATTENDANCE') {
            LeaveRequest::query()
                ->with(['employee.manager.user', 'leaveType'])
                ->whereNotNull('attachment_path')
                ->when($startDate !== '', static fn (Builder $q) => $q->whereDate('created_at', '>=', $startDate))
                ->when($endDate !== '', static fn (Builder $q) => $q->whereDate('created_at', '<=', $endDate))
                ->latest('id')
                ->limit(100)
                ->get()
                ->each(function (LeaveRequest $leave) use ($actor, &$items): void {
                    if (! Gate::forUser($actor)->allows('view', $leave)) {
                        return;
                    }
                    $items[] = [
                        'uid' => "LV-ATT-{$leave->id}",
                        'module' => 'ATTENDANCE',
                        'module_label' => 'Surat Sakit / Izin / Koreksi',
                        'reference_number' => 'LV-'.str_pad((string) $leave->id, 5, '0', STR_PAD_LEFT),
                        'title' => $leave->leaveType?->name ?? (string) $leave->application_type,
                        'file_name' => basename((string) $leave->attachment_path),
                        'owner_name' => $leave->employee?->full_name ?? '-',
                        'status_label' => $leave->status instanceof LeaveRequestStatus ? $leave->status->value : (string) $leave->status,
                        'uploaded_at' => $leave->created_at?->toDateString() ?? '-',
                        'download_url' => "/workflow/attachments/leave/{$leave->id}",
                    ];
                });
        }

        if ($search !== '') {
            $items = array_values(array_filter($items, static function (array $item) use ($search): bool {
                return str_contains(mb_strtolower((string) $item['file_name']), $search)
                    || str_contains(mb_strtolower((string) $item['title']), $search)
                    || str_contains(mb_strtolower((string) $item['owner_name']), $search)
                    || str_contains(mb_strtolower((string) $item['reference_number']), $search);
            }));
        }

        return $items;
    }

    /**
     * Monthly & Per-Department Recap for Attendance, Overtime, Paid Leave, and Expense/Settlement.
     *
     * @return array<string, mixed>
     */
    public function getMonthlyDepartmentRecap(string $month, ?int $departmentId = null): array
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $month, $m) !== 1) {
            $year = (int) now()->year;
            $monthNum = (int) now()->month;
            $month = now()->format('Y-m');
        } else {
            $year = (int) $m[1];
            $monthNum = (int) $m[2];
        }

        $departments = Department::query()
            ->when($departmentId !== null, static fn (Builder $q) => $q->where('id', $departmentId))
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        $rows = [];
        $totals = [
            'employees_count' => 0,
            'present_days' => 0,
            'late_days' => 0,
            'absent_days' => 0,
            'overtime_hours' => 0.0,
            'paid_leave_days' => 0.0,
            'expense_claimed' => 0.0,
            'settlement_paid' => 0.0,
        ];

        foreach ($departments as $dept) {
            $empIds = Employee::query()->where('department_id', $dept->id)->pluck('id');

            $attAgg = $empIds->isEmpty()
                ? null
                : Attendance::query()
                    ->whereIn('employee_id', $empIds)
                    ->whereYear('date', $year)
                    ->whereMonth('date', $monthNum)
                    ->selectRaw("
                        SUM(CASE WHEN status IN ('PRESENT', 'LATE') THEN 1 ELSE 0 END) as present_days,
                        SUM(CASE WHEN status = 'LATE' THEN 1 ELSE 0 END) as late_days,
                        SUM(CASE WHEN status = 'ABSENT' THEN 1 ELSE 0 END) as absent_days,
                        COALESCE(SUM(overtime_minutes + late_night_overtime_minutes), 0) as overtime_minutes
                    ")
                    ->first();

            $paidLeaveDays = $empIds->isEmpty()
                ? 0.0
                : (float) LeaveRequest::query()
                    ->whereIn('employee_id', $empIds)
                    ->whereIn('status', [LeaveRequestStatus::APPROVED->value, LeaveRequestStatus::APPROVED_HRD->value])
                    ->whereYear('start_date', $year)
                    ->whereMonth('start_date', $monthNum)
                    ->sum('total_days');

            $expAgg = ExpenseClaim::query()
                ->where('department_id', $dept->id)
                ->whereYear('claim_date', $year)
                ->whereMonth('claim_date', $monthNum)
                ->where('status', ExpenseClaimStatus::APPROVED->value)
                ->selectRaw('COUNT(*) as claim_count, COALESCE(SUM(CASE WHEN claim_type = "CASH_ADVANCE" THEN cash_advance_amount ELSE actual_amount END), 0) as approved_total')
                ->first();

            $settlementPaid = (float) Settlement::query()
                ->whereHas('claim', static function (Builder $q) use ($dept, $year, $monthNum): void {
                    $q->where('department_id', $dept->id)
                        ->whereYear('claim_date', $year)
                        ->whereMonth('claim_date', $monthNum);
                })
                ->sum('paid_amount');

            $present = (int) ($attAgg?->present_days ?? 0);
            $late = (int) ($attAgg?->late_days ?? 0);
            $absent = (int) ($attAgg?->absent_days ?? 0);
            $overtimeHours = round(((float) ($attAgg?->overtime_minutes ?? 0)) / 60, 2);
            $approvedExpense = (float) ($expAgg?->approved_total ?? 0);

            $rows[] = [
                'department_id' => $dept->id,
                'department_code' => $dept->code,
                'department_name' => $dept->name,
                'employees_count' => $empIds->count(),
                'present_days' => $present,
                'late_days' => $late,
                'absent_days' => $absent,
                'overtime_hours' => $overtimeHours,
                'paid_leave_days' => $paidLeaveDays,
                'expense_claims_count' => (int) ($expAgg?->claim_count ?? 0),
                'expense_claimed_total' => $approvedExpense,
                'settlement_paid_total' => $settlementPaid,
            ];

            $totals['employees_count'] += $empIds->count();
            $totals['present_days'] += $present;
            $totals['late_days'] += $late;
            $totals['absent_days'] += $absent;
            $totals['overtime_hours'] = round($totals['overtime_hours'] + $overtimeHours, 2);
            $totals['paid_leave_days'] += $paidLeaveDays;
            $totals['expense_claimed'] += $approvedExpense;
            $totals['settlement_paid'] += $settlementPaid;
        }

        return [
            'month' => $month,
            'department_id' => $departmentId,
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * Build CSV rows for the Unified Export Hub (`attendance`, `payroll`, `expense`, `accounting`).
     *
     * @return array{filename: string, headers: list<string>, rows: list<list<string>>}
     */
    public function buildCsvDataset(string $type, string $month, ?int $departmentId = null): array
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $month, $m) !== 1) {
            $year = (int) now()->year;
            $monthNum = (int) now()->month;
            $month = now()->format('Y-m');
        } else {
            $year = (int) $m[1];
            $monthNum = (int) $m[2];
        }

        if ($type === 'attendance') {
            $employees = Employee::query()
                ->with('department:id,name')
                ->when($departmentId !== null, static fn (Builder $q) => $q->where('department_id', $departmentId))
                ->orderBy('employee_code')
                ->get();

            $rows = [];
            foreach ($employees as $emp) {
                $att = Attendance::query()
                    ->where('employee_id', $emp->id)
                    ->whereYear('date', $year)
                    ->whereMonth('date', $monthNum)
                    ->selectRaw("
                        SUM(CASE WHEN status IN ('PRESENT', 'LATE') THEN 1 ELSE 0 END) as present_days,
                        SUM(CASE WHEN status = 'LATE' THEN 1 ELSE 0 END) as late_days,
                        SUM(CASE WHEN status = 'ABSENT' THEN 1 ELSE 0 END) as absent_days,
                        COALESCE(SUM(work_duration_minutes), 0) as work_minutes,
                        COALESCE(SUM(overtime_minutes + late_night_overtime_minutes), 0) as overtime_minutes
                    ")
                    ->first();

                $leaveDays = (float) LeaveRequest::query()
                    ->where('employee_id', $emp->id)
                    ->whereIn('status', [LeaveRequestStatus::APPROVED->value, LeaveRequestStatus::APPROVED_HRD->value])
                    ->whereYear('start_date', $year)
                    ->whereMonth('start_date', $monthNum)
                    ->sum('total_days');

                $rows[] = [
                    $month,
                    $emp->employee_code,
                    $emp->full_name,
                    $emp->department?->name ?? '-',
                    (string) ((int) ($att?->present_days ?? 0)),
                    (string) ((int) ($att?->late_days ?? 0)),
                    (string) ((int) ($att?->absent_days ?? 0)),
                    (string) round(((float) ($att?->work_minutes ?? 0)) / 60, 2),
                    (string) round(((float) ($att?->overtime_minutes ?? 0)) / 60, 2),
                    (string) $leaveDays,
                ];
            }

            return [
                'filename' => "rekap-kehadiran-{$month}.csv",
                'headers' => ['Periode', 'NIK', 'Nama Karyawan', 'Departemen', 'Hadir', 'Terlambat', 'Mangkir', 'Jam Kerja', 'Jam Lembur', 'Cuti Berbayar (Hari)'],
                'rows' => $rows,
            ];
        }

        if ($type === 'payroll') {
            $payslips = Payslip::query()
                ->with(['employee.department:id,name', 'payroll:id,period_month,period_year,status'])
                ->whereHas('payroll', static fn (Builder $q) => $q->where('period_year', $year)->where('period_month', $monthNum))
                ->when($departmentId !== null, static function (Builder $q) use ($departmentId): void {
                    $q->whereHas('employee', static fn (Builder $e) => $e->where('department_id', $departmentId));
                })
                ->orderBy('id')
                ->get();

            $rows = $payslips->map(static fn (Payslip $slip): array => [
                $month,
                $slip->employee_code_snapshot ?? $slip->employee?->employee_code ?? '-',
                $slip->employee_name_snapshot ?? $slip->employee?->full_name ?? '-',
                $slip->department_name_snapshot ?? $slip->employee?->department?->name ?? '-',
                (string) $slip->basic_salary,
                (string) $slip->total_allowances,
                (string) $slip->total_deductions,
                (string) $slip->net_salary,
                $slip->status->value,
            ])->all();

            return [
                'filename' => "integrasi-payroll-{$month}.csv",
                'headers' => ['Periode', 'NIK', 'Nama Karyawan', 'Departemen', 'Gaji Pokok', 'Total Tunjangan', 'Total Potongan', 'Take Home Pay (Net)', 'Status Slip'],
                'rows' => $rows,
            ];
        }

        if ($type === 'expense') {
            $claims = ExpenseClaim::query()
                ->with(['employee:id,employee_code,full_name', 'department:id,name', 'settlement'])
                ->whereYear('claim_date', $year)
                ->whereMonth('claim_date', $monthNum)
                ->when($departmentId !== null, static fn (Builder $q) => $q->where('department_id', $departmentId))
                ->orderBy('claim_date')
                ->get();

            $rows = $claims->map(static fn (ExpenseClaim $c): array => [
                $c->claim_number,
                $c->claim_date->toDateString(),
                $c->employee?->employee_code ?? '-',
                $c->employee?->full_name ?? '-',
                $c->department?->name ?? '-',
                $c->claim_type->label(),
                $c->expense_account,
                (string) $c->cash_advance_amount,
                (string) $c->actual_amount,
                (string) $c->difference_amount,
                $c->status->label(),
                $c->settlement?->status?->label() ?? 'Belum Masuk Settlement',
                (string) ($c->settlement?->paid_amount ?? '0.00'),
            ])->all();

            return [
                'filename' => "pengeluaran-settlement-{$month}.csv",
                'headers' => ['No. Klaim', 'Tanggal', 'NIK', 'Karyawan', 'Departemen', 'Jenis', 'Akun Biaya', 'Uang Muka', 'Aktual', 'Selisih', 'Status Klaim', 'Status Settlement', 'Dibayar'],
                'rows' => $rows,
            ];
        }

        // 'accounting' Journal-style CSV integration
        $settlements = Settlement::query()
            ->with(['claim.department:id,code,name', 'employee:id,employee_code,full_name'])
            ->whereHas('claim', static function (Builder $q) use ($year, $monthNum, $departmentId): void {
                $q->whereYear('claim_date', $year)->whereMonth('claim_date', $monthNum);
                if ($departmentId !== null) {
                    $q->where('department_id', $departmentId);
                }
            })
            ->orderBy('id')
            ->get();

        $rows = $settlements->map(static fn (Settlement $s): array => [
            $s->settlement_number,
            $s->claim?->claim_number ?? '-',
            $s->claim?->claim_date?->toDateString() ?? '-',
            $s->claim?->department?->code ?? '-',
            $s->claim?->department?->name ?? '-',
            $s->claim?->expense_account ?? '6100-OPERASIONAL',
            $s->employee?->full_name ?? '-',
            (string) $s->actual_expense_amount,
            (string) $s->cash_advance_amount,
            (string) $s->payable_amount,
            (string) $s->paid_amount,
            (string) $s->refunded_amount,
            $s->status->value,
            $s->last_payment_method ?? '-',
        ])->all();

        return [
            'filename' => "jurnal-integrasi-akuntansi-{$month}.csv",
            'headers' => ['No. Settlement', 'No. Referensi Klaim', 'Tanggal Transaksi', 'Kode Dept', 'Departemen', 'Akun Biaya (COA)', 'Karyawan', 'Biaya Aktual (Debit)', 'Uang Muka', 'Tagihan Dibayarkan', 'Kas/Bank Keluar', 'Pengembalian Masuk', 'Status', 'Metode Pembayaran'],
            'rows' => $rows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getDashboardSummary(User $actor): array
    {
        $employee = Employee::query()->where('user_id', $actor->id)->first();
        $today = now()->toDateString();

        $todayAttendance = null;
        if ($employee !== null) {
            $att = Attendance::query()
                ->with(['shift:id,name,start_time,end_time', 'workPattern:id,name,start_time,end_time'])
                ->where('employee_id', $employee->id)
                ->whereDate('date', $today)
                ->first();

            if ($att !== null) {
                $todayAttendance = [
                    'date' => $today,
                    'clock_in' => $att->clock_in?->format('H:i'),
                    'clock_out' => $att->clock_out?->format('H:i'),
                    'status' => $att->status->value,
                    'work_pattern_name' => $att->workPattern?->name ?? $att->shift?->name ?? 'Reguler',
                    'is_complete' => $att->clock_in !== null && $att->clock_out !== null,
                    'is_abnormal' => (bool) $att->is_abnormal,
                ];
            } else {
                $empWithShift = $employee->loadMissing('shift:id,name,start_time,end_time');
                $todayAttendance = [
                    'date' => $today,
                    'clock_in' => null,
                    'clock_out' => null,
                    'status' => 'NOT_CLOCKED_IN',
                    'work_pattern_name' => $empWithShift->shift?->name ?? 'Reguler',
                    'is_complete' => false,
                    'is_abnormal' => false,
                ];
            }
        }

        $myLeavePending = $employee !== null
            ? LeaveRequest::query()->where('employee_id', $employee->id)->whereIn('status', [
                LeaveRequestStatus::PENDING->value,
                LeaveRequestStatus::APPROVED_L1->value,
                LeaveRequestStatus::APPROVED_L2->value,
                LeaveRequestStatus::RETURNED->value,
            ])->count()
            : 0;
        $myExpensePending = $employee !== null
            ? ExpenseClaim::query()->where('employee_id', $employee->id)->whereIn('status', [
                ExpenseClaimStatus::PENDING_MANAGER->value,
                ExpenseClaimStatus::PENDING_ACCOUNTING->value,
                ExpenseClaimStatus::RETURNED->value,
            ])->count()
            : 0;

        $pendingApprovals = $this->getPendingApprovals($actor);

        $incompleteAttendanceCount = 0;
        if ($actor->can(PermissionName::ATTENDANCE_VIEW->value)) {
            $incompleteAttendanceCount = Attendance::query()
                ->whereDate('date', '<', $today)
                ->where(function (Builder $q): void {
                    $q->where(static fn (Builder $sub) => $sub->whereNotNull('clock_in')->whereNull('clock_out'))
                        ->orWhere('is_abnormal', true);
                })
                ->count();
        } elseif ($employee !== null) {
            $incompleteAttendanceCount = Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('date', '<', $today)
                ->where(function (Builder $q): void {
                    $q->where(static fn (Builder $sub) => $sub->whereNotNull('clock_in')->whereNull('clock_out'))
                        ->orWhere('is_abnormal', true);
                })
                ->count();
        }

        $pendingSettlementCount = 0;
        $pendingSettlementTotal = '0.00';
        if ($actor->can(PermissionName::SETTLEMENT_MANAGE->value)) {
            $stlAgg = Settlement::query()
                ->whereIn('status', [
                    SettlementStatus::UNPAID->value,
                    SettlementStatus::PROCESSING->value,
                    SettlementStatus::DIFFERENCE->value,
                ])
                ->selectRaw('COUNT(*) as total, COALESCE(SUM(payable_amount - paid_amount), 0) as outstanding')
                ->first();
            $pendingSettlementCount = (int) ($stlAgg?->total ?? 0);
            $pendingSettlementTotal = (string) ($stlAgg?->outstanding ?? '0.00');
        } elseif ($employee !== null) {
            $stlAgg = Settlement::query()
                ->where('employee_id', $employee->id)
                ->whereIn('status', [
                    SettlementStatus::UNPAID->value,
                    SettlementStatus::PROCESSING->value,
                    SettlementStatus::DIFFERENCE->value,
                ])
                ->selectRaw('COUNT(*) as total, COALESCE(SUM(payable_amount - paid_amount), 0) as outstanding')
                ->first();
            $pendingSettlementCount = (int) ($stlAgg?->total ?? 0);
            $pendingSettlementTotal = (string) ($stlAgg?->outstanding ?? '0.00');
        }

        return [
            'todayAttendance' => $todayAttendance,
            'mySubmissions' => [
                'total' => $myLeavePending + $myExpensePending,
                'leave' => $myLeavePending,
                'expense' => $myExpensePending,
            ],
            'pendingApprovalsCount' => count($pendingApprovals),
            'incompleteAttendanceCount' => $incompleteAttendanceCount,
            'pendingSettlements' => [
                'count' => $pendingSettlementCount,
                'outstanding' => $pendingSettlementTotal,
            ],
            'notificationsCount' => count($this->getNotifications($actor)),
        ];
    }

    /**
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $auditableType
     * @return list<array<string, mixed>>
     */
    private function loadAuditTrail(string $auditableType, int $auditableId): array
    {
        return AuditLog::query()
            ->with('actor:id,name')
            ->where('auditable_type', $auditableType)
            ->where('auditable_id', (string) $auditableId)
            ->latest('id')
            ->limit(8)
            ->get()
            ->map(static fn (AuditLog $log): array => [
                'id' => $log->id,
                'event' => $log->event,
                'actor_name' => $log->actor?->name ?? 'System',
                'created_at' => $log->created_at?->format('Y-m-d H:i') ?? '-',
            ])
            ->all();
    }
}
