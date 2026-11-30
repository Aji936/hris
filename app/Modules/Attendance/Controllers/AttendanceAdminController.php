<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Attendance\Enums\AttendancePunchType;
use App\Modules\Attendance\Models\AttendanceLog;
use App\Modules\Attendance\Models\AttendanceMonthlyClosing;
use App\Modules\Attendance\Models\FingerprintDevice;
use App\Modules\Attendance\Services\AttendanceAdminService;
use App\Modules\Attendance\Services\FingerprintLogImportService;
use App\Modules\CoreHR\Enums\EmploymentStatus;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\RBAC\Enums\PermissionName;
use App\Modules\RBAC\Enums\RoleName;
use App\Shared\Exceptions\DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response as ResponseFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceAdminController extends Controller
{
    public function __construct(
        private readonly AttendanceAdminService $attendanceAdminService,
        private readonly FingerprintLogImportService $fingerprintLogImportService,
    ) {}

    public function index(Request $request): JsonResponse|InertiaResponse
    {
        abort_unless($this->canAccessAdmin($request), 403);

        $filters = $request->only(['date', 'employee_id', 'filter']);
        $overview = $this->attendanceAdminService->getAdminOverview($filters);

        $devices = FingerprintDevice::query()
            ->orderBy('code')
            ->get();

        $recentLogs = AttendanceLog::query()
            ->with(['employee:id,employee_code,full_name', 'device:id,code,name,location'])
            ->orderByDesc('punched_at')
            ->limit(50)
            ->get()
            ->map(static fn (AttendanceLog $log): array => [
                'id' => $log->id,
                'employee_code' => $log->employee?->employee_code ?? '-',
                'employee_name' => $log->employee?->full_name ?? '-',
                'device_name' => $log->device?->name ?? 'Manual / Mobile',
                'punch_type' => $log->punch_type->value,
                'punch_type_label' => $log->punch_type->label(),
                'punched_at' => $log->punched_at->format('Y-m-d H:i:s'),
                'source' => $log->source,
                'is_abnormal' => (bool) $log->is_abnormal,
                'abnormal_reason' => $log->abnormal_reason,
            ])
            ->values()
            ->all();

        $closings = AttendanceMonthlyClosing::query()
            ->with('closer:id,name')
            ->orderByDesc('period')
            ->limit(12)
            ->get()
            ->map(static fn (AttendanceMonthlyClosing $c): array => [
                'id' => $c->id,
                'period' => $c->period,
                'start_date' => $c->start_date->toDateString(),
                'end_date' => $c->end_date->toDateString(),
                'status' => $c->status,
                'closed_by_name' => $c->closer?->name ?? '-',
                'closed_at' => $c->closed_at?->format('Y-m-d H:i'),
                'total_employees' => $c->total_employees,
                'total_work_hours' => round($c->total_work_minutes / 60, 2),
                'total_overtime_hours' => round($c->total_overtime_minutes / 60, 2),
                'total_late_night_overtime_hours' => round($c->total_late_night_overtime_minutes / 60, 2),
                'notes' => $c->notes,
            ])
            ->values()
            ->all();

        $employees = Employee::query()
            ->whereIn('status', [
                EmploymentStatus::PERMANENT->value,
                EmploymentStatus::PROBATION->value,
                EmploymentStatus::CONTRACT->value,
            ])
            ->orderBy('employee_code')
            ->get(['id', 'employee_code', 'full_name', 'fingerprint_pin']);

        $payload = [
            'overview' => $overview,
            'devices' => $devices,
            'recentLogs' => $recentLogs,
            'closings' => $closings,
            'employees' => $employees,
            'currentPeriod' => now()->format('Y-m'),
        ];

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $payload]);
        }

        return Inertia::render('Attendance/Admin/Index', $payload);
    }

    public function upsertDevice(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($this->canAccessAdmin($request), 403);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:150'],
            'location' => ['required', 'string', 'max:150'],
            'ip_address' => ['nullable', 'string', 'max:45'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'connection_status' => ['nullable', 'string', Rule::in(['ONLINE', 'OFFLINE', 'MAINTENANCE'])],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $device = $this->fingerprintLogImportService->upsertDevice($validated);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $device], 201);
        }

        return redirect()->back()->with('success', "Terminal sidik jari {$device->name} berhasil disimpan.");
    }

    public function recordManualPunch(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($this->canAccessAdmin($request), 403);

        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'punch_type' => ['required', 'string', Rule::in(AttendancePunchType::values())],
            'punched_at' => ['required', 'date'],
        ]);

        /** @var Employee $employee */
        $employee = Employee::query()->findOrFail((int) $validated['employee_id']);

        try {
            $log = $this->fingerprintLogImportService->recordPunch(
                employee: $employee,
                punchType: AttendancePunchType::from((string) $validated['punch_type']),
                punchedAtStr: (string) $validated['punched_at'],
                source: 'MANUAL',
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['attendance' => [$exception->getMessage()]]);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $log], 201);
        }

        return redirect()->back()->with('success', 'Catatan waktu manual berhasil disimpan.');
    }

    public function importLogs(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($this->canAccessAdmin($request), 403);

        $validated = $request->validate([
            'fingerprint_device_id' => ['nullable', 'integer', 'exists:fingerprint_devices,id'],
            'file' => ['nullable', 'file', 'mimes:csv,txt', 'max:5120'],
            'csv_content' => ['nullable', 'string'],
            'rows' => ['nullable', 'array'],
        ]);

        $deviceId = isset($validated['fingerprint_device_id']) ? (int) $validated['fingerprint_device_id'] : null;

        try {
            if ($request->hasFile('file')) {
                $content = (string) file_get_contents($request->file('file')->getRealPath());
                $result = $this->fingerprintLogImportService->importCsvContent($content, $deviceId);
            } elseif (! empty($validated['csv_content'])) {
                $result = $this->fingerprintLogImportService->importCsvContent((string) $validated['csv_content'], $deviceId);
            } elseif (! empty($validated['rows'])) {
                $result = $this->fingerprintLogImportService->importBatch($validated['rows'], $deviceId);
            } else {
                throw new DomainException('Mohon unggah file CSV/TXT atau masukkan data batch log sidik jari.');
            }
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['import' => [$exception->getMessage()]]);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $result]);
        }

        return redirect()->back()->with(
            'success',
            "Impor log sidik jari selesai: {$result['imported_count']} berhasil ({$result['abnormal_count']} abnormal, {$result['skipped_count']} dilewati).",
        );
    }

    public function closeMonth(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($this->canAccessAdmin($request), 403);

        $validated = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $closing = $this->attendanceAdminService->closeMonth(
                period: (string) $validated['period'],
                actorId: (int) $request->user()->id,
                notes: $validated['notes'] ?? null,
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['closing' => [$exception->getMessage()]]);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $closing]);
        }

        return redirect()->back()->with('success', "Penutupan bulanan periode {$closing->period} berhasil dikunci.");
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        abort_unless($this->canAccessAdmin($request), 403);

        $period = (string) $request->query('period', now()->format('Y-m'));
        $rows = $this->attendanceAdminService->buildMonthlyCsvRows($period);

        return ResponseFacade::streamDownload(static function () use ($rows): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($handle, [
                'Periode',
                'NIK',
                'Nama Karyawan',
                'Departemen',
                'Kategori Kerja',
                'Hari Hadir',
                'Hari Terlambat',
                'Menit Terlambat',
                'Menit Pulang Awal',
                'Total Jam Kerja',
                'Jam Lembur',
                'Jam Lembur Larut Malam',
                'Hari Cuti',
                'Stempel Abnormal',
            ]);
            foreach ($rows as $row) {
                fputcsv($handle, array_values($row));
            }
            fclose($handle);
        }, "attendance-rekap-{$period}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function canAccessAdmin(Request $request): bool
    {
        $user = $request->user();
        if ($user === null) {
            return false;
        }

        return $user->hasRole([RoleName::SUPERADMIN->value, RoleName::HR_ADMIN->value])
            || $user->can(PermissionName::ATTENDANCE_VIEW->value)
            || $user->can(PermissionName::ATTENDANCE_MANAGE->value);
    }
}
