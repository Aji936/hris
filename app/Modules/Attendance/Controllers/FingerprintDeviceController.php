<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Attendance\Models\AttendanceRawLog;
use App\Modules\Attendance\Models\FingerprintDevice;
use App\Modules\Attendance\Services\FingerprintLogImportService;
use App\Modules\Attendance\Services\FingerprintSyncService;
use App\Modules\RBAC\Enums\PermissionName;
use App\Modules\RBAC\Enums\RoleName;
use App\Shared\Exceptions\DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class FingerprintDeviceController extends Controller
{
    public function __construct(
        private readonly FingerprintLogImportService $fingerprintLogImportService,
        private readonly FingerprintSyncService $fingerprintSyncService,
    ) {}

    public function index(Request $request): JsonResponse|InertiaResponse
    {
        abort_unless($this->canAccess($request), 403);

        $devices = FingerprintDevice::query()
            ->withCount('rawLogs')
            ->orderBy('id')
            ->get()
            ->map(static fn (FingerprintDevice $d): array => [
                'id' => $d->id,
                'code' => $d->code,
                'name' => $d->name,
                'location' => $d->location,
                'ip_address' => $d->ip_address,
                'port' => $d->port,
                'comm_key' => $d->comm_key ?? 0,
                'protocol' => $d->protocol ?? 'ZK_TCP',
                'connection_status' => $d->connection_status,
                'last_synced_at' => $d->last_synced_at?->format('Y-m-d H:i:s'),
                'last_status' => $d->last_status,
                'is_active' => (bool) $d->is_active,
                'raw_logs_count' => $d->raw_logs_count ?? 0,
            ])
            ->values()
            ->all();

        $rawLogs = AttendanceRawLog::query()
            ->with(['device:id,name,code', 'employee:id,employee_code,full_name,fingerprint_pin'])
            ->orderByDesc('scanned_at')
            ->limit(80)
            ->get()
            ->map(static fn (AttendanceRawLog $log): array => [
                'id' => $log->id,
                'fingerprint_pin' => $log->fingerprint_pin,
                'employee_code' => $log->employee?->employee_code,
                'employee_name' => $log->employee?->full_name,
                'device_name' => $log->device?->name ?? 'Upload Manual / File',
                'scanned_at' => $log->scanned_at?->format('Y-m-d H:i:s'),
                'verify_mode' => $log->verify_mode,
                'in_out_mode' => $log->in_out_mode,
                'is_processed' => (bool) $log->is_processed,
            ])
            ->values()
            ->all();

        $stats = [
            'total_devices' => count($devices),
            'active_devices' => collect($devices)->where('is_active', true)->count(),
            'raw_logs_total' => AttendanceRawLog::query()->count(),
            'unprocessed_logs' => AttendanceRawLog::query()->where('is_processed', false)->count(),
            'unmatched_pins' => AttendanceRawLog::query()->whereNull('employee_id')->distinct('fingerprint_pin')->count('fingerprint_pin'),
        ];

        $payload = [
            'devices' => $devices,
            'rawLogs' => $rawLogs,
            'stats' => $stats,
        ];

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $payload]);
        }

        return Inertia::render('Attendance/Devices/Index', $payload);
    }

    public function upsert(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($this->canAccess($request), 403);

        $validated = $request->validate([
            'id' => ['nullable', 'integer', 'exists:fingerprint_devices,id'],
            'code' => ['nullable', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:150'],
            'location' => ['required', 'string', 'max:150'],
            'ip_address' => ['nullable', 'string', 'max:45'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'comm_key' => ['nullable', 'integer', 'min:0', 'max:999999'],
            'protocol' => ['nullable', 'string', Rule::in(['ZK_TCP', 'ADMS_PUSH', 'FILE_IMPORT'])],
            'connection_status' => ['nullable', 'string', Rule::in(['ONLINE', 'OFFLINE', 'MAINTENANCE'])],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $existing = ! empty($validated['id'])
            ? FingerprintDevice::query()->findOrFail((int) $validated['id'])
            : null;

        if ($existing !== null && empty($validated['code'])) {
            $validated['code'] = $existing->code;
        }

        $device = $this->fingerprintLogImportService->upsertDevice($validated, $existing);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $device], $existing === null ? 201 : 200);
        }

        return back()->with('success', "Terminal fingerprint '{$device->name}' berhasil disimpan.");
    }

    public function syncNow(Request $request, FingerprintDevice $device): JsonResponse|RedirectResponse
    {
        abort_unless($this->canAccess($request), 403);

        try {
            $result = $this->fingerprintSyncService->syncDevice($device);
        } catch (DomainException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $result]);
        }

        return back()->with('success', "Sync {$device->name} selesai: {$result['status']}");
    }

    public function uploadLogFile(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($this->canAccess($request), 403);

        $validated = $request->validate([
            'device_id' => ['nullable', 'integer', 'exists:fingerprint_devices,id'],
            'file' => ['required', 'file', 'max:10240'],
        ]);

        $ext = strtolower($request->file('file')->getClientOriginalExtension() ?: '');
        if (! in_array($ext, ['dat', 'txt', 'csv', 'xlsx'], true)) {
            $msg = 'Format file log tidak didukung. Gunakan file .dat (attlog.dat), .csv, .txt, atau .xlsx.';
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        $device = ! empty($validated['device_id'])
            ? FingerprintDevice::query()->find((int) $validated['device_id'])
            : null;

        try {
            $result = $this->fingerprintSyncService->ingestLogFile($request->file('file'), $device);
        } catch (DomainException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $result]);
        }

        return back()->with(
            'success',
            "Upload log selesai: {$result['inserted_raw_count']} raw baru, {$result['duplicate_skipped_count']} duplikat dilewati, {$result['processed_count']} diproses ke kehadiran.",
        );
    }

    private function canAccess(Request $request): bool
    {
        $user = $request->user();
        if ($user === null) {
            return false;
        }

        return $user->hasRole([RoleName::SUPERADMIN->value, RoleName::HR_ADMIN->value])
            || $user->can(PermissionName::ATTENDANCE_MANAGE->value)
            || $user->can(PermissionName::ATTENDANCE_VIEW->value);
    }
}
