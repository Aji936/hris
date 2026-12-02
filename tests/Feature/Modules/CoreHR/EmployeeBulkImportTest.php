<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\CoreHR;

use App\Models\User;
use App\Modules\Attendance\Enums\WorkPatternCategory;
use App\Modules\Attendance\Models\LeaveBalance;
use App\Modules\Attendance\Models\ShiftSchedule;
use App\Modules\Attendance\Models\WorkPattern;
use App\Modules\CoreHR\Enums\EmploymentStatus;
use App\Modules\CoreHR\Models\Department;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\CoreHR\Models\Position;
use App\Modules\CoreHR\Services\EmployeeImportService;
use App\Modules\CoreHR\Support\SpreadsheetHelper;
use App\Modules\RBAC\Enums\RoleName;
use Database\Seeders\OrganizationMasterSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EmployeeBulkImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RoleAndPermissionSeeder::class,
            OrganizationMasterSeeder::class,
        ]);
    }

    public function test_download_xlsx_and_csv_templates_and_rbac_blocking(): void
    {
        $hrAdmin = User::factory()->create();
        $hrAdmin->assignRole(RoleName::HR_ADMIN->value);

        $employee = User::factory()->create();
        $employee->assignRole(RoleName::EMPLOYEE->value);

        $this->actingAs($employee)
            ->get(route('core-hr.employees.import-template', ['format' => 'xlsx']))
            ->assertForbidden();

        $xlsxResp = $this->actingAs($hrAdmin)
            ->get(route('core-hr.employees.import-template', ['format' => 'xlsx']))
            ->assertOk();
        $this->assertStringStartsWith('PK', (string) $xlsxResp->getContent());

        $csvResp = $this->actingAs($hrAdmin)
            ->get(route('core-hr.employees.import-template', ['format' => 'csv']))
            ->assertOk();
        $csvContent = $csvResp->streamedContent();
        foreach (EmployeeImportService::TEMPLATE_HEADERS as $header) {
            $this->assertStringContainsString($header, $csvContent);
        }

        // Verify exact standardized 9 departments and 6 positions seeded
        $this->assertSame(9, Department::query()->count());
        $this->assertSame(6, Position::query()->count());
    }

    public function test_xlsx_import_creates_encrypted_employees_auto_syncs_fingerprint_pin_and_generates_shift_schedule(): void
    {
        $hrAdmin = User::factory()->create();
        $hrAdmin->assignRole(RoleName::HR_ADMIN->value);

        WorkPattern::query()->create([
            'code' => 'SHIFT_1',
            'name' => 'Shift 1 Pagi',
            'category' => WorkPatternCategory::SHIFT->value,
            'start_time' => '07:30:00',
            'end_time' => '15:30:00',
            'break_start_time' => '12:00:00',
            'break_end_time' => '13:00:00',
            'late_grace_period_minutes' => 0,
            'is_overnight' => false,
            'is_active' => true,
        ]);

        // Includes extra spaces, DD/MM/YYYY date, and Excel numeric serial date (34834 = 1995-05-15)
        $binary = SpreadsheetHelper::buildXlsxBinary(EmployeeImportService::TEMPLATE_HEADERS, [
            [
                '  20261001 ',
                '  Agus Setiawan  ',
                'agus.setiawan@hris.local',
                '081122334455',
                'L',
                '15/08/1990',
                '2026-01-10',
                'Injection (INJ)',
                'Supervisor',
                'Shift',
                'PKWTT',
                '3174011508900001',
                '112233445566778',
                '0001122334455',
                '12001122334',
                'BCA',
                '9988776655',
                '10.500.000',
                '14.5',
                'Manager',
            ],
            [
                '20261002',
                'Lina Marlina',
                'lina.marlina@hris.local',
                '081233445566',
                'P',
                '34834',
                '01/02/2026',
                'ACCT & FIN',
                'Leader',
                'Non Shift',
                'PKWT',
                '3174015505950002',
                '998877665544332',
                '0009988776655',
                '12009988776',
                'Mandiri',
                '1122334455',
                '8500000',
                '',
                'Accounting',
            ],
        ]);

        $tempFile = tempnam(sys_get_temp_dir(), 'emp_imp_').'.xlsx';
        file_put_contents($tempFile, $binary);
        $uploaded = new UploadedFile($tempFile, 'karyawan-200.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $resp = $this->actingAs($hrAdmin)
            ->postJson(route('core-hr.employees.import'), ['file' => $uploaded])
            ->assertOk();

        @unlink($tempFile);

        $resp->assertJsonPath('data.created_count', 2)
            ->assertJsonPath('data.updated_count', 0)
            ->assertJsonPath('data.failed_count', 0);

        $emp1 = Employee::query()->where('employee_code', '20261001')->firstOrFail();
        $this->assertSame('20261001', $emp1->fingerprint_pin);
        $this->assertSame('Agus Setiawan', $emp1->full_name);
        $this->assertSame('MALE', $emp1->gender);
        $this->assertSame('1990-08-15', $emp1->date_of_birth?->toDateString());
        $this->assertSame('2045-08-15', $emp1->retirement_date?->toDateString());
        $this->assertSame('10500000.00', (string) $emp1->basic_salary);
        $this->assertSame('SHIFT', $emp1->work_category);
        $this->assertSame(EmploymentStatus::PERMANENT, $emp1->status);
        $this->assertSame('3174011508900001', $emp1->national_id_number);
        $this->assertSame('0001122334455', $emp1->bpjs_kesehatan);
        $this->assertSame('12001122334', $emp1->bpjs_ketenagakerjaan);
        $this->assertTrue($emp1->user->hasRole(RoleName::MANAGER->value));
        $this->assertTrue((bool) $emp1->user->must_change_password);
        $this->assertTrue(ShiftSchedule::query()->where('employee_id', $emp1->id)->exists());

        // Verify raw DB ciphertext differs from plaintext PII
        $rawRow = DB::table('employees')->where('id', $emp1->id)->first();
        $this->assertNotSame('3174011508900001', $rawRow->national_id_number);

        $this->assertSame(9, Department::query()->count());
        $this->assertSame(6, Position::query()->count());
        $this->assertSame(14.5, (float) LeaveBalance::query()->where('employee_id', $emp1->id)->value('total_quota'));

        // Employee 2 used Excel serial date 34834 => 1995-05-15 => retirement 2050-05-15, default leave quota 12, Accounting role
        $emp2 = Employee::query()->where('employee_code', '20261002')->firstOrFail();
        $this->assertSame('20261002', $emp2->fingerprint_pin);
        $this->assertSame('1995-05-15', $emp2->date_of_birth?->toDateString());
        $this->assertSame('2050-05-15', $emp2->retirement_date?->toDateString());
        $this->assertSame('NON_SHIFT', $emp2->work_category);
        $this->assertSame(EmploymentStatus::CONTRACT, $emp2->status);
        $this->assertTrue($emp2->user->hasRole(RoleName::ACCOUNTING->value));
        $this->assertSame(12.0, (float) LeaveBalance::query()->where('employee_id', $emp2->id)->value('total_quota'));

        // Updating password clears must_change_password flag
        $this->actingAs($emp2->user)
            ->put(route('password.update'), [
                'current_password' => EmployeeImportService::DEFAULT_IMPORT_PASSWORD,
                'password' => 'NewSecurePass#2026',
                'password_confirmation' => 'NewSecurePass#2026',
            ])
            ->assertRedirect();
        $this->assertFalse((bool) $emp2->user->fresh()->must_change_password);
    }

    public function test_csv_upsert_and_row_level_validation_reporting_without_aborting_valid_rows(): void
    {
        $hrAdmin = User::factory()->create();
        $hrAdmin->assignRole(RoleName::HR_ADMIN->value);

        $dept = Department::query()->where('code', 'ENG')->firstOrFail();
        $existingEmp = Employee::factory()->create([
            'employee_code' => '20262001',
            'fingerprint_pin' => '20262001',
            'full_name' => 'Nama Lama',
            'department_id' => $dept->id,
        ]);

        // Semicolon CSV (Excel Indonesia style) with 1 update row + 1 invalid email row + 1 new valid row
        $csv = implode("\n", [
            implode(';', EmployeeImportService::TEMPLATE_HEADERS),
            '20262001;Nama Baru Diperbarui;'.$existingEmp->user->email.';0811111111;L;1991-03-20;2025-01-01;Engineering (ENG);Supervisor;Non Shift;PKWTT;3174012003910001;123456789012345;0001112223334;12001112223;BNI;5566778899;12000000;15;Employee',
            '20262009;Baris Error;email-tidak-valid;0822222222;P;1995-01-01;2026-01-01;Engineering (ENG);Operator;Non Shift;Probation;;;;;;;;12;Employee',
            '20262002;Karyawan Baru CSV;baru.csv@hris.local;0833333333;P;10/04/1993;2026-02-01;Human Resource (HRD);Leader;Non Shift;PKWTT;3174015004930005;555666777888999;0005556667778;12005556667;BRI;4433221100;7500000;12;HR Admin',
        ]);

        $uploaded = UploadedFile::fake()->createWithContent('karyawan.csv', $csv);

        $resp = $this->actingAs($hrAdmin)
            ->postJson(route('core-hr.employees.import'), ['file' => $uploaded])
            ->assertOk();

        $resp->assertJsonPath('data.total_rows', 3)
            ->assertJsonPath('data.created_count', 1)
            ->assertJsonPath('data.updated_count', 1)
            ->assertJsonPath('data.failed_count', 1)
            ->assertJsonPath('data.failures.0.nik', '20262009');

        $existingEmp->refresh();
        $this->assertSame('Nama Baru Diperbarui', $existingEmp->full_name);
        $this->assertSame('20262001', $existingEmp->fingerprint_pin);
        $this->assertSame('2046-03-20', $existingEmp->retirement_date?->toDateString());

        $newEmp = Employee::query()->where('employee_code', '20262002')->firstOrFail();
        $this->assertSame('20262002', $newEmp->fingerprint_pin);
        $this->assertTrue($newEmp->user->hasRole(RoleName::HR_ADMIN->value));
    }
}
