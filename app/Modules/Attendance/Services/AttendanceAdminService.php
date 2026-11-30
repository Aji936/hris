<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\LeaveRequestStatus;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\AttendanceMonthlyClosing;
use App\Modules\Attendance\Models\LeaveRequest;
use App\Modules\CoreHR\Enums\EmploymentStatus;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\RBAC\Services\AuditLogService;
use App\Shared\Exceptions\DomainException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AttendanceAdminService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    public function confirmPersonalAttendance(Attendance $attendance, Employee $employee): Attendance
    {
        if ((int) $attendance->employee_id !== (int) $employee->id) {
            throw new DomainException('Anda hanya dapat mengonfirmasi catatan kehadiran Anda sendiri.');
        }

        $attendance->update([
            'is_confirmed_by_employee' => true,
            'confirmed_at' => now(),
        ]);

        return $attendance->fresh(['shift', 'workPattern']) ?? $attendance;
    }

    /**
     * Build admin attendance overview for a target date (default today) including unstamped employees.
     *
     * @param  array{date?: string, employee_id?: int|string, filter?: string}  $filters
     * @return array<string, mixed>
     */
    public function getAdminOverview(array $filters = []): array
    {
        $targetDate = ! empty($filters['date'])
            ? CarbonImmutable::parse((string) $filters['date'])->toDateString()
            : CarbonImmutable::now()->toDateString();

        $employeeFilterId = ! empty($filters['employee_id']) ? (int) $filters['employee_id'] : null;
        $statusFilter = strtoupper(trim((string) ($filters['filter'] ?? 'ALL')));

        $activeEmployees = Employee::query()
            ->with(['department:id,name', 'position:id,title', 'workPattern:id,code,name'])
            ->whereIn('status', [
                EmploymentStatus::PERMANENT->value,
                EmploymentStatus::PROBATION->value,
                EmploymentStatus::CONTRACT->value,
            ])
            ->when($employeeFilterId !== null, static fn ($q) => $q->whereKey($employeeFilterId))
            ->orderBy('employee_code')
            ->get();

        $recordsByEmployee = Attendance::query()
            ->with(['shift', 'workPattern'])
            ->whereDate('date', $targetDate)
            ->when($employeeFilterId !== null, static fn ($q) => $q->where('employee_id', $employeeFilterId))
            ->get()
            ->keyBy('employee_id');

        $rows = [];
        $summary = [
            'total_employees' => $activeEmployees->count(),
            'present' => 0,
            'unstamped' => 0,
            'abnormal' => 0,
            'late_or_early' => 0,
        ];

        foreach ($activeEmployees as $emp) {
            /** @var Attendance|null $att */
            $att = $recordsByEmployee->get($emp->id);

            $isUnstamped = $att === null || $att->clock_in === null;
            $isAbnormal = $att !== null && ($att->is_abnormal || ($att->clock_in !== null && $att->clock_out === null && $targetDate < now()->toDateString()));
            $isLateOrEarly = $att !== null && ($att->late_minutes > 0 || $att->early_leave_minutes > 0);

            if (! $isUnstamped) {
                $summary['present']++;
            } else {
                $summary['unstamped']++;
            }
            if ($isAbnormal) {
                $summary['abnormal']++;
            }
            if ($isLateOrEarly) {
                $summary['late_or_early']++;
            }

            $matchesFilter = match ($statusFilter) {
                'UNSTAMPED' => $isUnstamped,
                'ABNORMAL' => $isAbnormal,
                'LATE_OR_EARLY' => $isLateOrEarly,
                default => true,
            };

            if (! $matchesFilter) {
                continue;
            }

            $rows[] = [
                'employee_id' => $emp->id,
                'employee_code' => $emp->employee_code,
                'full_name' => $emp->full_name,
                'department_name' => $emp->department?->name ?? '-',
                'work_category' => $emp->work_category ?? 'NON_SHIFT',
                'work_pattern_name' => $att?->workPattern?->name ?? $emp->workPattern?->name ?? $att?->shift?->name ?? '-',
                'date' => $targetDate,
                'attendance_id' => $att?->id,
                'clock_in' => $att?->clock_in?->format('H:i:s'),
                'clock_out' => $att?->clock_out?->format('H:i:s'),
                'break_start_at' => $att?->break_start_at?->format('H:i:s'),
                'break_end_at' => $att?->break_end_at?->format('H:i:s'),
                'late_minutes' => $att?->late_minutes ?? 0,
                'early_leave_minutes' => $att?->early_leave_minutes ?? 0,
                'work_duration_minutes' => $att?->work_duration_minutes ?? 0,
                'overtime_minutes' => $att?->overtime_minutes ?? 0,
                'late_night_overtime_minutes' => $att?->late_night_overtime_minutes ?? 0,
                'status' => $att?->status->value ?? 'UNSTAMPED',
                'source' => $att?->source ?? '-',
                'is_unstamped' => $isUnstamped,
                'is_abnormal' => $isAbnormal,
                'abnormal_reason' => $att?->abnormal_reason,
                'is_confirmed_by_employee' => (bool) ($att?->is_confirmed_by_employee ?? false),
                'is_locked' => (bool) ($att?->is_locked ?? false),
            ];
        }

        return [
            'date' => $targetDate,
            'filter' => $statusFilter,
            'summary' => $summary,
            'rows' => $rows,
        ];
    }

    /**
     * Close monthly attendance period, locking records and storing summary totals for Payroll.
     */
    public function closeMonth(string $period, int $actorId, ?string $notes = null): AttendanceMonthlyClosing
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $period)) {
            throw new DomainException('Format periode harus YYYY-MM (contoh: 2026-11).');
        }

        $start = CarbonImmutable::parse($period.'-01')->startOfMonth();
        $end = $start->endOfMonth();

        return DB::transaction(function () use ($period, $start, $end, $actorId, $notes): AttendanceMonthlyClosing {
            $records = Attendance::query()
                ->whereDate('date', '>=', $start->toDateString())
                ->whereDate('date', '<=', $end->toDateString())
                ->get();

            $totalEmployees = $records->pluck('employee_id')->unique()->count();
            $totalWorkMinutes = (int) $records->sum('work_duration_minutes');
            $totalOvertimeMinutes = (int) $records->sum('overtime_minutes');
            $totalLateNightOvertime = (int) $records->sum('late_night_overtime_minutes');

            Attendance::query()
                ->whereDate('date', '>=', $start->toDateString())
                ->whereDate('date', '<=', $end->toDateString())
                ->update(['is_locked' => true]);

            /** @var AttendanceMonthlyClosing $closing */
            $closing = AttendanceMonthlyClosing::query()->updateOrCreate(
                ['period' => $period],
                [
                    'start_date' => $start->toDateString(),
                    'end_date' => $end->toDateString(),
                    'status' => 'CLOSED',
                    'closed_by' => $actorId,
                    'closed_at' => now(),
                    'total_employees' => $totalEmployees,
                    'total_work_minutes' => $totalWorkMinutes,
                    'total_overtime_minutes' => $totalOvertimeMinutes,
                    'total_late_night_overtime_minutes' => $totalLateNightOvertime,
                    'notes' => $notes,
                ],
            );

            $this->auditLogService->record(
                event: 'attendance.monthly_closed',
                auditable: $closing,
                oldValues: null,
                newValues: [
                    'period' => $period,
                    'total_employees' => $totalEmployees,
                    'total_work_minutes' => $totalWorkMinutes,
                    'total_overtime_minutes' => $totalOvertimeMinutes,
                    'total_late_night_overtime_minutes' => $totalLateNightOvertime,
                ],
                actorId: $actorId,
            );

            return $closing->load('closer:id,name');
        });
    }

    /**
     * Build monthly attendance summary rows for CSV export (Payroll integration).
     *
     * @return list<array<string, int|float|string>>
     */
    public function buildMonthlyCsvRows(string $period): array
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $period)) {
            $period = CarbonImmutable::now()->format('Y-m');
        }

        $start = CarbonImmutable::parse($period.'-01')->startOfMonth();
        $end = $start->endOfMonth();

        $employees = Employee::query()
            ->with('department:id,name')
            ->whereIn('status', [
                EmploymentStatus::PERMANENT->value,
                EmploymentStatus::PROBATION->value,
                EmploymentStatus::CONTRACT->value,
            ])
            ->orderBy('employee_code')
            ->get();

        $attendances = Attendance::query()
            ->whereDate('date', '>=', $start->toDateString())
            ->whereDate('date', '<=', $end->toDateString())
            ->get()
            ->groupBy('employee_id');

        $leaves = LeaveRequest::query()
            ->whereIn('status', [LeaveRequestStatus::APPROVED->value, LeaveRequestStatus::APPROVED_HRD->value])
            ->whereDate('start_date', '>=', $start->toDateString())
            ->whereDate('start_date', '<=', $end->toDateString())
            ->get()
            ->groupBy('employee_id');

        $rows = [];
        foreach ($employees as $emp) {
            $empAtt = $attendances->get($emp->id, collect());
            $empLeaves = $leaves->get($emp->id, collect());

            $presentDays = $empAtt->whereIn('status', [AttendanceStatus::PRESENT, AttendanceStatus::LATE])->count();
            $lateDays = $empAtt->where('late_minutes', '>', 0)->count();

            $rows[] = [
                'period' => $period,
                'employee_code' => $emp->employee_code,
                'full_name' => $emp->full_name,
                'department' => $emp->department?->name ?? '-',
                'work_category' => $emp->work_category ?? 'NON_SHIFT',
                'present_days' => $presentDays,
                'late_days' => $lateDays,
                'late_minutes' => (int) $empAtt->sum('late_minutes'),
                'early_leave_minutes' => (int) $empAtt->sum('early_leave_minutes'),
                'work_hours' => round(((int) $empAtt->sum('work_duration_minutes')) / 60, 2),
                'overtime_hours' => round(((int) $empAtt->sum('overtime_minutes')) / 60, 2),
                'late_night_overtime_hours' => round(((int) $empAtt->sum('late_night_overtime_minutes')) / 60, 2),
                'leave_days' => round((float) $empLeaves->sum('total_days'), 2),
                'abnormal_count' => $empAtt->where('is_abnormal', true)->count(),
            ];
        }

        return $rows;
    }
}
