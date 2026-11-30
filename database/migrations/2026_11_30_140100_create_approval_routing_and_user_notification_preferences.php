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
        Schema::create('approval_routes', function (Blueprint $table): void {
            $table->id();
            $table->string('module_key', 50)->index();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->string('route_name', 150);
            $table->string('tier_1_role', 60)->default('Manager');
            $table->string('tier_2_role', 60)->default('HR Admin');
            $table->string('tier_3_role', 60)->nullable();
            $table->boolean('require_direct_manager')->default(true);
            $table->unsignedInteger('auto_escalate_hours')->nullable()->default(48);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            AuditColumns::apply($table);

            $table->unique(['module_key', 'department_id'], 'approval_routes_module_dept_unique');
        });

        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'notification_preferences')) {
                $table->json('notification_preferences')->nullable()->after('remember_token');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_routes');

        if (Schema::hasColumn('users', 'notification_preferences')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('notification_preferences');
            });
        }
    }
};
