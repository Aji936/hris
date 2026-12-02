<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\CoreHR\Models\Department;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\CoreHR\Models\Position;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class OrganizationMasterSeeder extends Seeder
{
    /**
     * Canonical 9 company departments.
     *
     * @var list<array{code: string, name: string, legacy_codes: list<string>, description: string}>
     */
    public const DEPARTMENTS = [
        [
            'code' => 'ENG',
            'name' => 'Engineering (ENG)',
            'legacy_codes' => ['ENG'],
            'description' => 'Rekayasa proses, pengembangan produk, dan dukungan teknik.',
        ],
        [
            'code' => 'ACCT-FIN',
            'name' => 'ACCT & FIN',
            'legacy_codes' => ['FIN', 'ACCT_FIN'],
            'description' => 'Akuntansi, keuangan, perpajakan, dan penggajian.',
        ],
        [
            'code' => 'HRD',
            'name' => 'Human Resource (HRD)',
            'legacy_codes' => ['HR', 'HRD'],
            'description' => 'Pengelolaan SDM, rekrutmen, pelatihan, dan hubungan industrial.',
        ],
        [
            'code' => 'GA-IT',
            'name' => 'GA/IT',
            'legacy_codes' => ['OPS', 'GA_IT', 'GAIT'],
            'description' => 'General Affairs, fasilitas umum, infrastruktur IT, dan jaringan.',
        ],
        [
            'code' => 'INJ',
            'name' => 'Injection (INJ)',
            'legacy_codes' => ['INJ'],
            'description' => 'Departemen produksi molding dan mesin injeksi.',
        ],
        [
            'code' => 'ASSY',
            'name' => 'Assembly (ASSY)',
            'legacy_codes' => ['ASSY'],
            'description' => 'Departemen perakitan komponen dan finishing.',
        ],
        [
            'code' => 'TOOLING',
            'name' => 'Tooling',
            'legacy_codes' => ['TOOL', 'TOOLING'],
            'description' => 'Pembuatan, perawatan, dan perbaikan mold serta dies.',
        ],
        [
            'code' => 'QA-QC',
            'name' => 'QA-QC',
            'legacy_codes' => ['QA_QC', 'QAQC', 'QA'],
            'description' => 'Quality Assurance dan Quality Control inspeksi produk.',
        ],
        [
            'code' => 'ISO',
            'name' => 'ISO',
            'legacy_codes' => ['ISO'],
            'description' => 'Sistem manajemen mutu, audit internal, dan kepatuhan standar ISO.',
        ],
    ];

    /**
     * Canonical 6 position levels.
     *
     * @var list<array{code: string, title: string, level: string, min: string, max: string}>
     */
    public const POSITIONS = [
        [
            'code' => 'POS-MGR',
            'title' => 'Manager',
            'level' => 'M1',
            'min' => '18000000.00',
            'max' => '35000000.00',
        ],
        [
            'code' => 'POS-AM',
            'title' => 'Assistant Manager',
            'level' => 'M2',
            'min' => '14000000.00',
            'max' => '24000000.00',
        ],
        [
            'code' => 'POS-SPV',
            'title' => 'Supervisor',
            'level' => 'S3',
            'min' => '10000000.00',
            'max' => '17000000.00',
        ],
        [
            'code' => 'POS-LDR',
            'title' => 'Leader',
            'level' => 'S2',
            'min' => '7500000.00',
            'max' => '12000000.00',
        ],
        [
            'code' => 'POS-SLDR',
            'title' => 'Sub Leader',
            'level' => 'S1',
            'min' => '6000000.00',
            'max' => '9500000.00',
        ],
        [
            'code' => 'POS-OPR',
            'title' => 'Operator',
            'level' => 'OP',
            'min' => '4800000.00',
            'max' => '7500000.00',
        ],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            /** @var array<string, Department> $syncedDepartments */
            $syncedDepartments = [];

            foreach (self::DEPARTMENTS as $spec) {
                $dept = Department::withTrashed()
                    ->where('code', $spec['code'])
                    ->orWhereIn('code', $spec['legacy_codes'])
                    ->orWhere('name', $spec['name'])
                    ->orderBy('id')
                    ->first();

                if ($dept !== null) {
                    if ($dept->trashed()) {
                        $dept->restore();
                    }
                    $dept->forceFill([
                        'parent_id' => null,
                        'code' => $spec['code'],
                        'name' => $spec['name'],
                        'description' => $spec['description'],
                        'is_active' => true,
                    ])->save();
                } else {
                    $dept = Department::query()->create([
                        'parent_id' => null,
                        'code' => $spec['code'],
                        'name' => $spec['name'],
                        'description' => $spec['description'],
                        'is_active' => true,
                    ]);
                }

                $syncedDepartments[$spec['code']] = $dept;
            }

            $canonicalDeptIds = collect($syncedDepartments)->pluck('id')->all();
            $fallbackDeptId = $syncedDepartments['GA-IT']->id;

            // Archive any extra legacy departments not in the canonical 9 after reassigning FKs
            $extraDepts = Department::query()
                ->whereNotIn('id', $canonicalDeptIds)
                ->get();

            foreach ($extraDepts as $extraDept) {
                Employee::withTrashed()
                    ->where('department_id', $extraDept->id)
                    ->update(['department_id' => $fallbackDeptId]);

                DB::table('expense_claims')
                    ->where('department_id', $extraDept->id)
                    ->update(['department_id' => $fallbackDeptId]);

                DB::table('approval_routes')
                    ->where('department_id', $extraDept->id)
                    ->update(['department_id' => $fallbackDeptId]);

                $extraDept->update(['is_active' => false]);
                $extraDept->delete();
            }

            /** @var array<string, Position> $syncedPositions */
            $syncedPositions = [];

            foreach (self::POSITIONS as $spec) {
                $pos = Position::withTrashed()
                    ->where('code', $spec['code'])
                    ->orWhere('title', $spec['title'])
                    ->orderBy('id')
                    ->first();

                if ($pos !== null) {
                    if ($pos->trashed()) {
                        $pos->restore();
                    }
                    $pos->forceFill([
                        'department_id' => null,
                        'code' => $spec['code'],
                        'title' => $spec['title'],
                        'level' => $spec['level'],
                        'description' => "Tingkatan jabatan standar {$spec['title']}.",
                        'base_salary_min' => $spec['min'],
                        'base_salary_max' => $spec['max'],
                        'is_active' => true,
                    ])->save();
                } else {
                    $pos = Position::query()->create([
                        'department_id' => null,
                        'code' => $spec['code'],
                        'title' => $spec['title'],
                        'level' => $spec['level'],
                        'description' => "Tingkatan jabatan standar {$spec['title']}.",
                        'base_salary_min' => $spec['min'],
                        'base_salary_max' => $spec['max'],
                        'is_active' => true,
                    ]);
                }

                $syncedPositions[$spec['code']] = $pos;
            }

            $canonicalPosIds = collect($syncedPositions)->pluck('id')->all();
            $extraPositions = Position::query()
                ->whereNotIn('id', $canonicalPosIds)
                ->get();

            foreach ($extraPositions as $extraPos) {
                $titleLower = mb_strtolower((string) $extraPos->title);
                $mappedCode = match (true) {
                    str_contains($titleLower, 'assistant manager') => 'POS-AM',
                    str_contains($titleLower, 'manager') => 'POS-MGR',
                    str_contains($titleLower, 'supervisor') || str_contains($titleLower, 'senior') || str_contains($titleLower, 'accountant') => 'POS-SPV',
                    str_contains($titleLower, 'sub leader') => 'POS-SLDR',
                    str_contains($titleLower, 'leader') || str_contains($titleLower, 'specialist') || str_contains($titleLower, 'qa') || str_contains($titleLower, 'partner') => 'POS-LDR',
                    default => 'POS-OPR',
                };

                Employee::withTrashed()
                    ->where('position_id', $extraPos->id)
                    ->update(['position_id' => $syncedPositions[$mappedCode]->id]);

                $extraPos->update(['is_active' => false]);
                $extraPos->delete();
            }

            // Ensure existing employees sync fingerprint_pin = employee_code (NIK)
            DB::table('employees')
                ->whereNull('deleted_at')
                ->where(function ($query): void {
                    $query->whereNull('fingerprint_pin')
                        ->orWhereColumn('fingerprint_pin', '!=', 'employee_code');
                })
                ->update([
                    'fingerprint_pin' => DB::raw('employee_code'),
                ]);
        });
    }
}
