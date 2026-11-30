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
        Schema::create('work_patterns', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('category', 20)->default('NON_SHIFT')->index(); // NON_SHIFT, SHIFT
            $table->foreignId('shift_id')->nullable()->constrained('shifts')->nullOnDelete();
            $table->boolean('is_overnight')->default(false);
            $table->time('start_time');
            $table->time('end_time');
            $table->time('break_start_time')->nullable();
            $table->time('break_end_time')->nullable();
            $table->time('friday_start_time')->nullable();
            $table->time('friday_end_time')->nullable();
            $table->time('friday_break_start_time')->nullable();
            $table->time('friday_break_end_time')->nullable();
            $table->unsignedInteger('late_grace_period_minutes')->default(0);
            $table->unsignedTinyInteger('rotation_order')->nullable();
            $table->boolean('is_active')->default(true)->index();
            AuditColumns::apply($table);
        });

        Schema::create('annual_calendars', function (Blueprint $table): void {
            $table->id();
            $table->date('calendar_date')->unique();
            $table->unsignedSmallInteger('year')->index();
            $table->string('day_type', 40)->index(); // NATIONAL_HOLIDAY, JOINT_LEAVE, COMPANY_HOLIDAY, SPECIAL_WORKING_DAY
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->boolean('is_working_day')->default(false)->index();
            $table->boolean('is_paid')->default(true);
            AuditColumns::apply($table);
        });

        Schema::create('calendar_change_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('annual_calendar_id')->nullable()->constrained('annual_calendars')->nullOnDelete();
            $table->date('calendar_date')->index();
            $table->string('action', 30); // CREATED, UPDATED, DELETED
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->string('work_category', 20)->default('NON_SHIFT')->after('shift_id')->index();
            $table->foreignId('work_pattern_id')->nullable()->after('work_category')->constrained('work_patterns')->nullOnDelete();
            $table->string('fingerprint_pin', 50)->nullable()->after('employee_code')->index();
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('work_pattern_id');
            $table->dropColumn(['work_category', 'fingerprint_pin']);
        });

        Schema::dropIfExists('calendar_change_logs');
        Schema::dropIfExists('annual_calendars');
        Schema::dropIfExists('work_patterns');
    }
};
