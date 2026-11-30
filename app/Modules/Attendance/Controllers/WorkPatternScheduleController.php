<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Attendance\Enums\CalendarDayType;
use App\Modules\Attendance\Enums\WorkPatternCategory;
use App\Modules\Attendance\Models\AnnualCalendar;
use App\Modules\Attendance\Models\CalendarChangeLog;
use App\Modules\Attendance\Models\ShiftSchedule;
use App\Modules\Attendance\Services\ShiftScheduleService;
use App\Modules\Attendance\Services\WorkPatternCalendarService;
use App\Modules\CoreHR\Enums\EmploymentStatus;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\RBAC\Enums\PermissionName;
use App\Modules\RBAC\Enums\RoleName;
use App\Shared\Exceptions\DomainException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class WorkPatternScheduleController extends Controller
{
    public function __construct(
        private readonly WorkPatternCalendarService $workPatternCalendarService,
        private readonly ShiftScheduleService $shiftScheduleService,
    ) {}

    public function index(Request $request): JsonResponse|InertiaResponse
    {
        abort_unless($this->canManage($request), 403);

        $patterns = $this->workPatternCalendarService->ensureDefaultPatterns();
        $year = (int) $request->query('year', (string) now()->year);
        $startDate = (string) $request->query('start_date', CarbonImmutable::now()->startOfMonth()->toDateString());
        $endDate = (string) $request->query('end_date', CarbonImmutable::now()->startOfMonth()->addDays(27)->toDateString());

        $calendars = AnnualCalendar::query()
            ->where('year', $year)
            ->orderBy('calendar_date')
            ->get()
            ->map(static fn (AnnualCalendar $c): array => [
                'id' => $c->id,
                'calendar_date' => $c->calendar_date->toDateString(),
                'year' => $c->year,
                'day_type' => $c->day_type->value,
                'day_type_label' => $c->day_type->label(),
                'title' => $c->title,
                'description' => $c->description,
                'is_working_day' => (bool) $c->is_working_day,
                'is_paid' => (bool) $c->is_paid,
            ])
            ->values()
            ->all();

        $changeLogs = CalendarChangeLog::query()
            ->with('actor:id,name')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(static fn (CalendarChangeLog $log): array => [
                'id' => $log->id,
                'calendar_date' => $log->calendar_date->toDateString(),
                'action' => $log->action,
                'reason' => $log->reason,
                'actor_name' => $log->actor?->name ?? 'System',
                'old_values' => $log->old_values,
                'new_values' => $log->new_values,
                'created_at' => $log->created_at?->format('Y-m-d H:i'),
            ])
            ->values()
            ->all();

        $schedules = ShiftSchedule::query()
            ->with(['employee:id,employee_code,full_name,work_category', 'workPattern:id,code,name,start_time,end_time'])
            ->whereDate('schedule_date', '>=', $startDate)
            ->whereDate('schedule_date', '<=', $endDate)
            ->orderBy('schedule_date')
            ->orderBy('employee_id')
            ->limit(300)
            ->get()
            ->map(static fn (ShiftSchedule $s): array => [
                'id' => $s->id,
                'employee_id' => $s->employee_id,
                'employee_code' => $s->employee?->employee_code ?? '-',
                'employee_name' => $s->employee?->full_name ?? '-',
                'work_pattern_id' => $s->work_pattern_id,
                'work_pattern_code' => $s->workPattern?->code ?? '-',
                'work_pattern_name' => $s->workPattern?->name ?? '-',
                'schedule_date' => $s->schedule_date->toDateString(),
                'is_off_day' => (bool) $s->is_off_day,
                'is_holiday_override' => (bool) $s->is_holiday_override,
                'source' => $s->source,
                'notes' => $s->notes,
            ])
            ->values()
            ->all();

        $employees = Employee::query()
            ->whereIn('status', [
                EmploymentStatus::PERMANENT->value,
                EmploymentStatus::PROBATION->value,
                EmploymentStatus::CONTRACT->value,
            ])
            ->orderBy('employee_code')
            ->get(['id', 'employee_code', 'full_name', 'work_category', 'work_pattern_id']);

        $payload = [
            'year' => $year,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'workPatterns' => $patterns->values()->all(),
            'calendars' => $calendars,
            'changeLogs' => $changeLogs,
            'schedules' => $schedules,
            'employees' => $employees,
        ];

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $payload]);
        }

        return Inertia::render('Attendance/Schedule/Index', $payload);
    }

    public function upsertPattern(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($this->canManage($request), 403);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:120'],
            'category' => ['required', 'string', Rule::in(WorkPatternCategory::values())],
            'is_overnight' => ['sometimes', 'boolean'],
            'start_time' => ['required', 'string'],
            'end_time' => ['required', 'string'],
            'break_start_time' => ['nullable', 'string'],
            'break_end_time' => ['nullable', 'string'],
            'friday_start_time' => ['nullable', 'string'],
            'friday_end_time' => ['nullable', 'string'],
            'friday_break_start_time' => ['nullable', 'string'],
            'friday_break_end_time' => ['nullable', 'string'],
            'late_grace_period_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            'rotation_order' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $pattern = $this->workPatternCalendarService->upsertWorkPattern($validated);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $pattern], 201);
        }

        return redirect()->back()->with('success', 'Pola kerja berhasil disimpan.');
    }

    public function upsertCalendar(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($this->canManage($request), 403);

        $validated = $request->validate([
            'calendar_date' => ['required', 'date_format:Y-m-d'],
            'day_type' => ['required', 'string', Rule::in(CalendarDayType::values())],
            'title' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_working_day' => ['sometimes', 'boolean'],
            'is_paid' => ['sometimes', 'boolean'],
            'change_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $entry = $this->workPatternCalendarService->upsertCalendarEntry($validated);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $entry], 201);
        }

        return redirect()->back()->with('success', 'Kalender tahunan berhasil diperbarui dan dicatat dalam riwayat perubahan.');
    }

    public function destroyCalendar(Request $request, AnnualCalendar $calendar): JsonResponse|RedirectResponse
    {
        abort_unless($this->canManage($request), 403);

        $this->workPatternCalendarService->deleteCalendarEntry($calendar, $request->input('reason'));

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Entri kalender berhasil dihapus.']);
        }

        return redirect()->back()->with('success', 'Entri kalender tahunan berhasil dihapus.');
    }

    public function generateRotation(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($this->canManage($request), 403);

        $validated = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'initial_shift_code' => ['required', 'string', Rule::in(['SHIFT_1', 'SHIFT_2', 'SHIFT_3'])],
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer', 'exists:employees,id'],
            'respect_calendar' => ['sometimes', 'boolean'],
        ]);

        try {
            $result = $this->shiftScheduleService->generateBiWeeklyRotation(
                startDate: (string) $validated['start_date'],
                endDate: (string) $validated['end_date'],
                initialShiftCode: (string) $validated['initial_shift_code'],
                employeeIds: $validated['employee_ids'] ?? null,
                respectCalendar: (bool) ($validated['respect_calendar'] ?? true),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['schedule' => [$exception->getMessage()]]);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $result], 201);
        }

        return redirect()->back()->with(
            'success',
            "Jadwal rotasi 2 mingguan berhasil dibuat ({$result['generated_schedules']} entri untuk {$result['employee_count']} karyawan).",
        );
    }

    public function overrideSchedule(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($this->canManage($request), 403);

        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'work_pattern_id' => ['required', 'integer', 'exists:work_patterns,id'],
            'is_off_day' => ['sometimes', 'boolean'],
            'is_holiday_override' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $schedule = $this->shiftScheduleService->overrideSchedule(
            employeeId: (int) $validated['employee_id'],
            date: (string) $validated['schedule_date'],
            workPatternId: (int) $validated['work_pattern_id'],
            isOffDay: (bool) ($validated['is_off_day'] ?? false),
            source: 'MANUAL',
            notes: $validated['notes'] ?? null,
            isHolidayOverride: (bool) ($validated['is_holiday_override'] ?? false),
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $schedule]);
        }

        return redirect()->back()->with('success', 'Jadwal kerja karyawan berhasil diperbarui.');
    }

    private function canManage(Request $request): bool
    {
        $user = $request->user();
        if ($user === null) {
            return false;
        }

        return $user->hasRole([RoleName::SUPERADMIN->value, RoleName::HR_ADMIN->value])
            || $user->can(PermissionName::ATTENDANCE_MANAGE->value)
            || $user->can(PermissionName::ATTENDANCE_VIEW->value);
    }
}
