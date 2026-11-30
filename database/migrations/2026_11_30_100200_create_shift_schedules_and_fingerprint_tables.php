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
        Schema::create('shift_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('work_pattern_id')->constrained('work_patterns')->restrictOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained('shifts')->nullOnDelete();
            $table->date('schedule_date')->index();
            $table->boolean('is_off_day')->default(false)->index();
            $table->boolean('is_holiday_override')->default(false);
            $table->string('source', 30)->default('AUTO_ROTATION'); // AUTO_ROTATION, MANUAL, SHIFT_SWAP, CALENDAR_OVERRIDE
            $table->string('notes', 500)->nullable();
            AuditColumns::apply($table);

            $table->unique(['employee_id', 'schedule_date']);
        });

        Schema::create('fingerprint_devices', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 150);
            $table->string('location', 150);
            $table->string('ip_address', 45)->nullable();
            $table->unsignedSmallInteger('port')->default(4370);
            $table->string('serial_number', 100)->nullable();
            $table->string('connection_status', 30)->default('ONLINE')->index(); // ONLINE, OFFLINE, MAINTENANCE
            $table->timestamp('last_synced_at')->nullable();
            $table->boolean('is_active')->default(true)->index();
            AuditColumns::apply($table);
        });

        Schema::create('attendance_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('fingerprint_device_id')->nullable()->constrained('fingerprint_devices')->nullOnDelete();
            $table->string('punch_type', 20)->index(); // CLOCK_IN, CLOCK_OUT, BREAK_START, BREAK_END
            $table->timestamp('punched_at')->index();
            $table->string('source', 30)->default('FINGERPRINT'); // FINGERPRINT, MANUAL, MOBILE
            $table->string('device_pin', 50)->nullable();
            $table->boolean('is_abnormal')->default(false)->index();
            $table->string('abnormal_reason', 255)->nullable();
            $table->json('raw_payload')->nullable();
            AuditColumns::apply($table);

            $table->index(['employee_id', 'punched_at']);
        });

        Schema::create('attendance_monthly_closings', function (Blueprint $table): void {
            $table->id();
            $table->string('period', 7)->unique(); // YYYY-MM
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 20)->default('OPEN')->index(); // OPEN, CLOSED
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedInteger('total_employees')->default(0);
            $table->unsignedInteger('total_work_minutes')->default(0);
            $table->unsignedInteger('total_overtime_minutes')->default(0);
            $table->unsignedInteger('total_late_night_overtime_minutes')->default(0);
            $table->text('notes')->nullable();
            AuditColumns::apply($table);
        });

        Schema::table('attendances', function (Blueprint $table): void {
            $table->foreignId('work_pattern_id')->nullable()->after('shift_id')->constrained('work_patterns')->nullOnDelete();
            $table->timestamp('break_start_at')->nullable()->after('clock_out');
            $table->timestamp('break_end_at')->nullable()->after('break_start_at');
            $table->unsignedInteger('overtime_minutes')->default(0)->after('work_duration_minutes');
            $table->unsignedInteger('late_night_overtime_minutes')->default(0)->after('overtime_minutes');
            $table->boolean('is_abnormal')->default(false)->after('status')->index();
            $table->string('abnormal_reason', 255)->nullable()->after('is_abnormal');
            $table->string('source', 30)->default('MOBILE')->after('abnormal_reason');
            $table->boolean('is_confirmed_by_employee')->default(false)->after('source');
            $table->timestamp('confirmed_at')->nullable()->after('is_confirmed_by_employee');
            $table->boolean('is_locked')->default(false)->after('confirmed_at')->index();
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('work_pattern_id');
            $table->dropColumn([
                'break_start_at',
                'break_end_at',
                'overtime_minutes',
                'late_night_overtime_minutes',
                'is_abnormal',
                'abnormal_reason',
                'source',
                'is_confirmed_by_employee',
                'confirmed_at',
                'is_locked',
            ]);
        });

        Schema::dropIfExists('attendance_monthly_closings');
        Schema::dropIfExists('attendance_logs');
        Schema::dropIfExists('fingerprint_devices');
        Schema::dropIfExists('shift_schedules');
    }
};
