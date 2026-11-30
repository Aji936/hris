<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Expense;

use App\Models\User;
use App\Modules\CoreHR\Models\Department;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\Expense\Enums\DisbursementType;
use App\Modules\Expense\Enums\ExpenseClaimStatus;
use App\Modules\Expense\Enums\ExpenseClaimType;
use App\Modules\Expense\Enums\ReceiptVerificationStatus;
use App\Modules\Expense\Enums\SettlementStatus;
use App\Modules\Expense\Models\ExpenseClaim;
use App\Modules\Expense\Models\PaymentDisbursement;
use App\Modules\Expense\Models\Settlement;
use App\Modules\RBAC\Enums\RoleName;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExpenseAndSettlementWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        Storage::fake('local');
    }

    public function test_accounting_role_exists_with_settlement_permissions_without_breaking_existing_roles(): void
    {
        $accounting = User::factory()->create(['name' => 'Accounting Staff']);
        $accounting->assignRole(RoleName::ACCOUNTING->value);

        $employee = User::factory()->create(['name' => 'Regular Employee']);
        $employee->assignRole(RoleName::EMPLOYEE->value);

        $this->assertTrue($accounting->hasRole(RoleName::ACCOUNTING->value));
        $this->assertTrue($accounting->can('expense.verify_accounting'));
        $this->assertTrue($accounting->can('settlement.manage'));
        $this->assertTrue($accounting->can('settlement.export'));

        $this->actingAs($employee)
            ->getJson(route('settlements.index'))
            ->assertForbidden();

        $this->actingAs($employee)
            ->get(route('settlements.export-csv'))
            ->assertForbidden();
    }

    public function test_reimbursement_and_travel_claim_manager_then_accounting_receipt_verification_and_settlement_payment(): void
    {
        $department = Department::factory()->create(['name' => 'Operasional']);
        $managerUser = User::factory()->create(['name' => 'Mgr Ops']);
        $managerUser->assignRole(RoleName::MANAGER->value);
        $managerEmp = Employee::factory()->create([
            'user_id' => $managerUser->id,
            'department_id' => $department->id,
        ]);

        $employeeUser = User::factory()->create(['name' => 'Budi Staff']);
        $employeeUser->assignRole(RoleName::EMPLOYEE->value);
        $employeeEmp = Employee::factory()->create([
            'user_id' => $employeeUser->id,
            'department_id' => $department->id,
            'manager_id' => $managerEmp->id,
        ]);

        $accountingUser = User::factory()->create(['name' => 'Siti Accounting']);
        $accountingUser->assignRole(RoleName::ACCOUNTING->value);

        // 1. Employee submits TRAVEL_TRANSPORT claim with receipt file
        $receiptFile = UploadedFile::fake()->image('tiket-kereta.jpg');
        $storeResp = $this->actingAs($employeeUser)
            ->postJson(route('expenses.store'), [
                'claim_type' => ExpenseClaimType::TRAVEL_TRANSPORT->value,
                'category' => 'TRANSPORT',
                'expense_account' => '6200-PERJALANAN_DINAS',
                'title' => 'Perjalanan Dinas Kunjungan Pabrik Bandung',
                'claim_date' => '2026-11-20',
                'period_start' => '2026-11-18',
                'period_end' => '2026-11-19',
                'destination' => 'Bandung',
                'items' => [
                    ['description' => 'Tiket Kereta PP', 'quantity' => 1, 'unit_price' => 350000],
                    ['description' => 'Transportasi Lokal', 'quantity' => 2, 'unit_price' => 75000],
                ],
                'receipts' => [$receiptFile],
            ])
            ->assertCreated();

        $claimId = (int) $storeResp->json('data.id');
        $receiptId = (int) $storeResp->json('data.receipts.0.id');
        $this->assertSame(ExpenseClaimStatus::PENDING_MANAGER->value, $storeResp->json('data.status'));
        $this->assertSame('500000.00', $storeResp->json('data.actual_amount'));

        // Accounting cannot skip manager stage while status is PENDING_MANAGER
        $this->actingAs($accountingUser)
            ->postJson(route('expenses.approve', $claimId))
            ->assertStatus(422);

        // 2. Manager approves -> moves to PENDING_ACCOUNTING
        $this->actingAs($managerUser)
            ->postJson(route('expenses.approve', $claimId), ['note' => 'Disetujui atasan'])
            ->assertOk()
            ->assertJsonPath('data.status', ExpenseClaimStatus::PENDING_ACCOUNTING->value);

        // 3. Accounting marks receipt blurry first -> approval is blocked until verified COMPLETE
        $this->actingAs($accountingUser)
            ->postJson(route('expenses.receipts.verify', $receiptId), [
                'verification_status' => ReceiptVerificationStatus::BLURRY_DAMAGED->value,
                'verification_note' => 'Foto tiket agak buram',
            ])
            ->assertOk()
            ->assertJsonPath('data.verification_status', ReceiptVerificationStatus::BLURRY_DAMAGED->value);

        $this->actingAs($accountingUser)
            ->postJson(route('expenses.approve', $claimId))
            ->assertStatus(422);

        // Employee uploads supplemental clear receipt and Accounting marks receipts COMPLETE
        $clearReceipt = UploadedFile::fake()->create('kuitansi-jelas.pdf', 120, 'application/pdf');
        $this->actingAs($employeeUser)
            ->postJson(route('expenses.receipts.upload', $claimId), [
                'receipts' => [$clearReceipt],
            ])
            ->assertOk();

        $claim = ExpenseClaim::query()->with('receipts')->findOrFail($claimId);
        foreach ($claim->receipts as $rcp) {
            $this->actingAs($accountingUser)
                ->postJson(route('expenses.receipts.verify', $rcp->id), [
                    'verification_status' => ReceiptVerificationStatus::COMPLETE->value,
                ])
                ->assertOk();
        }

        // 4. Accounting approves -> automatically creates UNPAID settlement
        $this->actingAs($accountingUser)
            ->postJson(route('expenses.approve', $claimId), ['note' => 'Kuitansi lengkap & valid'])
            ->assertOk()
            ->assertJsonPath('data.status', ExpenseClaimStatus::APPROVED->value);

        $settlement = Settlement::query()->where('expense_claim_id', $claimId)->firstOrFail();
        $this->assertSame(SettlementStatus::UNPAID, $settlement->status);
        $this->assertSame('500000.00', (string) $settlement->payable_amount);

        // 5. Accounting schedules bank transfer -> PROCESSING -> completes transfer -> SETTLED
        $disbResp = $this->actingAs($accountingUser)
            ->postJson(route('settlements.disburse', $settlement->id), [
                'disbursement_type' => DisbursementType::BANK_TRANSFER_SCHEDULED->value,
                'amount' => 500000,
                'scheduled_date' => '2026-11-25',
                'bank_name' => 'BCA',
                'bank_account_number' => '1234567890',
                'bank_account_holder' => $employeeEmp->full_name,
            ])
            ->assertCreated();

        $disbId = (int) $disbResp->json('data.id');
        $this->assertSame(SettlementStatus::PROCESSING, $settlement->fresh()->status);

        $this->actingAs($accountingUser)
            ->patchJson(route('settlements.disbursements.complete', $disbId), [
                'reference_no' => 'TRF-BCA-20261125-01',
            ])
            ->assertOk();

        $settlement->refresh();
        $this->assertSame(SettlementStatus::SETTLED, $settlement->status);
        $this->assertSame('500000.00', (string) $settlement->paid_amount);
        $this->assertNotNull($settlement->settled_at);

        // 6. Export Accounting CSV filtered by month and department
        $csvResp = $this->actingAs($accountingUser)
            ->get(route('settlements.export-csv', [
                'month' => '2026-11',
                'department_id' => $department->id,
                'expense_account' => '6200-PERJALANAN_DINAS',
            ]))
            ->assertOk();

        $csvContent = $csvResp->streamedContent();
        $this->assertStringContainsString($settlement->settlement_number, $csvContent);
        $this->assertStringContainsString('500000.00', $csvContent);
    }

    public function test_cash_advance_and_advance_settlement_overpayment_refund_and_underpayment_disbursement(): void
    {
        $accountingUser = User::factory()->create(['name' => 'Accounting']);
        $accountingUser->assignRole(RoleName::ACCOUNTING->value);

        $employeeUser = User::factory()->create(['name' => 'Rina Staff']);
        $employeeUser->assignRole(RoleName::EMPLOYEE->value);
        // No direct manager -> goes directly to PENDING_ACCOUNTING
        Employee::factory()->create([
            'user_id' => $employeeUser->id,
            'manager_id' => null,
        ]);

        // 1. Submit Cash Advance Rp 1.000.000
        $advResp = $this->actingAs($employeeUser)
            ->postJson(route('expenses.store'), [
                'claim_type' => ExpenseClaimType::CASH_ADVANCE->value,
                'category' => 'SUPPLIES',
                'expense_account' => '6500-PERLENGKAPAN_KANTOR',
                'title' => 'Uang Muka Pembelian Material Event',
                'claim_date' => '2026-11-10',
                'cash_advance_amount' => 1000000,
            ])
            ->assertCreated();

        $advanceId = (int) $advResp->json('data.id');
        $this->assertSame(ExpenseClaimStatus::PENDING_ACCOUNTING->value, $advResp->json('data.status'));

        $this->actingAs($accountingUser)
            ->postJson(route('expenses.approve', $advanceId))
            ->assertOk();

        $advSettlement = Settlement::query()->where('expense_claim_id', $advanceId)->firstOrFail();
        $this->actingAs($accountingUser)
            ->postJson(route('settlements.disburse', $advSettlement->id), [
                'disbursement_type' => DisbursementType::CASH_PAYMENT->value,
                'amount' => 1000000,
            ])
            ->assertCreated();
        $this->assertSame(SettlementStatus::SETTLED, $advSettlement->fresh()->status);

        // 2. Submit Advance Settlement where Actual (800.000) < Cash Advance (1.000.000) => difference -200.000 (Refund needed)
        $stlOverResp = $this->actingAs($employeeUser)
            ->postJson(route('expenses.store'), [
                'claim_type' => ExpenseClaimType::ADVANCE_SETTLEMENT->value,
                'related_advance_id' => $advanceId,
                'category' => 'SUPPLIES',
                'expense_account' => '6500-PERLENGKAPAN_KANTOR',
                'title' => 'LPJ Uang Muka Material Event',
                'claim_date' => '2026-11-12',
                'items' => [
                    ['description' => 'Banner & Spanduk', 'quantity' => 1, 'unit_price' => 800000],
                ],
            ])
            ->assertCreated();

        $stlOverId = (int) $stlOverResp->json('data.id');
        $this->assertSame('-200000.00', $stlOverResp->json('data.difference_amount'));

        $this->actingAs($accountingUser)
            ->postJson(route('expenses.approve', $stlOverId))
            ->assertOk();

        $refundSettlement = Settlement::query()->where('expense_claim_id', $stlOverId)->firstOrFail();
        $this->assertSame(SettlementStatus::DIFFERENCE, $refundSettlement->status);

        // Record Advance Refund Rp 200.000 -> SETTLED
        $this->actingAs($accountingUser)
            ->postJson(route('settlements.disburse', $refundSettlement->id), [
                'disbursement_type' => DisbursementType::ADVANCE_REFUND->value,
                'amount' => 200000,
                'reference_no' => 'RFD-KAS-01',
            ])
            ->assertCreated();

        $refundSettlement->refresh();
        $this->assertSame(SettlementStatus::SETTLED, $refundSettlement->status);
        $this->assertSame('200000.00', (string) $refundSettlement->refunded_amount);

        // 3. Submit Advance Settlement where Actual (1.250.000) > Cash Advance (1.000.000) => difference +250.000 (Company pays difference)
        $stlUnderResp = $this->actingAs($employeeUser)
            ->postJson(route('expenses.store'), [
                'claim_type' => ExpenseClaimType::ADVANCE_SETTLEMENT->value,
                'related_advance_id' => $advanceId,
                'category' => 'SUPPLIES',
                'expense_account' => '6500-PERLENGKAPAN_KANTOR',
                'title' => 'LPJ Uang Muka Tambahan',
                'claim_date' => '2026-11-14',
                'actual_amount' => 1250000,
            ])
            ->assertCreated();

        $stlUnderId = (int) $stlUnderResp->json('data.id');
        $this->assertSame('250000.00', $stlUnderResp->json('data.difference_amount'));

        $this->actingAs($accountingUser)
            ->postJson(route('expenses.approve', $stlUnderId))
            ->assertOk();

        $payDiffSettlement = Settlement::query()->where('expense_claim_id', $stlUnderId)->firstOrFail();
        $this->assertSame(SettlementStatus::DIFFERENCE, $payDiffSettlement->status);
        $this->assertSame('250000.00', (string) $payDiffSettlement->payable_amount);

        $this->actingAs($accountingUser)
            ->postJson(route('settlements.disburse', $payDiffSettlement->id), [
                'disbursement_type' => DisbursementType::BANK_TRANSFER_COMPLETED->value,
                'amount' => 250000,
            ])
            ->assertCreated();

        $this->assertSame(SettlementStatus::SETTLED, $payDiffSettlement->fresh()->status);
    }

    public function test_return_resubmit_additional_receipt_and_cancel_workflow(): void
    {
        $accountingUser = User::factory()->create(['name' => 'Accounting']);
        $accountingUser->assignRole(RoleName::ACCOUNTING->value);

        $employeeUser = User::factory()->create(['name' => 'Dina Staff']);
        $employeeUser->assignRole(RoleName::EMPLOYEE->value);
        Employee::factory()->create([
            'user_id' => $employeeUser->id,
            'manager_id' => null,
        ]);

        // Submit ADDITIONAL_RECEIPT claim
        $resp = $this->actingAs($employeeUser)
            ->postJson(route('expenses.store'), [
                'claim_type' => ExpenseClaimType::ADDITIONAL_RECEIPT->value,
                'category' => 'MEALS',
                'expense_account' => '6400-KONSUMSI_RAPAT',
                'title' => 'Kuitansi Tambahan Rapat Klien',
                'claim_date' => '2026-11-16',
                'actual_amount' => 150000,
            ])
            ->assertCreated();

        $claimId = (int) $resp->json('data.id');

        // Accounting returns claim for revision
        $this->actingAs($accountingUser)
            ->postJson(route('expenses.return', $claimId), [
                'reason' => 'Mohon sesuaikan nominal kuitansi menjadi Rp 180.000',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', ExpenseClaimStatus::RETURNED->value)
            ->assertJsonPath('data.revision_count', 1);

        // Employee resubmits with updated amount and receipt
        $this->actingAs($employeeUser)
            ->postJson(route('expenses.resubmit', $claimId), [
                'actual_amount' => 180000,
                'resubmit_note' => 'Sudah diperbaiki sesuai struk',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', ExpenseClaimStatus::PENDING_ACCOUNTING->value)
            ->assertJsonPath('data.actual_amount', '180000.00');

        // Another claim -> Employee cancels own claim
        $cancelResp = $this->actingAs($employeeUser)
            ->postJson(route('expenses.store'), [
                'claim_type' => ExpenseClaimType::REIMBURSEMENT->value,
                'category' => 'OTHER',
                'title' => 'Salah Input Klaim',
                'claim_date' => '2026-11-17',
                'actual_amount' => 50000,
            ])
            ->assertCreated();

        $this->actingAs($employeeUser)
            ->postJson(route('expenses.cancel', (int) $cancelResp->json('data.id')))
            ->assertOk()
            ->assertJsonPath('data.status', ExpenseClaimStatus::CANCELLED->value);

        $this->assertSame(0, PaymentDisbursement::query()->count());
    }
}
