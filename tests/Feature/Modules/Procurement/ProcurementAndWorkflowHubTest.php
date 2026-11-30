<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Procurement;

use App\Models\User;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\CoreHR\Models\Department;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\Expense\Enums\ExpenseClaimType;
use App\Modules\Procurement\Enums\PurchaseConditionStatus;
use App\Modules\Procurement\Enums\PurchaseRequestStatus;
use App\Modules\Procurement\Enums\PurchaseRequestType;
use App\Modules\Procurement\Models\PurchaseDelivery;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseReceipt;
use App\Modules\Procurement\Models\PurchaseRequest;
use App\Modules\RBAC\Enums\RoleName;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProcurementAndWorkflowHubTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        Storage::fake('local');
    }

    public function test_centralized_procurement_full_seven_stage_lifecycle_and_recap(): void
    {
        $department = Department::factory()->create(['name' => 'Engineering']);

        $managerUser = User::factory()->create(['name' => 'Engineering Manager']);
        $managerUser->assignRole(RoleName::MANAGER->value);
        $managerEmp = Employee::factory()->create([
            'user_id' => $managerUser->id,
            'department_id' => $department->id,
        ]);

        $employeeUser = User::factory()->create(['name' => 'Andi Engineer']);
        $employeeUser->assignRole(RoleName::EMPLOYEE->value);
        Employee::factory()->create([
            'user_id' => $employeeUser->id,
            'department_id' => $department->id,
            'manager_id' => $managerEmp->id,
        ]);

        $purchasingUser = User::factory()->create(['name' => 'Dewi Purchasing']);
        $purchasingUser->assignRole(RoleName::PURCHASING->value);

        // 1. Employee submits ASSET_EQUIPMENT PR -> SUBMITTED (Diajukan)
        $quoteFile = UploadedFile::fake()->create('penawaran-laptop.pdf', 150, 'application/pdf');
        $prResp = $this->actingAs($employeeUser)
            ->postJson(route('procurement.store'), [
                'request_type' => PurchaseRequestType::ASSET_EQUIPMENT->value,
                'budget_category' => 'CAPEX_ASSET',
                'title' => 'Pengadaan 2 Laptop Workstation CAD',
                'justification' => 'Kebutuhan desain mesin proyek baru',
                'needed_by_date' => '2026-12-10',
                'items' => [
                    [
                        'item_name' => 'Laptop Workstation 32GB',
                        'specification' => 'i7 / 32GB / 1TB SSD',
                        'unit' => 'unit',
                        'quantity' => 2,
                        'estimated_unit_price' => 15000000,
                    ],
                ],
                'attachment' => $quoteFile,
            ])
            ->assertCreated();

        $prId = (int) $prResp->json('data.id');
        $this->assertSame(PurchaseRequestStatus::SUBMITTED->value, $prResp->json('data.status'));
        $this->assertSame('30000000.00', $prResp->json('data.estimated_total'));

        // Purchasing cannot skip Manager stage while direct manager is waiting
        $this->actingAs($purchasingUser)
            ->postJson(route('procurement.approve', $prId))
            ->assertStatus(422);

        // Regular employee cannot approve or issue PO
        $this->actingAs($employeeUser)
            ->postJson(route('procurement.issue-po', $prId), ['supplier_name' => 'PT Maju'])
            ->assertForbidden();

        // 2. Manager approves -> MANAGER_APPROVED (Disetujui Atasan)
        $this->actingAs($managerUser)
            ->postJson(route('procurement.approve', $prId), ['note' => 'Sesuai budget departemen'])
            ->assertOk()
            ->assertJsonPath('data.status', PurchaseRequestStatus::MANAGER_APPROVED->value);

        // 3. Purchasing approves -> PURCHASING_APPROVED (Disetujui Purchasing)
        $this->actingAs($purchasingUser)
            ->postJson(route('procurement.approve', $prId), ['note' => 'Vendor terverifikasi'])
            ->assertOk()
            ->assertJsonPath('data.status', PurchaseRequestStatus::PURCHASING_APPROVED->value);

        // 4. Purchasing issues PO -> PO_ISSUED (PO Diterbitkan)
        $poResp = $this->actingAs($purchasingUser)
            ->postJson(route('procurement.issue-po', $prId), [
                'supplier_name' => 'PT Teknologi Nusantara',
                'supplier_contact' => '021-555-9988',
                'po_date' => '2026-11-30',
                'payment_terms' => 'NET 30',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('purchase_orders', [
            'id' => (int) $poResp->json('data.id'),
            'supplier_name' => 'PT Teknologi Nusantara',
            'status' => 'ISSUED',
        ]);
        $this->assertSame(PurchaseRequestStatus::PO_ISSUED, PurchaseRequest::findOrFail($prId)->status);

        // 5. Purchasing records delivery -> SHIPPED (Dikirim)
        $this->actingAs($purchasingUser)
            ->postJson(route('procurement.deliveries.store', $prId), [
                'courier_name' => 'JNE Trucking',
                'tracking_number' => 'JTR-889900',
                'shipped_date' => '2026-12-01',
            ])
            ->assertCreated();

        $this->assertSame(PurchaseRequestStatus::SHIPPED, PurchaseRequest::findOrFail($prId)->status);
        $this->assertSame(1, PurchaseDelivery::query()->where('purchase_request_id', $prId)->count());

        // 6. Requester confirms receipt with shortage note -> RECEIVED (Diterima)
        $grnFile = UploadedFile::fake()->image('surat-jalan-diterima.jpg');
        $this->actingAs($employeeUser)
            ->postJson(route('procurement.receipts.store', $prId), [
                'received_date' => '2026-12-03',
                'condition_status' => PurchaseConditionStatus::SHORTAGE->value,
                'received_qty_total' => 1,
                'shortage_qty' => 1,
                'damaged_qty' => 0,
                'discrepancy_notes' => '1 unit masih menyusul batch ke-2',
                'attachment' => $grnFile,
            ])
            ->assertCreated();

        $this->assertSame(PurchaseRequestStatus::RECEIVED, PurchaseRequest::findOrFail($prId)->status);
        $this->assertSame(1, PurchaseReceipt::query()->where('purchase_request_id', $prId)->count());

        // 7. Purchasing completes PR -> COMPLETED (Selesai)
        $this->actingAs($purchasingUser)
            ->postJson(route('procurement.complete', $prId), ['note' => 'Batch susulan lengkap & ditutup'])
            ->assertOk()
            ->assertJsonPath('data.status', PurchaseRequestStatus::COMPLETED->value);

        // Verify PO recap endpoint / inertia props via service check
        $this->actingAs($purchasingUser)
            ->get(route('procurement.index'))
            ->assertOk();
    }

    public function test_procurement_all_request_types_return_resubmit_and_order_modification_cancellation(): void
    {
        $purchasingUser = User::factory()->create(['name' => 'Purchasing Lead']);
        $purchasingUser->assignRole(RoleName::PURCHASING->value);

        $staffUser = User::factory()->create(['name' => 'Staff Umum']);
        $staffUser->assignRole(RoleName::EMPLOYEE->value);
        Employee::factory()->create(['user_id' => $staffUser->id, 'manager_id' => null]);

        // Submit GENERAL PR -> return -> resubmit
        $genResp = $this->actingAs($staffUser)
            ->postJson(route('procurement.store'), [
                'request_type' => PurchaseRequestType::GENERAL->value,
                'budget_category' => 'OFFICE_SUPPLIES',
                'title' => 'Meja Rapat Kecil',
                'estimated_total' => 2500000,
            ])
            ->assertCreated();
        $genId = (int) $genResp->json('data.id');

        $this->actingAs($purchasingUser)
            ->postJson(route('procurement.return', $genId), ['reason' => 'Mohon cantumkan ukuran meja'])
            ->assertOk()
            ->assertJsonPath('data.status', PurchaseRequestStatus::RETURNED->value);

        $this->actingAs($staffUser)
            ->postJson(route('procurement.resubmit', $genId), [
                'title' => 'Meja Rapat 180x80cm',
                'estimated_total' => 2600000,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PurchaseRequestStatus::SUBMITTED->value);

        $this->actingAs($purchasingUser)->postJson(route('procurement.approve', $genId))->assertOk();
        $this->actingAs($purchasingUser)->postJson(route('procurement.issue-po', $genId), ['supplier_name' => 'CV Meubel'])->assertCreated();

        // Submit ORDER_MODIFICATION cancelling the prior PO
        $modResp = $this->actingAs($staffUser)
            ->postJson(route('procurement.store'), [
                'request_type' => PurchaseRequestType::ORDER_MODIFICATION->value,
                'related_request_id' => $genId,
                'title' => 'Pembatalan Pesanan Meja Rapat',
                'justification' => 'Ruangan direnovasi ulang',
            ])
            ->assertCreated();
        $modId = (int) $modResp->json('data.id');

        $this->actingAs($purchasingUser)
            ->postJson(route('procurement.approve', $modId), ['cancel_related_order' => true])
            ->assertOk()
            ->assertJsonPath('data.status', PurchaseRequestStatus::COMPLETED->value);

        $this->assertSame(PurchaseRequestStatus::CANCELLED, PurchaseRequest::findOrFail($genId)->status);
        $this->assertSame('CANCELLED', PurchaseOrder::where('purchase_request_id', $genId)->firstOrFail()->status);

        // Verify CONSUMABLE & REPAIR_REPLACEMENT types also create cleanly
        $this->actingAs($staffUser)
            ->postJson(route('procurement.store'), [
                'request_type' => PurchaseRequestType::CONSUMABLE->value,
                'title' => 'Kertas A4 20 Rim',
                'estimated_total' => 900000,
            ])
            ->assertCreated();

        $this->actingAs($staffUser)
            ->postJson(route('procurement.store'), [
                'request_type' => PurchaseRequestType::REPAIR_REPLACEMENT->value,
                'title' => 'Penggantian UPS Server',
                'estimated_total' => 3500000,
            ])
            ->assertCreated();
    }

    public function test_unified_workflow_inbox_notifications_attachments_and_dashboard_summary(): void
    {
        $dept = Department::factory()->create(['name' => 'Finance']);
        $mgrUser = User::factory()->create(['name' => 'Manager Fin']);
        $mgrUser->assignRole(RoleName::MANAGER->value);
        $mgrEmp = Employee::factory()->create(['user_id' => $mgrUser->id, 'department_id' => $dept->id]);

        $empUser = User::factory()->create(['name' => 'Staff Fin']);
        $empUser->assignRole(RoleName::EMPLOYEE->value);
        $emp = Employee::factory()->create([
            'user_id' => $empUser->id,
            'department_id' => $dept->id,
            'manager_id' => $mgrEmp->id,
        ]);

        // Create incomplete attendance record on past date -> surfaces in Notifications & Dashboard
        Attendance::factory()->create([
            'employee_id' => $emp->id,
            'date' => now()->subDays(2)->toDateString(),
            'clock_in' => now()->subDays(2)->setTime(7, 30),
            'clock_out' => null,
            'status' => AttendanceStatus::PRESENT,
            'is_abnormal' => true,
            'abnormal_reason' => 'Belum melakukan clock-out',
        ]);

        // Create Expense claim & Purchase request awaiting manager approval
        $this->actingAs($empUser)
            ->postJson(route('expenses.store'), [
                'claim_type' => ExpenseClaimType::REIMBURSEMENT->value,
                'category' => 'TRANSPORT',
                'title' => 'Tol Kantor Pusat',
                'claim_date' => now()->toDateString(),
                'actual_amount' => 120000,
                'receipts' => [UploadedFile::fake()->image('struk-tol.jpg')],
            ])
            ->assertCreated();

        $this->actingAs($empUser)
            ->postJson(route('procurement.store'), [
                'request_type' => PurchaseRequestType::CONSUMABLE->value,
                'title' => 'Toner Printer Finance',
                'estimated_total' => 750000,
                'attachment' => UploadedFile::fake()->create('spec-toner.pdf', 100, 'application/pdf'),
            ])
            ->assertCreated();

        // Manager Unified Inbox sees BOTH Expense and Procurement items + Attachments
        $inboxResp = $this->actingAs($mgrUser)
            ->getJson(route('workflow.approvals'))
            ->assertOk();

        $inboxModules = collect($inboxResp->json('data'))->pluck('module')->all();
        $this->assertContains('EXPENSE', $inboxModules);
        $this->assertContains('PURCHASING', $inboxModules);

        // Notifications for employee shows attendance error
        $notifResp = $this->actingAs($empUser)
            ->getJson(route('workflow.notifications'))
            ->assertOk();

        $notifCats = collect($notifResp->json('data'))->pluck('category')->all();
        $this->assertContains('ATTENDANCE_ERROR', $notifCats);

        // Attachments repository lists uploaded receipt and PR attachment
        $attResp = $this->actingAs($empUser)
            ->getJson(route('workflow.attachments'))
            ->assertOk();

        $attModules = collect($attResp->json('data'))->pluck('module')->all();
        $this->assertContains('EXPENSE', $attModules);
        $this->assertContains('PURCHASING', $attModules);

        // Dashboard renders cleanly with new summary props + existing announcements prop
        $this->actingAs($mgrUser)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('pendingApprovalsCount');
    }
}
