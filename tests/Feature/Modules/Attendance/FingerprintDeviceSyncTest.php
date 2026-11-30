<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Attendance;

use App\Models\User;
use App\Modules\Attendance\Contracts\FingerprintDeviceClientInterface;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\LeavePermitType;
use App\Modules\Attendance\Enums\LeaveRequestStatus;
use App\Modules\Attendance\Enums\WorkPatternCategory;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\AttendanceRawLog;
use App\Modules\Attendance\Models\FingerprintDevice;
use App\Modules\Attendance\Models\LeaveRequest;
use App\Modules\Attendance\Models\ShiftSchedule;
use App\Modules\Attendance\Services\WorkPatternCalendarService;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\CoreHR\Support\SpreadsheetHelper;
use App\Modules\RBAC\Enums\RoleName;
use App\Shared\Exceptions\DomainException;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class FingerprintDeviceSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_terminal_crud_tcp_sync_deduplication_shift3_crossday_and_approved_overtime(): void
    {
        $hrAdmin = User::factory()->create(['name' => 'HR Admin']);
        $hrAdmin->assignRole(RoleName::HR_ADMIN->value);

        $empUser = User::factory()->create();
        $empUser->assignRole(RoleName::EMPLOYEE->value);

        // Unauthorized regular employee receives 403
        $this->actingAs($empUser)
            ->get(route('attendance.devices.index'))
            ->assertForbidden();

        /** @var WorkPatternCalendarService $calendarService */
        $calendarService = $this->app->make(WorkPatternCalendarService::class);
        $patterns = $calendarService->ensureDefaultPatterns();
        $nonShiftPattern = $patterns->firstWhere('code', 'NON_SHIFT');
        $shift3Pattern = $patterns->firstWhere('code', 'SHIFT_3');

        $fridayEmp = Employee::factory()->create([
            'employee_code' => 'EMP-FP-001',
            'fingerprint_pin' => '101',
            'work_category' => WorkPatternCategory::NON_SHIFT->value,
            'work_pattern_id' => $nonShiftPattern->id,
        ]);

        $nightEmp = Employee::factory()->create([
            'employee_code' => 'EMP-FP-002',
            'fingerprint_pin' => '202',
            'work_category' => WorkPatternCategory::SHIFT->value,
            'work_pattern_id' => $shift3Pattern->id,
        ]);

        // Schedule Shift 3 on 2026-11-26 (overnight 23:30 -> 07:30 next morning)
        ShiftSchedule::query()->create([
            'employee_id' => $nightEmp->id,
            'work_pattern_id' => $shift3Pattern->id,
            'shift_id' => $shift3Pattern->shift_id,
            'schedule_date' => '2026-11-26',
            'is_off_day' => false,
            'source' => 'AUTO_ROTATION',
        ]);

        $leaveType = \App\Modules\Attendance\Models\LeaveType::factory()->create();

        // Approved overtime on Friday 2026-11-27 (17:00 -> 19:00 = 120 min)
        LeaveRequest::query()->create([
            'employee_id' => $fridayEmp->id,
            'leave_type_id' => $leaveType->id,
            'application_type' => LeavePermitType::OVERTIME->value,
            'start_date' => '2026-11-27',
            'end_date' => '2026-11-27',
            'total_days' => 1,
            'requested_hours' => 2,
            'overtime_minutes' => 120,
            'late_night_overtime_minutes' => 0,
            'reason' => 'Lembur audit stok gudang',
            'status' => LeaveRequestStatus::APPROVED->value,
        ]);

        // Register terminal via endpoint
        $devResp = $this->actingAs($hrAdmin)
            ->postJson(route('attendance.devices.upsert'), [
                'name' => 'Mesin Lobby Utama',
                'location' => 'Lantai 1',
                'ip_address' => '192.168.1.201',
                'port' => 4370,
                'comm_key' => 1234,
                'protocol' => 'ZK_TCP',
                'is_active' => true,
            ])
            ->assertCreated();

        $deviceId = (int) $devResp->json('data.id');
        $this->assertDatabaseHas('fingerprint_devices', [
            'id' => $deviceId,
            'comm_key' => 1234,
            'protocol' => 'ZK_TCP',
        ]);

        // Bind fake TCP client simulating raw pulls from terminal
        $fakeLogs = [
            // Non-shift employee Friday late clock-in (07:45 vs 07:30) and clock-out 18:45 (105m OT within 120m approved)
            ['fingerprint_pin' => '101', 'scanned_at' => '2026-11-27 07:45:00', 'verify_mode' => 1, 'in_out_mode' => 0],
            ['fingerprint_pin' => '101', 'scanned_at' => '2026-11-27 18:45:00', 'verify_mode' => 1, 'in_out_mode' => 0],
            // Shift 3 overnight employee clocking in 23:25 on Nov 26 and out 07:35 on Nov 27
            ['fingerprint_pin' => '202', 'scanned_at' => '2026-11-26 23:25:00', 'verify_mode' => 1, 'in_out_mode' => 0],
            ['fingerprint_pin' => '202', 'scanned_at' => '2026-11-27 07:35:00', 'verify_mode' => 1, 'in_out_mode' => 1],
        ];

        $this->app->instance(FingerprintDeviceClientInterface::class, new class($fakeLogs) implements FingerprintDeviceClientInterface
        {
            /** @param list<array<string, mixed>> $logs */
            public function __construct(private readonly array $logs) {}

            public function pullAttendanceLogs(FingerprintDevice $device, int $timeoutSeconds = 5): array
            {
                return $this->logs;
            }
        });

        // First Sync Now pull
        $this->actingAs($hrAdmin)
            ->postJson(route('attendance.devices.sync', $deviceId))
            ->assertOk()
            ->assertJsonPath('data.inserted_raw_count', 4)
            ->assertJsonPath('data.processed_count', 4);

        // Second pull via Artisan command must deduplicate cleanly (0 new raw logs)
        $this->artisan('attendance:sync-devices')->assertExitCode(0);
        $this->assertSame(4, AttendanceRawLog::query()->count());

        // Verify Friday non-shift attendance + approved overtime (17:00 -> 18:45 = 105 mins)
        $friAtt = Attendance::query()->where('employee_id', $fridayEmp->id)->whereDate('date', '2026-11-27')->firstOrFail();
        $this->assertSame(AttendanceStatus::LATE, $friAtt->status);
        $this->assertSame(15, $friAtt->late_minutes);
        $this->assertSame(0, $friAtt->early_leave_minutes);
        $this->assertSame(105, $friAtt->overtime_minutes);

        // Verify Shift 3 cross-day attendance collapsed onto 2026-11-26
        $nightAtt = Attendance::query()->where('employee_id', $nightEmp->id)->whereDate('date', '2026-11-26')->firstOrFail();
        $this->assertSame('2026-11-26 23:25:00', $nightAtt->clock_in?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-27 07:35:00', $nightAtt->clock_out?->format('Y-m-d H:i:s'));
        $this->assertSame(0, $nightAtt->late_minutes);
        $this->assertSame(0, $nightAtt->early_leave_minutes);
    }

    public function test_upload_dat_and_xlsx_fallback_logs_and_timeout_resilience(): void
    {
        $hrAdmin = User::factory()->create();
        $hrAdmin->assignRole(RoleName::HR_ADMIN->value);

        /** @var WorkPatternCalendarService $calendarService */
        $calendarService = $this->app->make(WorkPatternCalendarService::class);
        $patterns = $calendarService->ensureDefaultPatterns();
        $nonShiftPattern = $patterns->firstWhere('code', 'NON_SHIFT');

        $emp = Employee::factory()->create([
            'employee_code' => 'EMP-DAT-01',
            'fingerprint_pin' => '303',
            'work_category' => WorkPatternCategory::NON_SHIFT->value,
            'work_pattern_id' => $nonShiftPattern->id,
        ]);

        // 1. Upload native ZKTeco attlog.dat format
        $datContent = implode("\n", [
            "303\t2026-11-24 07:20:00\t0\t1",
            "303\t2026-11-24 16:35:00\t1\t1",
            "999\t2026-11-24 07:30:00\t0\t1", // Unmatched PIN stays unprocessed cleanly
        ]);
        $datFile = UploadedFile::fake()->createWithContent('attlog.dat', $datContent);

        $this->actingAs($hrAdmin)
            ->postJson(route('attendance.devices.upload-log'), ['file' => $datFile])
            ->assertOk()
            ->assertJsonPath('data.inserted_raw_count', 3)
            ->assertJsonPath('data.processed_count', 2)
            ->assertJsonPath('data.unmatched_pin_count', 1);

        $att = Attendance::query()->where('employee_id', $emp->id)->whereDate('date', '2026-11-24')->firstOrFail();
        $this->assertSame(AttendanceStatus::PRESENT, $att->status);

        // 2. Upload .xlsx log with 1 duplicate + 1 new day
        $xlsxBinary = SpreadsheetHelper::buildXlsxBinary(
            ['fingerprint_pin', 'scanned_at', 'in_out_mode', 'verify_mode'],
            [
                ['303', '2026-11-24 07:20:00', '0', '1'], // duplicate
                ['303', '2026-11-25 07:25:00', '0', '1'], // new
            ],
        );
        $tmpXlsx = tempnam(sys_get_temp_dir(), 'attlog_').'.xlsx';
        file_put_contents($tmpXlsx, $xlsxBinary);
        $xlsxUpload = new UploadedFile($tmpXlsx, 'attlog.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $this->actingAs($hrAdmin)
            ->postJson(route('attendance.devices.upload-log'), ['file' => $xlsxUpload])
            ->assertOk()
            ->assertJsonPath('data.inserted_raw_count', 1)
            ->assertJsonPath('data.duplicate_skipped_count', 1)
            ->assertJsonPath('data.processed_count', 1);

        @unlink($tmpXlsx);

        // 3. Offline / timeout TCP terminal updates status gracefully without crashing
        $device = FingerprintDevice::query()->create([
            'code' => 'FP-OFFLINE-01',
            'name' => 'Mesin Gudang Jauh',
            'location' => 'Gudang',
            'ip_address' => '10.255.255.1',
            'port' => 4370,
            'comm_key' => 0,
            'protocol' => 'ZK_TCP',
            'is_active' => true,
        ]);

        $this->app->instance(FingerprintDeviceClientInterface::class, new class implements FingerprintDeviceClientInterface
        {
            public function pullAttendanceLogs(FingerprintDevice $device, int $timeoutSeconds = 5): array
            {
                throw new DomainException('Connection timed out');
            }
        });

        $this->actingAs($hrAdmin)
            ->postJson(route('attendance.devices.sync', $device->id))
            ->assertStatus(422);

        $this->assertSame('OFFLINE', $device->fresh()->connection_status);

        // 4. Verify 10-minute scheduler event is registered
        $schedule = $this->app->make(Schedule::class);
        $hasSyncEvent = collect($schedule->events())
            ->contains(static fn ($event): bool => str_contains((string) $event->command, 'attendance:sync-devices'));
        $this->assertTrue($hasSyncEvent);
    }
}
