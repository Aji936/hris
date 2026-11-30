<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $hasUniquePin = collect(DB::select("SHOW INDEX FROM employees WHERE Column_name = 'fingerprint_pin'"))
            ->contains(static fn ($idx): bool => (int) ($idx->Non_unique ?? 1) === 0);

        if (! $hasUniquePin) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->unique('fingerprint_pin', 'employees_fingerprint_pin_unique');
            });
        }

        Schema::table('fingerprint_devices', function (Blueprint $table): void {
            if (! Schema::hasColumn('fingerprint_devices', 'comm_key')) {
                $table->unsignedInteger('comm_key')->default(0)->after('port');
            }
            if (! Schema::hasColumn('fingerprint_devices', 'protocol')) {
                $table->string('protocol', 30)->default('ZK_TCP')->after('comm_key')->index();
            }
            if (! Schema::hasColumn('fingerprint_devices', 'last_status')) {
                $table->text('last_status')->nullable()->after('last_synced_at');
            }
        });

        Schema::create('attendance_raw_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_id')->nullable()->constrained('fingerprint_devices')->nullOnDelete();
            $table->string('fingerprint_pin', 50)->index();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('scanned_at')->index();
            $table->unsignedSmallInteger('verify_mode')->default(1);
            $table->unsignedSmallInteger('in_out_mode')->default(0);
            $table->boolean('is_processed')->default(false)->index();
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['fingerprint_pin', 'scanned_at'], 'attendance_raw_logs_pin_scanned_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_raw_logs');

        Schema::table('fingerprint_devices', function (Blueprint $table): void {
            $drops = [];
            foreach (['comm_key', 'protocol', 'last_status'] as $col) {
                if (Schema::hasColumn('fingerprint_devices', $col)) {
                    $drops[] = $col;
                }
            }
            if ($drops !== []) {
                $table->dropColumn($drops);
            }
        });

        $hasUniquePin = collect(DB::select("SHOW INDEX FROM employees WHERE Key_name = 'employees_fingerprint_pin_unique'"))->isNotEmpty();
        if ($hasUniquePin) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->dropUnique('employees_fingerprint_pin_unique');
            });
        }
    }
};
