<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Attendance\Contracts\AttendanceRepositoryInterface;
use App\Modules\Attendance\Enums\AttendancePunchType;
use App\Modules\Attendance\Models\AnnualCalendar;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\AttendanceLog;
use App\Modules\Attendance\Models\ShiftSchedule;
use App\Modules\Attendance\Requests\ClockInRequest;
use App\Modules\Attendance\Requests\ClockOutRequest;
use App\Modules\Attendance\Resources\AttendanceResource;
use App\Modules\Attendance\Services\AttendanceAdminService;
use App\Modules\Attendance\Services\AttendanceService;
use App\Modules\Attendance\Services\FingerprintLogImportService;
use App\Modules\Attendance\Services\ShiftScheduleService;
use App\Modules\Attendance\Services\WorkPatternCalendarService;
use App\Modules\CoreHR\Contracts\EmployeeRepositoryInterface;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\RBAC\Enums\PermissionName;
use App\Shared\Exceptions\DomainException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class AttendanceController extends Controller
{
    public function __construct(
        private readonly AttendanceRepositoryInterface $attendanceRepository,
        private readonly EmployeeRepositoryInterface $employeeRepository,
        private readonly AttendanceService $attendanceService,
        private readonly WorkPatternCalendarService $workPatternCalendarService,
        private readonly ShiftScheduleService $shiftScheduleService,
        private readonly FingerprintLogImportService $fingerprintLogImportService,
        private readonly AttendanceAdminService $attendanceAdminService,
    ) {}

    public function portal(Request $request): InertiaResponse
    {
        Gate::authorize('viewSelf', Attendance::class);

        /** @var User $actor */
        $actor = $request->user();
        $employee = $this->employeeRepository->findByUserId($actor->id);
        $employee?->loadMissing(['shift', 'workPattern', 'department', 'position']);

        $this->workPatternCalendarService->ensureDefaultPatterns();

        $now = CarbonImmutable::now();
        $today = $now->toDateString();
        $startOfMonth = $now->startOfMonth()->toDateString();
        $endOfMonth = $now->endOfMonth()->toDateString();

        $todayRecord = $employee !== null
            ? $this->attendanceRepository->findByEmployeeAndDate($employee->id, $today)
            : null;
        $todayRecord?->loadMissing(['shift', 'workPattern']);

        $monthlyRecords = $employee !== null
            ? $this->attendanceRepository->getForEmployeeBetweenDates($employee->id, $startOfMonth, $endOfMonth)
            : collect();
        $monthlyRecords->loadMissing('workPattern');

        $todaySchedule = $employee !== null
            ? $this->shiftScheduleService->resolveEffectiveSchedule($employee, $now)
            : null;

        $upcomingSchedules = $employee !== null
            ? ShiftSchedule::query()
                ->with('workPattern')
                ->where('employee_id', $employee->id)
                ->whereDate('schedule_date', '>=', $today)
                ->whereDate('schedule_date', '<=', $now->addDays(14)->toDateString())
                ->orderBy('schedule_date')
                ->get()
                ->map(static fn (ShiftSchedule $s): array => [
                    'id' => $s->id,
                    'schedule_date' => $s->schedule_date->toDateString(),
                    'work_pattern_name' => $s->workPattern?->name ?? '-',
                    'work_pattern_code' => $s->workPattern?->code ?? '-',
                    'is_off_day' => (bool) $s->is_off_day,
                    'is_holiday_override' => (bool) $s->is_holiday_override,
                    'source' => $s->source,
                    'notes' => $s->notes,
                ])
                ->values()
                ->all()
            : [];

        $todayLogs = $employee !== null
            ? AttendanceLog::query()
                ->where('employee_id', $employee->id)
                ->whereDate('punched_at', $today)
                ->orderByDesc('punched_at')
                ->get()
                ->map(static fn (AttendanceLog $l): array => [
                    'id' => $l->id,
                    'punch_type' => $l->punch_type->value,
                    'punch_type_label' => $l->punch_type->label(),
                    'punched_at' => $l->punched_at->format('H:i:s'),
                    'source' => $l->source,
                    'is_abnormal' => (bool) $l->is_abnormal,
                ])
                ->values()
                ->all()
            : [];

        $monthlyHolidays = AnnualCalendar::query()
            ->whereDate('calendar_date', '>=', $startOfMonth)
            ->whereDate('calendar_date', '<=', $endOfMonth)
            ->orderBy('calendar_date')
            ->get()
            ->map(static fn (AnnualCalendar $c): array => [
                'date' => $c->calendar_date->toDateString(),
                'title' => $c->title,
                'day_type' => $c->day_type->value,
                'day_type_label' => $c->day_type->label(),
                'is_working_day' => (bool) $c->is_working_day,
            ])
            ->values()
            ->all();

        $effectivePattern = $todaySchedule['work_pattern'] ?? null;
        $effectiveTimes = $effectivePattern?->effectiveTimesForDate($now);

        return Inertia::render('Attendance/Index', [
            'employee' => $employee === null ? null : [
                'id' => $employee->id,
                'employee_code' => $employee->employee_code,
                'full_name' => $employee->full_name,
                'phone_number' => $employee->phone_number,
                'address' => $employee->address,
                'marital_status' => $employee->marital_status?->value ?? 'SINGLE',
                'dependents_count' => (int) ($employee->dependents_count ?? 0),
                'department_name' => $employee->department?->name,
                'position_title' => $employee->position?->title,
                'work_category' => $employee->work_category ?? 'NON_SHIFT',
                'shift' => ($todaySchedule['shift'] ?? $employee->shift) === null ? null : [
                    'id' => ($todaySchedule['shift'] ?? $employee->shift)->id,
                    'name' => $effectivePattern?->name ?? ($todaySchedule['shift'] ?? $employee->shift)->name,
                    'start_time' => $effectiveTimes['start_time'] ?? ($todaySchedule['shift'] ?? $employee->shift)->start_time,
                    'end_time' => $effectiveTimes['end_time'] ?? ($todaySchedule['shift'] ?? $employee->shift)->end_time,
                    'break_start_time' => $effectiveTimes['break_start_time'] ?? null,
                    'break_end_time' => $effectiveTimes['break_end_time'] ?? null,
                    'late_grace_period_minutes' => ($todaySchedule['shift'] ?? $employee->shift)->late_grace_period_minutes,
                ],
            ],
            'todayAttendance' => $todayRecord !== null
                ? (new AttendanceResource($todayRecord))->resolve()
                : null,
            'monthlyRecords' => AttendanceResource::collection($monthlyRecords)->resolve(),
            'upcomingSchedules' => $upcomingSchedules,
            'todayLogs' => $todayLogs,
            'monthlyHolidays' => $monthlyHolidays,
            'canManageAttendance' => (bool) ($actor->can(PermissionName::ATTENDANCE_VIEW->value) || $actor->can(PermissionName::ATTENDANCE_MANAGE->value)),
            'currentMonthLabel' => $now->format('F Y'),
            'serverTime' => $now->toIso8601String(),
        ]);
    }

    public function punch(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'punch_type' => ['required', 'string', Rule::in(AttendancePunchType::values())],
            'timestamp' => ['nullable', 'date'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $targetEmployee = $this->resolveTargetEmployee($actor, $validated['employee_id'] ?? null);
        Gate::authorize('clock', [Attendance::class, $targetEmployee]);

        $punchType = AttendancePunchType::from((string) $validated['punch_type']);

        try {
            $log = $this->fingerprintLogImportService->recordPunch(
                employee: $targetEmployee,
                punchType: $punchType,
                punchedAtStr: (string) ($validated['timestamp'] ?? now()->toIso8601String()),
                source: 'MOBILE',
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'attendance' => [$exception->getMessage()],
            ]);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $log], 201);
        }

        return redirect()->back()->with('success', $punchType->label().' berhasil dicatat.');
    }

    public function confirm(Request $request, Attendance $attendance): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $employee = $this->employeeRepository->findByUserId($actor->id);

        if ($employee === null) {
            abort(403);
        }

        try {
            $confirmed = $this->attendanceAdminService->confirmPersonalAttendance($attendance, $employee);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'attendance' => [$exception->getMessage()],
            ]);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return (new AttendanceResource($confirmed))->response();
        }

        return redirect()->back()->with('success', 'Konfirmasi kehadiran pribadi berhasil disimpan.');
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Attendance::class);

        $filters = $request->only(['employee_id', 'date', 'status']);
        $records = $this->attendanceRepository->paginateRecords($filters);

        return AttendanceResource::collection($records)->response();
    }

    public function clockIn(ClockInRequest $request): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $targetEmployee = $this->resolveTargetEmployee($actor, $request->validated('employee_id'));

        Gate::authorize('clock', [Attendance::class, $targetEmployee]);

        try {
            $attendance = $this->attendanceService->clockIn(
                employeeId: $targetEmployee->id,
                timestamp: $request->validated('timestamp'),
                ip: $request->ip(),
                location: $request->validated('location'),
                shiftId: $request->validated('shift_id'),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'attendance' => [$exception->getMessage()],
            ]);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return (new AttendanceResource($attendance))
                ->response()
                ->setStatusCode(201);
        }

        return redirect()->back()->with('success', 'Clock-in recorded successfully.');
    }

    public function clockOut(ClockOutRequest $request): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $targetEmployee = $this->resolveTargetEmployee($actor, $request->validated('employee_id'));

        Gate::authorize('clock', [Attendance::class, $targetEmployee]);

        try {
            $attendance = $this->attendanceService->clockOut(
                employeeId: $targetEmployee->id,
                timestamp: $request->validated('timestamp'),
                ip: $request->ip(),
                location: $request->validated('location'),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'attendance' => [$exception->getMessage()],
            ]);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return (new AttendanceResource($attendance))->response();
        }

        return redirect()->back()->with('success', 'Clock-out recorded successfully.');
    }

    private function resolveTargetEmployee(User $actor, int|string|null $requestedEmployeeId): Employee
    {
        if ($requestedEmployeeId !== null) {
            /** @var Employee $employee */
            $employee = $this->employeeRepository->findOrFail($requestedEmployeeId);

            return $employee;
        }

        $linkedEmployee = $this->employeeRepository->findByUserId($actor->id);
        if ($linkedEmployee === null) {
            throw ValidationException::withMessages([
                'employee_id' => ['Authenticated user is not linked to an employee profile.'],
            ]);
        }

        return $linkedEmployee;
    }
}
