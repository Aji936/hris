<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Workflow;

use App\Models\User;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\LeaveRequestStatus;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\LeaveRequest;
use App\Modules\Attendance\Models\LeaveType;
use App\Modules\CoreHR\Models\Department;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\Expense\Enums\ExpenseClaimType;
use App\Modules\RBAC\Enums\RoleName;
use App\Modules\Workflow\Models\ApprovalRoute;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UnifiedWorkflowHubAndReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        Storage::fake('local');
    }

    public function test_unified_approval_inbox_filters_and_audit_history_without_purchasing(): void
    {
        $this->assertFalse(in_array('Purchasing', RoleName::values(), true));

        $dept = Department::factory()->create(['name' => 'Produksi']);
        $mgrUser = User::factory()->create(['name' => 'Mgr Produksi']);
        $mgrUser->assignRole(RoleName::MANAGER->value);
        $mgrEmp = Employee::factory()->create(['user_id' => $mgrUser->id, 'department_id' => $dept->id]);

        $empUser = User::factory()->create(['name' => 'Staff Produksi']);
        $empUser->assignRole(RoleName::EMPLOYEE->value);
        $emp = Employee::factory()->create([
            'user_id' => $empUser->id,
            'department_id' => $dept->id,
            'manager_id' => $mgrEmp->id,
        ]);

        // Create Leave Request awaiting manager approval
        $leaveType = LeaveType::factory()->create();
        LeaveRequest::query()->create([
            'employee_id' => $emp->id,
            'leave_type_id' => $leaveType->id,
            'application_date' => now()->subDays(3)->toDateString(),
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
            'total_days' => 1,
            'reason' => 'Keperluan keluarga',
            'status' => LeaveRequestStatus::PENDING,
            'attachment_path' => 'leave-attachments/surat.pdf',
        ]);

        // Create Expense Claim awaiting manager approval
        $this->actingAs($empUser)
            ->postJson(route('expenses.store'), [
                'claim_type' => ExpenseClaimType::CASH_ADVANCE->value,
                'category' => 'TRANSPORT',
                'title' => 'Uang Muka Kunjungan Lapangan',
                'claim_date' => now()->toDateString(),
                'cash_advance_amount' => 750000,
                'receipts' => [UploadedFile::fake()->image('bon.jpg')],
            ])
            ->assertCreated();

        // Manager Unified Inbox sees ATTENDANCE and EXPENSE, filterable by department & urgency
        $allResp = $this->actingAs($mgrUser)
            ->getJson(route('workflow.approvals', ['department_id' => $dept->id]))
            ->assertOk();

        $modules = collect($allResp->json('data'))->pluck('module')->all();
        $this->assertContains('ATTENDANCE', $modules);
        $this->assertContains('EXPENSE', $modules);
        $this->assertNotContains('PURCHASING', $modules);

        // Filter urgency HIGH picks up Cash Advance & 3-day-old Leave Request
        $urgentResp = $this->actingAs($mgrUser)
            ->getJson(route('workflow.approvals', ['urgency' => 'HIGH']))
            ->assertOk();
        $this->assertGreaterThanOrEqual(2, count($urgentResp->json('data')));
    }

    public function test_approval_routing_settings_profile_preferences_notifications_and_attachments(): void
    {
        $hrAdmin = User::factory()->create(['name' => 'HR Admin']);
        $hrAdmin->assignRole(RoleName::HR_ADMIN->value);

        $dept = Department::factory()->create(['name' => 'Marketing']);

        $empUser = User::factory()->create(['name' => 'Rani Marketing']);
        $empUser->assignRole(RoleName::EMPLOYEE->value);
        $emp = Employee::factory()->create(['user_id' => $empUser->id, 'department_id' => $dept->id]);

        // Regular employee cannot access Approval Routing settings
        $this->actingAs($empUser)
            ->getJson(route('workflow.routing'))
            ->assertForbidden();

        // HR Admin loads default routes and saves custom department override
        $this->actingAs($hrAdmin)
            ->getJson(route('workflow.routing'))
            ->assertOk();
        $this->assertGreaterThanOrEqual(3, ApprovalRoute::query()->count());

        $this->actingAs($hrAdmin)
            ->postJson(route('workflow.routing.upsert'), [
                'module_key' => 'EXPENSE_CLAIM',
                'department_id' => $dept->id,
                'route_name' => 'Rute Klaim Marketing',
                'tier_1_role' => 'Manager',
                'tier_2_role' => 'Accounting',
                'tier_3_role' => 'Superadmin',
                'require_direct_manager' => true,
                'auto_escalate_hours' => 24,
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.route_name', 'Rute Klaim Marketing');

        // Employee updates profile + notification preferences
        $this->actingAs($empUser)
            ->patch(route('profile.update'), [
                'name' => 'Rani M.',
                'email' => $empUser->email,
                'notification_preferences' => [
                    'approval_results' => true,
                    'returned_revisions' => true,
                    'attendance_anomalies' => false,
                    'settlement_updates' => true,
                    'policy_announcements' => true,
                ],
            ])
            ->assertRedirect(route('profile.edit'));

        // Create attendance anomaly -> hidden when attendance_anomalies=false, visible when true
        Attendance::factory()->create([
            'employee_id' => $emp->id,
            'date' => now()->subDays(1)->toDateString(),
            'clock_in' => now()->subDays(1)->setTime(8, 0),
            'clock_out' => null,
            'status' => AttendanceStatus::LATE,
            'is_abnormal' => true,
            'abnormal_reason' => 'Belum clock-out',
        ]);

        $notifHidden = $this->actingAs($empUser->fresh())->getJson(route('workflow.notifications'))->assertOk();
        $this->assertNotContains('ATTENDANCE_ERROR', collect($notifHidden->json('data'))->pluck('category')->all());

        $empUser->update(['notification_preferences' => ['attendance_anomalies' => true]]);
        $notifShown = $this->actingAs($empUser->fresh())->getJson(route('workflow.notifications'))->assertOk();
        $this->assertContains('ATTENDANCE_ERROR', collect($notifShown->json('data'))->pluck('category')->all());

        // Attachments repository CSV export
        $this->actingAs($empUser)
            ->get(route('workflow.attachments.export-csv'))
            ->assertOk();
    }

    public function test_monthly_department_recap_and_unified_csv_exports(): void
    {
        $accounting = User::factory()->create(['name' => 'Accounting']);
        $accounting->assignRole(RoleName::ACCOUNTING->value);

        $hrAdmin = User::factory()->create(['name' => 'HR Admin']);
        $hrAdmin->assignRole(RoleName::HR_ADMIN->value);

        $dept = Department::factory()->create(['name' => 'Operasional']);
        $empUser = User::factory()->create(['name' => 'Budi Ops']);
        $empUser->assignRole(RoleName::EMPLOYEE->value);
        $emp = Employee::factory()->create(['user_id' => $empUser->id, 'department_id' => $dept->id]);

        $month = now()->format('Y-m');
        Attendance::factory()->create([
            'employee_id' => $emp->id,
            'date' => now()->toDateString(),
            'status' => AttendanceStatus::PRESENT,
            'overtime_minutes' => 120,
        ]);

        $this->actingAs($hrAdmin)
            ->getJson(route('workflow.reports', ['month' => $month, 'department_id' => $dept->id]))
            ->assertOk()
            ->assertJsonPath('data.totals.overtime_hours', 2);

        $attCsv = $this->actingAs($hrAdmin)
            ->get(route('workflow.exports.csv', ['type' => 'attendance', 'month' => $month, 'department_id' => $dept->id]))
            ->assertOk();
        $this->assertStringContainsString($emp->employee_code, $attCsv->streamedContent());

        // Accounting exports COA CSV while employee is forbidden
        $this->actingAs($accounting)
            ->get(route('workflow.exports.csv', ['type' => 'accounting', 'month' => $month]))
            ->assertOk();

        $this->actingAs($empUser)
            ->get(route('workflow.exports.csv', ['type' => 'accounting', 'month' => $month]))
            ->assertForbidden();

        // Dashboard renders cleanly with summary props
        $this->actingAs($hrAdmin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('pendingApprovalsCount');
    }
}
