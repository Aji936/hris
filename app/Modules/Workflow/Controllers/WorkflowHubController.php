<?php

declare(strict_types=1);

namespace App\Modules\Workflow\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Attendance\Models\LeaveRequest;
use App\Modules\CoreHR\Models\Department;
use App\Modules\RBAC\Enums\PermissionName;
use App\Modules\Workflow\Services\WorkflowHubService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkflowHubController extends Controller
{
    public function __construct(
        private readonly WorkflowHubService $workflowHubService,
    ) {}

    public function approvals(Request $request): JsonResponse|InertiaResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $filters = $request->only(['module', 'department_id', 'urgency', 'search']);
        $items = $this->workflowHubService->getPendingApprovals($actor, $filters);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $items]);
        }

        return Inertia::render('Workflow/Approvals', [
            'items' => $items,
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'canManageRouting' => $actor->can(PermissionName::WORKFLOW_ROUTING_MANAGE->value),
            'filters' => $filters,
        ]);
    }

    public function routing(Request $request): JsonResponse|InertiaResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->can(PermissionName::WORKFLOW_ROUTING_MANAGE->value)) {
            abort(403, 'Hanya HR Admin atau Superadmin yang dapat mengatur rute persetujuan.');
        }

        $routes = $this->workflowHubService->getApprovalRoutes();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $routes]);
        }

        return Inertia::render('Workflow/Routing', [
            'routes' => $routes,
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'moduleOptions' => [
                ['value' => 'ATTENDANCE_LEAVE', 'label' => 'Kehadiran, Lembur, Shift & Cuti'],
                ['value' => 'EXPENSE_CLAIM', 'label' => 'Klaim Pengeluaran & Cash Advance'],
                ['value' => 'SETTLEMENT', 'label' => 'Penyelesaian & Pembayaran (Settlement)'],
            ],
            'roleOptions' => ['Manager', 'HR Admin', 'Accounting', 'Superadmin', 'NONE'],
        ]);
    }

    public function upsertRouting(Request $request): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->can(PermissionName::WORKFLOW_ROUTING_MANAGE->value)) {
            abort(403);
        }

        $validated = $request->validate([
            'module_key' => ['required', 'string', Rule::in(['ATTENDANCE_LEAVE', 'EXPENSE_CLAIM', 'SETTLEMENT'])],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'route_name' => ['required', 'string', 'max:150'],
            'tier_1_role' => ['required', 'string', 'max:60'],
            'tier_2_role' => ['required', 'string', 'max:60'],
            'tier_3_role' => ['nullable', 'string', 'max:60'],
            'require_direct_manager' => ['required', 'boolean'],
            'auto_escalate_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'is_active' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $route = $this->workflowHubService->upsertApprovalRoute($actor, $validated);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $route]);
        }

        return back()->with('success', "Rute persetujuan '{$route->route_name}' berhasil disimpan.");
    }

    public function notifications(Request $request): JsonResponse|InertiaResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $notifications = $this->workflowHubService->getNotifications($actor);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $notifications]);
        }

        return Inertia::render('Workflow/Notifications', [
            'notifications' => $notifications,
        ]);
    }

    public function attachments(Request $request): JsonResponse|InertiaResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $filters = $request->only(['module', 'start_date', 'end_date', 'search']);
        $attachments = $this->workflowHubService->getAttachments($actor, $filters);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $attachments]);
        }

        return Inertia::render('Workflow/Attachments', [
            'attachments' => $attachments,
            'filters' => $filters,
        ]);
    }

    public function exportAttachmentsCsv(Request $request): StreamedResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $attachments = $this->workflowHubService->getAttachments(
            $actor,
            $request->only(['module', 'start_date', 'end_date', 'search']),
        );

        return $this->streamCsv(
            'daftar-lampiran-terpusat.csv',
            ['Modul', 'No. Referensi', 'Judul', 'Nama Berkas', 'Pemilik', 'Status', 'Tanggal Unggah', 'URL Unduh'],
            array_map(static fn (array $item): array => [
                (string) $item['module_label'],
                (string) $item['reference_number'],
                (string) $item['title'],
                (string) $item['file_name'],
                (string) $item['owner_name'],
                (string) $item['status_label'],
                (string) $item['uploaded_at'],
                (string) $item['download_url'],
            ], $attachments),
        );
    }

    public function reports(Request $request): JsonResponse|InertiaResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->can(PermissionName::WORKFLOW_REPORTS_VIEW->value) && ! $actor->can(PermissionName::ATTENDANCE_VIEW->value)) {
            abort(403, 'Anda tidak memiliki akses ke rekapitulasi & ekspor laporan.');
        }

        $month = trim((string) $request->string('month')) ?: now()->format('Y-m');
        $departmentId = $request->filled('department_id') ? (int) $request->integer('department_id') : null;
        $recap = $this->workflowHubService->getMonthlyDepartmentRecap($month, $departmentId);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $recap]);
        }

        return Inertia::render('Workflow/Reports', [
            'recap' => $recap,
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'filters' => [
                'month' => $month,
                'department_id' => $departmentId ? (string) $departmentId : '',
            ],
            'exportCapabilities' => [
                'attendance' => $actor->can(PermissionName::ATTENDANCE_VIEW->value) || $actor->can(PermissionName::WORKFLOW_REPORTS_VIEW->value),
                'payroll' => $actor->can(PermissionName::PAYROLL_VIEW->value),
                'expense' => $actor->can(PermissionName::EXPENSE_VIEW->value) || $actor->can(PermissionName::SETTLEMENT_MANAGE->value),
                'accounting' => $actor->can(PermissionName::SETTLEMENT_EXPORT->value) || $actor->can(PermissionName::SETTLEMENT_MANAGE->value),
            ],
        ]);
    }

    public function exportCsv(Request $request, string $type): StreamedResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $allowedTypes = ['attendance', 'payroll', 'expense', 'accounting'];
        if (! in_array($type, $allowedTypes, true)) {
            abort(404);
        }

        $authorized = match ($type) {
            'attendance' => $actor->can(PermissionName::ATTENDANCE_VIEW->value) || $actor->can(PermissionName::WORKFLOW_REPORTS_VIEW->value),
            'payroll' => $actor->can(PermissionName::PAYROLL_VIEW->value),
            'expense' => $actor->can(PermissionName::EXPENSE_VIEW->value) || $actor->can(PermissionName::SETTLEMENT_MANAGE->value),
            'accounting' => $actor->can(PermissionName::SETTLEMENT_EXPORT->value) || $actor->can(PermissionName::SETTLEMENT_MANAGE->value),
        };

        if (! $authorized) {
            abort(403, 'Anda tidak memiliki hak akses untuk mengekspor dataset ini.');
        }

        $month = trim((string) $request->string('month')) ?: now()->format('Y-m');
        $departmentId = $request->filled('department_id') ? (int) $request->integer('department_id') : null;
        $dataset = $this->workflowHubService->buildCsvDataset($type, $month, $departmentId);

        return $this->streamCsv($dataset['filename'], $dataset['headers'], $dataset['rows']);
    }

    public function downloadLeaveAttachment(LeaveRequest $leaveRequest): StreamedResponse
    {
        Gate::authorize('view', $leaveRequest);

        $path = $leaveRequest->attachment_path;
        if (! $path) {
            abort(404);
        }

        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return Storage::disk($disk)->response($path, basename($path));
            }
        }

        abort(404, 'Lampiran tidak ditemukan.');
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    private function streamCsv(string $filename, array $headers, array $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $headers);
            foreach ($rows as $row) {
                fputcsv($handle, $row);
            }
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
