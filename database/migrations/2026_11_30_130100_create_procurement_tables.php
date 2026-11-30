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
        Schema::create('purchase_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('request_number', 40)->unique();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('related_request_id')->nullable()->constrained('purchase_requests')->nullOnDelete();
            $table->string('request_type', 40)->index();
            $table->string('budget_category', 60)->default('OPEX_OPERATIONAL')->index();
            $table->string('title', 180);
            $table->text('justification')->nullable();
            $table->date('request_date')->index();
            $table->date('needed_by_date')->nullable();
            $table->decimal('estimated_total', 15, 2)->default(0);
            $table->string('status', 40)->default('SUBMITTED')->index();
            $table->string('attachment_path', 255)->nullable();
            $table->string('attachment_original_name', 255)->nullable();
            $table->foreignId('manager_approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('manager_approved_at')->nullable();
            $table->foreignId('purchasing_approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('purchasing_approved_at')->nullable();
            $table->text('returned_reason')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->unsignedInteger('revision_count')->default(0);
            $table->json('status_timeline')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            AuditColumns::apply($table);
        });

        Schema::create('purchase_request_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_request_id')->constrained('purchase_requests')->cascadeOnDelete();
            $table->string('item_code', 60)->nullable();
            $table->string('item_name', 180);
            $table->string('specification', 255)->nullable();
            $table->string('unit', 30)->default('unit');
            $table->decimal('quantity', 10, 2)->default(1);
            $table->decimal('estimated_unit_price', 15, 2)->default(0);
            $table->decimal('estimated_subtotal', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('purchase_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('po_number', 40)->unique();
            $table->foreignId('purchase_request_id')->constrained('purchase_requests')->cascadeOnDelete();
            $table->string('supplier_name', 180);
            $table->string('supplier_contact', 120)->nullable();
            $table->string('supplier_address', 255)->nullable();
            $table->date('po_date')->index();
            $table->date('expected_delivery_date')->nullable();
            $table->string('status', 40)->default('ISSUED')->index();
            $table->decimal('total_amount', 15, 2)->default(0);
            $table->string('payment_terms', 120)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            AuditColumns::apply($table);
        });

        Schema::create('purchase_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->string('delivery_number', 40)->unique();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->foreignId('purchase_request_id')->constrained('purchase_requests')->cascadeOnDelete();
            $table->string('courier_name', 150)->nullable();
            $table->string('tracking_number', 120)->nullable();
            $table->date('shipped_date')->index();
            $table->date('estimated_arrival_date')->nullable();
            $table->string('status', 40)->default('DISPATCHED')->index();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            AuditColumns::apply($table);
        });

        Schema::create('purchase_receipts', function (Blueprint $table): void {
            $table->id();
            $table->string('receipt_number', 40)->unique();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->foreignId('purchase_request_id')->constrained('purchase_requests')->cascadeOnDelete();
            $table->foreignId('purchase_delivery_id')->nullable()->constrained('purchase_deliveries')->nullOnDelete();
            $table->date('received_date')->index();
            $table->string('condition_status', 40)->default('COMPLETE_GOOD')->index();
            $table->decimal('received_qty_total', 10, 2)->default(0);
            $table->decimal('shortage_qty', 10, 2)->default(0);
            $table->decimal('damaged_qty', 10, 2)->default(0);
            $table->text('discrepancy_notes')->nullable();
            $table->string('attachment_path', 255)->nullable();
            $table->string('attachment_original_name', 255)->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('verified_by_purchasing_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            AuditColumns::apply($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_receipts');
        Schema::dropIfExists('purchase_deliveries');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('purchase_request_items');
        Schema::dropIfExists('purchase_requests');
    }
};
