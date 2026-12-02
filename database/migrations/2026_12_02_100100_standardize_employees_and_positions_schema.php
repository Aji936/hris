<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('positions', function (Blueprint $table): void {
            $table->foreignId('department_id')->nullable()->change();
        });

        Schema::table('employees', function (Blueprint $table): void {
            if (! Schema::hasColumn('employees', 'bpjs_kesehatan')) {
                $table->string('bpjs_kesehatan', 50)->nullable()->after('tax_id_number');
            }
            if (! Schema::hasColumn('employees', 'bpjs_ketenagakerjaan')) {
                $table->string('bpjs_ketenagakerjaan', 50)->nullable()->after('bpjs_kesehatan');
            }
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $dropCols = [];
            if (Schema::hasColumn('employees', 'bpjs_kesehatan')) {
                $dropCols[] = 'bpjs_kesehatan';
            }
            if (Schema::hasColumn('employees', 'bpjs_ketenagakerjaan')) {
                $dropCols[] = 'bpjs_ketenagakerjaan';
            }
            if ($dropCols !== []) {
                $table->dropColumn($dropCols);
            }
        });
    }
};
