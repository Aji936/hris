<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Enums\WorkPatternCategory;
use App\Modules\Attendance\Models\AnnualCalendar;
use App\Modules\Attendance\Models\Shift;
use App\Modules\Attendance\Models\ShiftSchedule;
use App\Modules\Attendance\Models\WorkPattern;
use App\Modules\CoreHR\Enums\EmploymentStatus;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\RBAC\Services\AuditLogService;
use App\Shared\Exceptions\DomainException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ShiftScheduleService
{
    public function __construct(
        private readonly WorkPatternCalendarService $workPatternCalendarService,
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Generate company-wide 2-week (14-day) uniform rotation schedules (Shift 1 -> Shift 2 -> Shift 3)
     * for Shift-category employees, integrated with the annual calendar.
     *
     * @param  list<int>|null  $employeeIds
     * @return array{generated_schedules: int, employee_count: int}
     */
    public function generateBiWeeklyRotation(
        string $startDate,
        string $endDate,
        string $initialShiftCode = 'SHIFT_1',
        ?array $employeeIds = null,
        bool $respectCalendar = true,
    ): array {
        $start = CarbonImmutable::parse($startDate)->startOfDay();
        $end = CarbonImmutable::parse($endDate)->startOfDay();

        if ($end->lt($start)) {
            throw new DomainException('End date must be on or after start date.');
        }

        if ($start->diffInDays($end) > 366) {
            throw new DomainException('Rotation generation range cannot exceed 366 days per batch.');
        }

        return DB::transaction(function () use ($start, $end, $initialShiftCode, $employeeIds, $respectCalendar): array {
            $patterns = $this->workPatternCalendarService->ensureDefaultPatterns();

            $shiftPatterns = $patterns
                ->where('category', WorkPatternCategory::SHIFT)
                ->sortBy('rotation_order')
                ->values();

            $orderedCodes = ['SHIFT_1', 'SHIFT_2', 'SHIFT_3'];
            $cyclePatterns = collect($orderedCodes)
                ->map(static fn (string $code): ?WorkPattern => $shiftPatterns->firstWhere('code', $code))
                ->filter()
                ->values();

            if ($cyclePatterns->isEmpty()) {
                throw new DomainException('No active shift rotation patterns found.');
            }

            $startIndex = $cyclePatterns->search(static fn (WorkPattern $p): bool => $p->code === strtoupper($initialShiftCode));
            if ($startIndex === false) {
                $startIndex = 0;
            }

            $employeesQuery = Employee::query()
                ->whereIn('status', [
                    EmploymentStatus::PERMANENT->value,
                    EmploymentStatus::PROBATION->value,
                    EmploymentStatus::CONTRACT->value,
                ]);

            if ($employeeIds !== null && $employeeIds !== []) {
                $employeesQuery->whereIn('id', $employeeIds);
            } else {
                $shiftEmployees = (clone $employeesQuery)->where('work_category', WorkPatternCategory::SHIFT->value)->get();
                if ($shiftEmployees->isNotEmpty()) {
                    $employeesQuery->where('work_category', WorkPatternCategory::SHIFT->value);
                }
            }

            $employees = $employeesQuery->orderBy('id')->get();
            if ($employees->isEmpty()) {
                return ['generated_schedules' => 0, 'employee_count' => 0];
            }

            $calendarMap = $respectCalendar
                ? AnnualCalendar::query()
                    ->whereDate('calendar_date', '>=', $start->toDateString())
                    ->whereDate('calendar_date', '<=', $end->toDateString())
                    ->get()
                    ->keyBy(static fn (AnnualCalendar $c): string => $c->calendar_date->toDateString())
                : collect();

            $generated = 0;
            $patternCount = $cyclePatterns->count();
            $totalDays = (int) $start->diffInDays($end);

            for ($offset = 0; $offset <= $totalDays; $offset++) {
                $currentDate = $start->addDays($offset);
                $dateStr = $currentDate->toDateString();

                // Bi-weekly (every 14 days) uniform rotation: Shift 1 -> Shift 2 -> Shift 3
                $blockIndex = intdiv($offset, 14);
                /** @var WorkPattern $assignedPattern */
                $assignedPattern = $cyclePatterns[($startIndex + $blockIndex) % $patternCount];

                /** @var AnnualCalendar|null $calendarEntry */
                $calendarEntry = $calendarMap->get($dateStr);

                $isOffDay = false;
                $isHolidayOverride = false;
                $notes = null;

                if ($calendarEntry !== null) {
                    if ($calendarEntry->is_working_day) {
                        $isOffDay = false;
                        $isHolidayOverride = true;
                        $notes = 'Hari Kerja Khusus: '.$calendarEntry->title;
                    } else {
                        $isOffDay = true;
                        $notes = $calendarEntry->day_type->label().': '.$calendarEntry->title;
                    }
                } elseif ($currentDate->isSunday()) {
                    $isOffDay = true;
                    $notes = 'Hari Libur Mingguan (Minggu)';
                }

                foreach ($employees as $employee) {
                    ShiftSchedule::query()->updateOrCreate(
                        [
                            'employee_id' => $employee->id,
                            'schedule_date' => $dateStr,
                        ],
                        [
                            'work_pattern_id' => $assignedPattern->id,
                            'shift_id' => $assignedPattern->shift_id,
                            'is_off_day' => $isOffDay,
                            'is_holiday_override' => $isHolidayOverride,
                            'source' => 'AUTO_ROTATION',
                            'notes' => $notes,
                        ],
                    );
                    $generated++;
                }
            }

            $this->auditLogService->record(
                event: 'shift_schedule.biweekly_generated',
                auditable: $cyclePatterns->first(),
                oldValues: null,
                newValues: [
                    'start_date' => $start->toDateString(),
                    'end_date' => $end->toDateString(),
                    'initial_shift_code' => $initialShiftCode,
                    'employee_count' => $employees->count(),
                    'generated_schedules' => $generated,
                ],
            );

            return [
                'generated_schedules' => $generated,
                'employee_count' => $employees->count(),
            ];
        });
    }

    public function overrideSchedule(
        int $employeeId,
        string $date,
        int $workPatternId,
        bool $isOffDay = false,
        string $source = 'MANUAL',
        ?string $notes = null,
        bool $isHolidayOverride = false,
    ): ShiftSchedule {
        return DB::transaction(function () use ($employeeId, $date, $workPatternId, $isOffDay, $source, $notes, $isHolidayOverride): ShiftSchedule {
            /** @var WorkPattern $pattern */
            $pattern = WorkPattern::query()->findOrFail($workPatternId);
            $dateStr = CarbonImmutable::parse($date)->toDateString();

            /** @var ShiftSchedule $schedule */
            $schedule = ShiftSchedule::query()->updateOrCreate(
                [
                    'employee_id' => $employeeId,
                    'schedule_date' => $dateStr,
                ],
                [
                    'work_pattern_id' => $pattern->id,
                    'shift_id' => $pattern->shift_id,
                    'is_off_day' => $isOffDay,
                    'is_holiday_override' => $isHolidayOverride,
                    'source' => $source,
                    'notes' => $notes,
                ],
            );

            $this->auditLogService->record(
                event: 'shift_schedule.overridden',
                auditable: $schedule,
                oldValues: null,
                newValues: [
                    'employee_id' => $employeeId,
                    'schedule_date' => $dateStr,
                    'work_pattern_id' => $pattern->id,
                    'is_off_day' => $isOffDay,
                    'source' => $source,
                ],
            );

            return $schedule->load(['employee:id,employee_code,full_name', 'workPattern', 'shift']);
        });
    }

    /**
     * Resolve effective work pattern, shift, and off-day flag for an employee on a given date.
     *
     * @return array{work_pattern: ?WorkPattern, shift: ?Shift, is_off_day: bool}
     */
    public function resolveEffectiveSchedule(Employee $employee, CarbonInterface $date): array
    {
        $dateStr = $date->toDateString();

        /** @var ShiftSchedule|null $schedule */
        $schedule = ShiftSchedule::query()
            ->with(['workPattern', 'shift'])
            ->where('employee_id', $employee->id)
            ->whereDate('schedule_date', $dateStr)
            ->first();

        if ($schedule !== null) {
            return [
                'work_pattern' => $schedule->workPattern,
                'shift' => $schedule->shift ?? $schedule->workPattern?->shift,
                'is_off_day' => (bool) $schedule->is_off_day,
            ];
        }

        $calendar = AnnualCalendar::query()->whereDate('calendar_date', $dateStr)->first();
        $isOffDay = $calendar !== null
            ? ! $calendar->is_working_day
            : ($employee->work_category !== WorkPatternCategory::SHIFT->value ? $date->isWeekend() : $date->isSunday());

        $pattern = $employee->workPattern;
        if ($pattern === null) {
            $patterns = $this->workPatternCalendarService->ensureDefaultPatterns();
            $defaultCode = $employee->work_category === WorkPatternCategory::SHIFT->value ? 'SHIFT_1' : 'NON_SHIFT';
            $pattern = $patterns->firstWhere('code', $defaultCode);
        }

        return [
            'work_pattern' => $pattern,
            'shift' => $employee->shift ?? $pattern?->shift,
            'is_off_day' => $isOffDay,
        ];
    }
}
