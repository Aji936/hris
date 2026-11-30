<?php

declare(strict_types=1);

use App\Shared\Database\AuditColumns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_claims', function (Blueprint $table): void {
            $table->id();
            $table->string('claim_number', 40)->unique();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('related_advance_id')->nullable()->constrained('expense_claims')->nullOnDelete();
            $table->string('claim_type', 40)->index();
            $table->string('category', 60)->index();
            $table->string('expense_account', 60)->default('6100-OPERASIONAL')->index();
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->date('claim_date')->index();
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->string('destination', 150)->nullable();
            $table->string('currency', 10)->default('IDR');
            $table->decimal('cash_advance_amount', 15, 2)->default(0);
            $table->decimal('actual_amount', 15, 2)->default(0);
            $table->decimal('difference_amount', 15, 2)->default(0);
            $table->string('status', 40)->default('PENDING_MANAGER')->index();
            $table->string('receipt_status', 40)->default('PENDING')->index();
            $table->unsignedInteger('revision_count')->default(0);
            $table->json('revision_history')->nullable();
            $table->foreignId('manager_approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('manager_approved_at')->nullable();
            $table->foreignId('accounting_approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accounting_approved_at')->nullable();
            $table->text('returned_reason')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('accounting_notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            AuditColumns::apply($table);
        });

        Schema::create('expense_claim_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('expense_claim_id')->constrained('expense_claims')->cascadeOnDelete();
            $table->date('item_date');
            $table->string('category', 60);
            $table->string('expense_account', 60)->default('6100-OPERASIONAL');
            $table->string('description', 200);
            $table->decimal('quantity', 10, 2)->default(1);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('amount', 15, 2)->default(0);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('expense_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('expense_claim_id')->constrained('expense_claims')->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('receipt_number', 60)->nullable();
            $table->date('receipt_date')->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            $table->string('file_path', 255);
            $table->string('original_name', 255);
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('verification_status', 40)->default('PENDING')->index();
            $table->text('verification_note')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('settlements', function (Blueprint $table): void {
            $table->id();
            $table->string('settlement_number', 40)->unique();
            $table->foreignId('expense_claim_id')->unique()->constrained('expense_claims')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('status', 30)->default('UNPAID')->index();
            $table->decimal('cash_advance_amount', 15, 2)->default(0);
            $table->decimal('actual_expense_amount', 15, 2)->default(0);
            $table->decimal('difference_amount', 15, 2)->default(0);
            $table->decimal('payable_amount', 15, 2)->default(0);
            $table->decimal('paid_amount', 15, 2)->default(0);
            $table->decimal('refunded_amount', 15, 2)->default(0);
            $table->string('last_payment_method', 50)->nullable();
            $table->text('accounting_notes')->nullable();
            $table->timestamp('settled_at')->nullable();
            AuditColumns::apply($table);
        });

        Schema::create('payment_disbursements', function (Blueprint $table): void {
            $table->id();
            $table->string('disbursement_number', 40)->unique();
            $table->foreignId('settlement_id')->constrained('settlements')->cascadeOnDelete();
            $table->string('disbursement_type', 50)->index();
            $table->string('status', 30)->default('SCHEDULED')->index();
            $table->decimal('amount', 15, 2)->default(0);
            $table->date('scheduled_date')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->string('bank_account_number', 80)->nullable();
            $table->string('bank_account_holder', 150)->nullable();
            $table->string('reference_no', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
            AuditColumns::apply($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_disbursements');
        Schema::dropIfExists('settlements');
        Schema::dropIfExists('expense_receipts');
        Schema::dropIfExists('expense_claim_items');
        Schema::dropIfExists('expense_claims');
    }
};
