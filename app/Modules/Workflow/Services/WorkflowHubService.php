<?php

declare(strict_types=1);

namespace App\Modules\Workflow\Services;

use App\Models\User;
use App\Modules\Attendance\Enums\LeaveRequestStatus;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\LeaveRequest;
use App\Modules\CoreHR\Models\Announcement;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\Expense\Enums\ExpenseClaimStatus;
use App\Modules\Expense\Enums\SettlementStatus;
use App\Modules\Expense\Models\ExpenseClaim;
use App\Modules\Expense\Models\ExpenseReceipt;
use App\Modules\Expense\Models\Settlement;
use App\Modules\Procurement\Enums\PurchaseRequestStatus;
use App\Modules\Procurement\Models\PurchaseReceipt;
use App\Modules\Procurement\Models\PurchaseRequest;
use App\Modules\RBAC\Enums\PermissionName;
use App\Modules\RBAC\Models\AuditLog;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

class WorkflowHubService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function getPendingApprovals(User $actor, array $filters = []): array
    {
        $items = [];
        $moduleFilter = strtoupper(trim((string) ($filters['module'] ?? 'ALL')));
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));

        // 1. Attendance / Leave & Permit Approvals
        if (($moduleFilter === 'ALL' || $moduleFilter === 'ATTENDANCE') && Schema::hasTable('leave_requests')) {
            $leaves = LeaveRequest::query()
                ->with(['employee.department', 'employee.manager.user', 'leaveType'])
                ->whereIn('status', [
                    LeaveRequestStatus::PENDING->value,
                    LeaveRequestStatus::APPROVED_L1->value,
                    LeaveRequestStatus::APPROVED_L2->value,
                ])
                ->latest('id')
                ->limit(80)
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

                $attachments = [];
                if ($leave->attachment_path) {
                    $attachments[] = [
                        'name' => basename($leave->attachment_path),
                        'url' => "/workflow/attachments/leave/{$leave->id}",
                    ];
                }

                $items[] = [
                    'uid' => "ATTENDANCE-{$leave->id}",
                    'id' => $leave->id,
                    'module' => 'ATTENDANCE',
                    'module_label' => 'Kehadiran & Cuti',
                    'reference_number' => 'LV-'.str_pad((string) $leave->id, 5, '0', STR_PAD_LEFT),
                    'title' => ($leave->leaveType?->name ?? (string) $leave->application_type).' ('.$leave->total_days.' hari)',
                    'requester_name' => $leave->employee?->full_name ?? '-',
                    'department_name' => $leave->employee?->department?->name ?? '-',
                    'submitted_date' => $leave->application_date?->toDateString() ?? $leave->start_date?->toDateString() ?? '-',
                    'amount' => null,
                    'status' => $statusVal,
                    'status_label' => "Level {$level} ({$statusVal})",
                    'detail_url' => '/attendance/leave-requests',
                    'approve_endpoint' => "/attendance/leave-requests/{$leave->id}/approve",
                    'approve_payload' => ['level' => $level],
                    'return_endpoint' => "/attendance/leave-requests/{$leave->id}/return",
                    'reject_endpoint' => "/attendance/leave-requests/{$leave->id}/reject",
                    'attachments' => $attachments,
                    'audit_history' => $this->loadAuditTrail(LeaveRequest::class, $leave->id),
                ];
            }
        }

        // 2. Expense Claims
        if (($moduleFilter === 'ALL' || $moduleFilter === 'EXPENSE') && Schema::hasTable('expense_claims')) {
            $claims = ExpenseClaim::query()
                ->with(['employee.department', 'employee.manager.user', 'receipts'])
                ->whereIn('status', [
                    ExpenseClaimStatus::PENDING_MANAGER->value,
                    ExpenseClaimStatus::PENDING_ACCOUNTING->value,
                ])
                ->latest('id')
                ->limit(80)
                ->get();

            foreach ($claims as $claim) {
                $canAct = ($claim->status === ExpenseClaimStatus::PENDING_MANAGER && Gate::forUser($actor)->allows('approveAsManager', $claim))
                    || ($claim->status === ExpenseClaimStatus::PENDING_ACCOUNTING && Gate::forUser($actor)->allows('verifyAsAccounting', $claim));

                if (! $canAct) {
                    continue;
                }

                $attachments = $claim->receipts->map(static fn (ExpenseReceipt $r): array => [
                    'name' => $r->original_name,
                    'url' => "/expenses/receipts/{$r->id}/download",
                ])->values()->all();

                $items[] = [
                    'uid' => "EXPENSE-{$claim->id}",
                    'id' => $claim->id,
                    'module' => 'EXPENSE',
                    'module_label' => 'Klaim Pengeluaran',
                    'reference_number' => $claim->claim_number,
                    'title' => $claim->title,
                    'requester_name' => $claim->employee?->full_name ?? '-',
                    'department_name' => $claim->employee?->department?->name ?? '-',
                    'submitted_date' => $claim->claim_date->toDateString(),
                    'amount' => (string) ($claim->claim_type->value === 'CASH_ADVANCE' ? $claim->cash_advance_amount : $claim->actual_amount),
                    'status' => $claim->status->value,
                    'status_label' => $claim->status->label(),
                    'detail_url' => '/expenses',
                    'approve_endpoint' => "/expenses/{$claim->id}/approve",
                    'approve_payload' => [],
                    'return_endpoint' => "/expenses/{$claim->id}/return",
                    'reject_endpoint' => "/expenses/{$claim->id}/reject",
                    'attachments' => $attachments,
                    'audit_history' => $this->loadAuditTrail(ExpenseClaim::class, $claim->id),
                ];
            }
        }

        // 3. Settlements (Accounting)
        if (($moduleFilter === 'ALL' || $moduleFilter === 'SETTLEMENT')
            && Schema::hasTable('settlements')
            && Gate::forUser($actor)->allows('manage', Settlement::class)) {
            $settlements = Settlement::query()
                ->with(['employee.department', 'claim.receipts'])
                ->whereIn('status', [
                    SettlementStatus::UNPAID->value,
                    SettlementStatus::PROCESSING->value,
                    SettlementStatus::DIFFERENCE->value,
                ])
                ->latest('id')
                ->limit(80)
                ->get();

            foreach ($settlements as $settlement) {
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
                    'requester_name' => $settlement->employee?->full_name ?? '-',
                    'department_name' => $settlement->employee?->department?->name ?? '-',
                    'submitted_date' => $settlement->created_at?->toDateString() ?? '-',
                    'amount' => (string) ($settlement->payable_amount > 0 ? $settlement->payable_amount : $settlement->difference_amount),
                    'status' => $settlement->status->value,
                    'status_label' => $settlement->status->label(),
                    'detail_url' => '/settlements',
                    'approve_endpoint' => null,
                    'approve_payload' => [],
                    'return_endpoint' => null,
                    'reject_endpoint' => null,
                    'attachments' => $attachments,
                    'audit_history' => $this->loadAuditTrail(Settlement::class, $settlement->id),
                ];
            }
        }

        // 4. Purchasing / Procurement
        if (($moduleFilter === 'ALL' || $moduleFilter === 'PURCHASING') && Schema::hasTable('purchase_requests')) {
            $prs = PurchaseRequest::query()
                ->with(['employee.department', 'employee.manager.user', 'receipts'])
                ->whereIn('status', [
                    PurchaseRequestStatus::SUBMITTED->value,
                    PurchaseRequestStatus::MANAGER_APPROVED->value,
                ])
                ->latest('id')
                ->limit(80)
                ->get();

            foreach ($prs as $pr) {
                $hasDirectManager = $pr->employee?->manager?->user_id !== null;
                $canManagerAct = $pr->status === PurchaseRequestStatus::SUBMITTED
                    && $hasDirectManager
                    && Gate::forUser($actor)->allows('approveAsManager', $pr);
                $canPurchasingAct = Gate::forUser($actor)->allows('managePurchasing', $pr) && (
                    $pr->status === PurchaseRequestStatus::MANAGER_APPROVED
                    || ($pr->status === PurchaseRequestStatus::SUBMITTED && ! $hasDirectManager)
                );

                if (! $canManagerAct && ! $canPurchasingAct) {
                    continue;
                }

                $attachments = [];
                if ($pr->attachment_path) {
                    $attachments[] = [
                        'name' => $pr->attachment_original_name ?? basename($pr->attachment_path),
                        'url' => "/procurement/{$pr->id}/attachment",
                    ];
                }

                $items[] = [
                    'uid' => "PURCHASING-{$pr->id}",
                    'id' => $pr->id,
                    'module' => 'PURCHASING',
                    'module_label' => 'Pembelian Terpusat',
                    'reference_number' => $pr->request_number,
                    'title' => $pr->title,
                    'requester_name' => $pr->employee?->full_name ?? '-',
                    'department_name' => $pr->department?->name ?? $pr->employee?->department?->name ?? '-',
                    'submitted_date' => $pr->request_date->toDateString(),
                    'amount' => (string) $pr->estimated_total,
                    'status' => $pr->status->value,
                    'status_label' => $pr->status->label(),
                    'detail_url' => '/procurement',
                    'approve_endpoint' => "/procurement/{$pr->id}/approve",
                    'approve_payload' => [],
                    'return_endpoint' => "/procurement/{$pr->id}/return",
                    'reject_endpoint' => "/procurement/{$pr->id}/reject",
                    'attachments' => $attachments,
                    'audit_history' => $this->loadAuditTrail(PurchaseRequest::class, $pr->id),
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
     * @return list<array<string, mixed>>
     */
    public function getNotifications(User $actor): array
    {
        $notifications = [];
        $employee = Employee::query()->where('user_id', $actor->id)->first();
        $today = now()->toDateString();

        if ($employee !== null) {
            // 1. Returned items needing revision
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

            PurchaseRequest::query()
                ->where('employee_id', $employee->id)
                ->where('status', PurchaseRequestStatus::RETURNED->value)
                ->latest('updated_at')
                ->limit(10)
                ->get()
                ->each(function (PurchaseRequest $pr) use (&$notifications): void {
                    $notifications[] = [
                        'id' => "ret-pr-{$pr->id}",
                        'category' => 'RETURNED',
                        'category_label' => 'Perlu Revisi',
                        'severity' => 'warning',
                        'title' => "Permintaan Pembelian {$pr->request_number} Dikembalikan",
                        'message' => $pr->returned_reason ?: 'Mohon revisi item atau justifikasi pembelian.',
                        'url' => '/procurement',
                        'timestamp' => $pr->updated_at?->toDateTimeString() ?? '-',
                    ];
                });

            // 2. Approval outcomes (last 30 days)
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
                            ? 'Klaim Anda telah disetujui Accounting dan masuk ke antrean Settlement.'
                            : ($claim->rejection_reason ?: 'Klaim Anda ditolak oleh approver.'),
                        'url' => '/expenses',
                        'timestamp' => $claim->updated_at?->toDateTimeString() ?? '-',
                    ];
                });

            PurchaseRequest::query()
                ->where('employee_id', $employee->id)
                ->whereIn('status', [
                    PurchaseRequestStatus::PO_ISSUED->value,
                    PurchaseRequestStatus::SHIPPED->value,
                    PurchaseRequestStatus::COMPLETED->value,
                    PurchaseRequestStatus::REJECTED->value,
                ])
                ->where('updated_at', '>=', now()->subDays(30))
                ->latest('updated_at')
                ->limit(8)
                ->get()
                ->each(function (PurchaseRequest $pr) use (&$notifications): void {
                    $isRejected = $pr->status === PurchaseRequestStatus::REJECTED;
                    $notifications[] = [
                        'id' => "res-pr-{$pr->id}",
                        'category' => 'APPROVAL_RESULT',
                        'category_label' => $pr->status->label(),
                        'severity' => $isRejected ? 'danger' : 'info',
                        'title' => "Pembelian {$pr->request_number}: {$pr->title}",
                        'message' => $isRejected
                            ? ($pr->rejection_reason ?: 'Permintaan pembelian ditolak.')
                            : "Status pengadaan diperbarui menjadi: {$pr->status->label()}.",
                        'url' => '/procurement',
                        'timestamp' => $pr->updated_at?->toDateTimeString() ?? '-',
                    ];
                });

            // 3. Employee Attendance errors / missing clock-out
            Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('date', '<', $today)
                ->where(function ($q): void {
                    $q->where(static fn ($sub) => $sub->whereNotNull('clock_in')->whereNull('clock_out'))
                        ->orWhere('is_abnormal', true);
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
                        'message' => $att->abnormal_reason ?: 'Clock-out belum tercatat. Silakan ajukan Koreksi Waktu di menu Kehadiran/Cuti.',
                        'url' => '/attendance',
                        'timestamp' => $att->date->toDateString().' 23:59:00',
                    ];
                });
        }

        // HR / Admin Attendance Errors Overview
        if ($actor->can(PermissionName::ATTENDANCE_MANAGE->value)) {
            $abnormalCount = Attendance::query()
                ->whereDate('date', '<', $today)
                ->where(function ($q): void {
                    $q->where(static fn ($sub) => $sub->whereNotNull('clock_in')->whereNull('clock_out'))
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

        // Unacknowledged policy announcements
        if (Schema::hasTable('announcements') && Schema::hasTable('announcement_reads')) {
            Announcement::query()
                ->visible()
                ->where('category', 'POLICY')
                ->whereDoesntHave('reads', static fn ($q) => $q->where('user_id', $actor->id)->whereNotNull('acknowledged_at'))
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

        if ($moduleFilter === 'ALL' || $moduleFilter === 'ANNOUNCEMENT') {
            Announcement::query()
                ->visible()
                ->whereNotNull('attachment_path')
                ->limit(40)
                ->get()
                ->each(function (Announcement $ann) use (&$items): void {
                    $items[] = [
                        'uid' => "ANN-{$ann->id}",
                        'module' => 'ANNOUNCEMENT',
                        'module_label' => 'Pengumuman',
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
                ->latest('id')
                ->limit(80)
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
                ->latest('id')
                ->limit(80)
                ->get()
                ->each(function (LeaveRequest $leave) use ($actor, &$items): void {
                    if (! Gate::forUser($actor)->allows('view', $leave)) {
                        return;
                    }
                    $items[] = [
                        'uid' => "LV-ATT-{$leave->id}",
                        'module' => 'ATTENDANCE',
                        'module_label' => 'Lampiran Cuti/Izin',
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

        if ($moduleFilter === 'ALL' || $moduleFilter === 'PURCHASING') {
            PurchaseRequest::query()
                ->with(['employee.manager.user'])
                ->whereNotNull('attachment_path')
                ->latest('id')
                ->limit(60)
                ->get()
                ->each(function (PurchaseRequest $pr) use ($actor, &$items): void {
                    if (! Gate::forUser($actor)->allows('view', $pr)) {
                        return;
                    }
                    $items[] = [
                        'uid' => "PR-ATT-{$pr->id}",
                        'module' => 'PURCHASING',
                        'module_label' => 'Lampiran Pembelian',
                        'reference_number' => $pr->request_number,
                        'title' => $pr->title,
                        'file_name' => $pr->attachment_original_name ?? basename((string) $pr->attachment_path),
                        'owner_name' => $pr->employee?->full_name ?? '-',
                        'status_label' => $pr->status->label(),
                        'uploaded_at' => $pr->request_date->toDateString(),
                        'download_url' => "/procurement/{$pr->id}/attachment",
                    ];
                });

            PurchaseReceipt::query()
                ->with(['purchaseRequest.employee.manager.user'])
                ->whereNotNull('attachment_path')
                ->latest('id')
                ->limit(60)
                ->get()
                ->each(function (PurchaseReceipt $grn) use ($actor, &$items): void {
                    if ($grn->purchaseRequest === null || ! Gate::forUser($actor)->allows('view', $grn->purchaseRequest)) {
                        return;
                    }
                    $items[] = [
                        'uid' => "GRN-ATT-{$grn->id}",
                        'module' => 'PURCHASING',
                        'module_label' => 'Bukti Terima Barang',
                        'reference_number' => $grn->receipt_number,
                        'title' => $grn->purchaseRequest->title,
                        'file_name' => $grn->attachment_original_name ?? basename((string) $grn->attachment_path),
                        'owner_name' => $grn->purchaseRequest->employee?->full_name ?? '-',
                        'status_label' => $grn->condition_status->label(),
                        'uploaded_at' => $grn->received_date->toDateString(),
                        'download_url' => "/procurement/receipts/{$grn->id}/attachment",
                    ];
                });
        }

        return $items;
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
                ->with(['shift:id,name', 'workPattern:id,name'])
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
        $myPrPending = $employee !== null
            ? PurchaseRequest::query()->where('employee_id', $employee->id)->whereNotIn('status', [
                PurchaseRequestStatus::COMPLETED->value,
                PurchaseRequestStatus::REJECTED->value,
                PurchaseRequestStatus::CANCELLED->value,
            ])->count()
            : 0;

        $pendingApprovals = $this->getPendingApprovals($actor);

        $incompleteAttendanceCount = 0;
        if ($actor->can(PermissionName::ATTENDANCE_VIEW->value)) {
            $incompleteAttendanceCount = Attendance::query()
                ->whereDate('date', '<', $today)
                ->where(function ($q): void {
                    $q->where(static fn ($sub) => $sub->whereNotNull('clock_in')->whereNull('clock_out'))
                        ->orWhere('is_abnormal', true);
                })
                ->count();
        } elseif ($employee !== null) {
            $incompleteAttendanceCount = Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('date', '<', $today)
                ->where(function ($q): void {
                    $q->where(static fn ($sub) => $sub->whereNotNull('clock_in')->whereNull('clock_out'))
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

        $prQuery = PurchaseRequest::query();
        if (! $actor->can(PermissionName::PROCUREMENT_MANAGE->value) && ! $actor->can(PermissionName::PROCUREMENT_VIEW->value)) {
            if ($employee !== null) {
                $prQuery->where('employee_id', $employee->id);
            } else {
                $prQuery->whereRaw('1 = 0');
            }
        }
        $prCounts = $prQuery->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')->all();

        $reviewCount = (int) ($prCounts[PurchaseRequestStatus::SUBMITTED->value] ?? 0)
            + (int) ($prCounts[PurchaseRequestStatus::MANAGER_APPROVED->value] ?? 0)
            + (int) ($prCounts[PurchaseRequestStatus::PURCHASING_APPROVED->value] ?? 0);
        $poAndDeliveryCount = (int) ($prCounts[PurchaseRequestStatus::PO_ISSUED->value] ?? 0)
            + (int) ($prCounts[PurchaseRequestStatus::SHIPPED->value] ?? 0)
            + (int) ($prCounts[PurchaseRequestStatus::RECEIVED->value] ?? 0);
        $completedPrCount = (int) ($prCounts[PurchaseRequestStatus::COMPLETED->value] ?? 0);

        return [
            'todayAttendance' => $todayAttendance,
            'mySubmissions' => [
                'total' => $myLeavePending + $myExpensePending + $myPrPending,
                'leave' => $myLeavePending,
                'expense' => $myExpensePending,
                'procurement' => $myPrPending,
            ],
            'pendingApprovalsCount' => count($pendingApprovals),
            'incompleteAttendanceCount' => $incompleteAttendanceCount,
            'pendingSettlements' => [
                'count' => $pendingSettlementCount,
                'outstanding' => $pendingSettlementTotal,
            ],
            'procurementProgress' => [
                'review' => $reviewCount,
                'in_transit' => $poAndDeliveryCount,
                'completed' => $completedPrCount,
                'total_active' => $reviewCount + $poAndDeliveryCount,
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
            ->limit(6)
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
