<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Attendance;

use App\Models\User;
use App\Modules\Attendance\Enums\CalendarDayType;
use App\Modules\Attendance\Enums\LeavePermitType;
use App\Modules\Attendance\Enums\LeaveRequestStatus;
use App\Modules\Attendance\Enums\WorkPatternCategory;
use App\Modules\Attendance\Models\AnnualCalendar;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\CalendarChangeLog;
use App\Modules\Attendance\Models\FingerprintDevice;
use App\Modules\Attendance\Models\LeaveBalance;
use App\Modules\Attendance\Models\LeaveType;
use App\Modules\Attendance\Models\ShiftSchedule;
use App\Modules\Attendance\Models\WorkPattern;
use App\Modules\Attendance\Services\WorkPatternCalendarService;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\RBAC\Enums\RoleName;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IndonesianAttendanceExpansionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_indonesian_work_patterns_annual_calendar_and_biweekly_rotation_generator(): void
    {
        $hrAdmin = User::factory()->create(['name' => 'HR Admin']);
        $hrAdmin->assignRole(RoleName::HR_ADMIN->value);

        /** @var WorkPatternCalendarService $calendarService */
        $calendarService = $this->app->make(WorkPatternCalendarService::class);
        $patterns = $calendarService->ensureDefaultPatterns();

        $nonShift = $patterns->firstWhere('code', 'NON_SHIFT');
        $this->assertNotNull($nonShift);
        $fridayTimes = $nonShift->effectiveTimesForDate(CarbonImmutable::parse('2026-12-04')); // Friday
        $thursdayTimes = $nonShift->effectiveTimesForDate(CarbonImmutable::parse('2026-12-03')); // Thursday
        $this->assertSame('07:30:00', $thursdayTimes['start_time']);
        $this->assertSame('16:30:00', $thursdayTimes['end_time']);
        $this->assertSame('17:00:00', $fridayTimes['end_time']);
        $this->assertSame('11:30:00', $fridayTimes['break_start_time']);

        $shift3 = $patterns->firstWhere('code', 'SHIFT_3');
        $this->assertNotNull($shift3);
        $this->assertTrue($shift3->is_overnight);
        $this->assertSame('23:30:00', $shift3->start_time);
        $this->assertSame('07:30:00', $shift3->end_time);

        // Create holiday & special working day via endpoint -> logs to calendar_change_logs
        $this->actingAs($hrAdmin)
            ->postJson(route('attendance.schedules.calendars.upsert'), [
                'calendar_date' => '2026-12-25',
                'day_type' => CalendarDayType::NATIONAL_HOLIDAY->value,
                'title' => 'Hari Raya Natal',
                'change_reason' => 'SKB 3 Menteri',
            ])
            ->assertCreated();

        $this->actingAs($hrAdmin)
            ->postJson(route('attendance.schedules.calendars.upsert'), [
                'calendar_date' => '2026-12-26',
                'day_type' => CalendarDayType::SPECIAL_WORKING_DAY->value,
                'title' => 'Stock Opname Akhir Tahun',
                'is_working_day' => true,
            ])
            ->assertCreated();

        $this->assertSame(2, CalendarChangeLog::query()->count());

        $shiftEmp = Employee::factory()->create([
            'employee_code' => 'EMP-SHF-001',
            'work_category' => WorkPatternCategory::SHIFT->value,
        ]);

        // Generate 42 days (3 blocks of 14 days): SHIFT_1 -> SHIFT_2 -> SHIFT_3
        $this->actingAs($hrAdmin)
            ->postJson(route('attendance.schedules.generate-rotation'), [
                'start_date' => '2026-12-01',
                'end_date' => '2027-01-11',
                'initial_shift_code' => 'SHIFT_1',
                'respect_calendar' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.employee_count', 1)
            ->assertJsonPath('data.generated_schedules', 42);

        $day1 = ShiftSchedule::query()->with('workPattern')->where('employee_id', $shiftEmp->id)->whereDate('schedule_date', '2026-12-01')->firstOrFail();
        $day15 = ShiftSchedule::query()->with('workPattern')->where('employee_id', $shiftEmp->id)->whereDate('schedule_date', '2026-12-15')->firstOrFail();
        $day29 = ShiftSchedule::query()->with('workPattern')->where('employee_id', $shiftEmp->id)->whereDate('schedule_date', '2026-12-29')->firstOrFail();
        $christmas = ShiftSchedule::query()->where('employee_id', $shiftEmp->id)->whereDate('schedule_date', '2026-12-25')->firstOrFail();
        $specialSat = ShiftSchedule::query()->where('employee_id', $shiftEmp->id)->whereDate('schedule_date', '2026-12-26')->firstOrFail();

        $this->assertSame('SHIFT_1', $day1->workPattern->code);
        $this->assertSame('SHIFT_2', $day15->workPattern->code);
        $this->assertSame('SHIFT_3', $day29->workPattern->code);
        $this->assertTrue($christmas->is_off_day);
        $this->assertFalse($specialSat->is_off_day);
        $this->assertTrue($specialSat->is_holiday_override);
    }

    public function test_fingerprint_device_batch_import_personal_confirm_monthly_closing_and_csv_export(): void
    {
        $hrAdmin = User::factory()->create(['name' => 'HR Admin']);
        $hrAdmin->assignRole(RoleName::HR_ADMIN->value);

        $empUser = User::factory()->create(['name' => 'Rudi Hartono']);
        $empUser->assignRole(RoleName::EMPLOYEE->value);
        $emp = Employee::factory()->create([
            'user_id' => $empUser->id,
            'employee_code' => 'EMP-FP-001',
            'fingerprint_pin' => '1001',
            'full_name' => 'Rudi Hartono',
            'work_category' => WorkPatternCategory::NON_SHIFT->value,
        ]);

        // Register Fingerprint Device
        $deviceResp = $this->actingAs($hrAdmin)
            ->postJson(route('attendance.admin.devices.upsert'), [
                'code' => 'FP-LOBBY-01',
                'name' => 'ZKTeco Lobby Utama',
                'location' => 'Lobby Lantai 1',
                'ip_address' => '192.168.10.50',
                'connection_status' => 'ONLINE',
            ])
            ->assertCreated();

        $deviceId = (int) $deviceResp->json('data.id');

        // Import CSV batch logs (CLOCK_IN, BREAK_START, BREAK_END, CLOCK_OUT)
        $csvContent = implode("\n", [
            'employee_code,punched_at,punch_type',
            'EMP-FP-001,2026-11-26 07:25:00,CLOCK_IN',
            'EMP-FP-001,2026-11-26 12:02:00,BREAK_START',
            'EMP-FP-001,2026-11-26 12:58:00,BREAK_END',
            'EMP-FP-001,2026-11-26 16:35:00,CLOCK_OUT',
        ]);

        $this->actingAs($hrAdmin)
            ->postJson(route('attendance.admin.import-logs'), [
                'fingerprint_device_id' => $deviceId,
                'csv_content' => $csvContent,
            ])
            ->assertOk()
            ->assertJsonPath('data.imported_count', 4)
            ->assertJsonPath('data.abnormal_count', 0);

        $attendance = Attendance::query()
            ->where('employee_id', $emp->id)
            ->whereDate('date', '2026-11-26')
            ->firstOrFail();

        $this->assertSame('FINGERPRINT', $attendance->source);
        $this->assertNotNull($attendance->break_start_at);
        $this->assertNotNull($attendance->break_end_at);
        $this->assertSame(0, $attendance->late_minutes);

        // Personal Attendance Confirmation
        $this->actingAs($empUser)
            ->postJson(route('attendance.confirm', $attendance->id))
            ->assertOk()
            ->assertJsonPath('data.is_confirmed_by_employee', true);

        // Monthly Closing locks attendances for 2026-11
        $this->actingAs($hrAdmin)
            ->postJson(route('attendance.admin.monthly-closing'), [
                'period' => '2026-11',
                'notes' => 'Closing November 2026',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'CLOSED');

        $this->assertTrue($attendance->fresh()->is_locked);

        // Export CSV for Payroll
        $csvResp = $this->actingAs($hrAdmin)
            ->get(route('attendance.admin.export-csv', ['period' => '2026-11']))
            ->assertOk();
        $this->assertStringContainsString('EMP-FP-001', $csvResp->streamedContent());
    }

    public function test_unified_attendance_requests_overtime_correction_shift_change_return_and_cancel(): void
    {
        $hrAdmin = User::factory()->create(['name' => 'HRD Approver']);
        $hrAdmin->assignRole(RoleName::HR_ADMIN->value);

        /** @var WorkPatternCalendarService $calendarService */
        $calendarService = $this->app->make(WorkPatternCalendarService::class);
        $patterns = $calendarService->ensureDefaultPatterns();
        $shift1 = $patterns->firstWhere('code', 'SHIFT_1');
        $shift2 = $patterns->firstWhere('code', 'SHIFT_2');

        $empUser = User::factory()->create(['name' => 'Agus Setiawan']);
        $empUser->assignRole(RoleName::EMPLOYEE->value);
        $emp = Employee::factory()->create([
            'user_id' => $empUser->id,
            'employee_code' => 'EMP-REQ-001',
            'full_name' => 'Agus Setiawan',
            'work_category' => WorkPatternCategory::SHIFT->value,
            'work_pattern_id' => $shift1->id,
        ]);

        $annualType = LeaveType::factory()->create(['code' => 'ANNUAL', 'name' => 'Annual Leave']);
        $balance = LeaveBalance::factory()->create([
            'employee_id' => $emp->id,
            'leave_type_id' => $annualType->id,
            'year' => 2026,
            'total_quota' => 12,
            'used_quota' => 0,
            'pending_quota' => 0,
        ]);

        // 1. Hourly Annual Leave (2 hours = 0.25 day) -> return for revision -> resubmit -> cancel
        $hourlyResp = $this->actingAs($empUser)
            ->postJson(route('attendance.leave-requests.store'), [
                'leave_type_id' => $annualType->id,
                'application_type' => LeavePermitType::ANNUAL_LEAVE->value,
                'start_date' => '2026-11-28',
                'end_date' => '2026-11-28',
                'leave_duration_unit' => 'HOURLY',
                'requested_hours' => 2,
                'reason' => 'Izin urusan bank 2 jam',
            ])
            ->assertCreated()
            ->assertJsonPath('data.total_days', 0.25)
            ->assertJsonPath('data.leave_duration_unit', 'HOURLY');

        $hourlyId = (int) $hourlyResp->json('data.id');
        $this->assertSame(0.25, $balance->fresh()->pending_quota);

        // Return for revision releases pending quota
        $this->actingAs($hrAdmin)
            ->postJson(route('attendance.leave-requests.return', $hourlyId), [
                'return_reason' => 'Mohon lampirkan jam keluar-masuk lebih rinci',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequestStatus::RETURNED->value);
        $this->assertSame(0, $balance->fresh()->pending_quota);

        // Resubmit & cancel
        $this->actingAs($empUser)
            ->postJson(route('attendance.leave-requests.resubmit', $hourlyId), [
                'reason' => 'Izin bank pukul 09:00-11:00',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequestStatus::PENDING->value);
        $this->assertSame(0.25, $balance->fresh()->pending_quota);

        $this->actingAs($empUser)
            ->postJson(route('attendance.leave-requests.cancel', $hourlyId), ['reason' => 'Batal pergi'])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequestStatus::CANCELLED->value);
        $this->assertSame(0, $balance->fresh()->pending_quota);

        // 2. Overtime Request (21:00 - 23:30 = 150m total, 90m late-night 22:00-23:30)
        $otResp = $this->actingAs($empUser)
            ->postJson(route('attendance.leave-requests.store'), [
                'application_type' => LeavePermitType::OVERTIME->value,
                'overtime_mode' => 'PRE_APPLICATION',
                'start_date' => '2026-11-29',
                'end_date' => '2026-11-29',
                'start_time' => '21:00',
                'end_time' => '23:30',
                'reason' => 'Lembur maintenance mesin produksi',
            ])
            ->assertCreated()
            ->assertJsonPath('data.overtime_minutes', 150)
            ->assertJsonPath('data.late_night_overtime_minutes', 90);

        $this->actingAs($hrAdmin)
            ->postJson(route('attendance.leave-requests.approve', (int) $otResp->json('data.id')), ['level' => 3])
            ->assertOk();

        $otAttendance = Attendance::query()->where('employee_id', $emp->id)->whereDate('date', '2026-11-29')->firstOrFail();
        $this->assertSame(150, $otAttendance->overtime_minutes);
        $this->assertSame(90, $otAttendance->late_night_overtime_minutes);

        // 3. Timestamp Correction Request -> updates attendance on approval
        $corrResp = $this->actingAs($empUser)
            ->postJson(route('attendance.leave-requests.store'), [
                'application_type' => LeavePermitType::TIMESTAMP_CORRECTION->value,
                'start_date' => '2026-11-29',
                'end_date' => '2026-11-29',
                'correction_punch_type' => 'CLOCK_IN',
                'original_timestamp' => '2026-11-29 08:15:00',
                'corrected_timestamp' => '2026-11-29 07:28:00',
                'reason' => 'Mesin sidik jari sempat hang saat tap pagi',
            ])
            ->assertCreated();

        $this->actingAs($hrAdmin)
            ->postJson(route('attendance.leave-requests.approve', (int) $corrResp->json('data.id')), ['level' => 3])
            ->assertOk();

        $this->assertSame('07:28:00', $otAttendance->fresh()->clock_in?->format('H:i:s'));
        $this->assertSame(0, $otAttendance->fresh()->late_minutes);

        // 4. Shift Change Request -> updates shift_schedules on approval
        $shiftResp = $this->actingAs($empUser)
            ->postJson(route('attendance.leave-requests.store'), [
                'application_type' => LeavePermitType::SHIFT_CHANGE->value,
                'start_date' => '2026-12-02',
                'end_date' => '2026-12-02',
                'original_work_pattern_id' => $shift1->id,
                'requested_work_pattern_id' => $shift2->id,
                'is_special_event_day' => true,
                'reason' => 'Tukar shift untuk persiapan audit pabrik',
            ])
            ->assertCreated();

        $this->actingAs($hrAdmin)
            ->postJson(route('attendance.leave-requests.approve', (int) $shiftResp->json('data.id')), ['level' => 3])
            ->assertOk();

        $updatedSchedule = ShiftSchedule::query()
            ->where('employee_id', $emp->id)
            ->whereDate('schedule_date', '2026-12-02')
            ->firstOrFail();

        $this->assertSame($shift2->id, $updatedSchedule->work_pattern_id);
        $this->assertSame('SHIFT_SWAP', $updatedSchedule->source);
        $this->assertTrue($updatedSchedule->is_holiday_override);
    }
}
