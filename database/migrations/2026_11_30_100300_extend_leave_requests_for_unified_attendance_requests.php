<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->decimal('total_days', 6, 2)->change();
            $table->decimal('previous_leave_balance', 6, 2)->nullable()->change();
            $table->decimal('current_leave_taken', 6, 2)->nullable()->change();
            $table->decimal('remaining_leave_balance', 6, 2)->nullable()->change();

            $table->string('leave_duration_unit', 20)->default('FULL_DAY')->after('total_days');
            $table->decimal('requested_hours', 5, 2)->nullable()->after('leave_duration_unit');

            // Overtime Request fields (Pre / Post application)
            $table->string('overtime_mode', 30)->nullable()->after('requested_hours');
            $table->unsignedInteger('overtime_minutes')->nullable()->after('overtime_mode');
            $table->unsignedInteger('late_night_overtime_minutes')->nullable()->after('overtime_minutes');

            // Timestamp Correction Request fields
            $table->string('correction_punch_type', 20)->nullable()->after('late_night_overtime_minutes');
            $table->timestamp('original_timestamp')->nullable()->after('correction_punch_type');
            $table->timestamp('corrected_timestamp')->nullable()->after('original_timestamp');

            // Shift Change / Swap Request fields
            $table->foreignId('original_work_pattern_id')->nullable()->after('corrected_timestamp')->constrained('work_patterns')->nullOnDelete();
            $table->foreignId('requested_work_pattern_id')->nullable()->after('original_work_pattern_id')->constrained('work_patterns')->nullOnDelete();
            $table->foreignId('target_employee_id')->nullable()->after('requested_work_pattern_id')->constrained('employees')->nullOnDelete();
            $table->boolean('is_special_event_day')->default(false)->after('target_employee_id');

            // Return / Send Back & Cancellation tracking
            $table->text('return_reason')->nullable()->after('hrd_other_notes');
            $table->foreignId('returned_by')->nullable()->after('return_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('returned_at')->nullable()->after('returned_by');
            $table->foreignId('cancelled_by')->nullable()->after('returned_at')->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable()->after('cancelled_by');
        });

        Schema::table('leave_balances', function (Blueprint $table): void {
            $table->decimal('total_quota', 6, 2)->default(0)->change();
            $table->decimal('used_quota', 6, 2)->default(0)->change();
            $table->decimal('pending_quota', 6, 2)->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('original_work_pattern_id');
            $table->dropConstrainedForeignId('requested_work_pattern_id');
            $table->dropConstrainedForeignId('target_employee_id');
            $table->dropConstrainedForeignId('returned_by');
            $table->dropConstrainedForeignId('cancelled_by');

            $table->dropColumn([
                'leave_duration_unit',
                'requested_hours',
                'overtime_mode',
                'overtime_minutes',
                'late_night_overtime_minutes',
                'correction_punch_type',
                'original_timestamp',
                'corrected_timestamp',
                'is_special_event_day',
                'return_reason',
                'returned_at',
                'cancelled_at',
            ]);
        });
    }
};
