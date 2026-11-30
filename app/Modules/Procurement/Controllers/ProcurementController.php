<?php

declare(strict_types=1);

namespace App\Modules\Procurement\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\CoreHR\Contracts\EmployeeRepositoryInterface;
use App\Modules\CoreHR\Models\Department;
use App\Modules\Procurement\Enums\PurchaseConditionStatus;
use App\Modules\Procurement\Enums\PurchaseRequestStatus;
use App\Modules\Procurement\Enums\PurchaseRequestType;
use App\Modules\Procurement\Models\PurchaseReceipt;
use App\Modules\Procurement\Models\PurchaseRequest;
use App\Modules\Procurement\Services\ProcurementService;
use App\Modules\RBAC\Enums\PermissionName;
use App\Shared\Exceptions\DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProcurementController extends Controller
{
    public function __construct(
        private readonly ProcurementService $procurementService,
        private readonly EmployeeRepositoryInterface $employeeRepository,
    ) {}

    public function index(Request $request): JsonResponse|InertiaResponse
    {
        Gate::authorize('viewAny', PurchaseRequest::class);

        /** @var User $actor */
        $actor = $request->user();
        $employee = $this->employeeRepository->findByUserId($actor->id);

        $isPurchasing = $actor->can(PermissionName::PROCUREMENT_MANAGE->value);
        $isManager = $actor->can(PermissionName::PROCUREMENT_APPROVE_MANAGER->value);
        $canViewAll = $isPurchasing || ($actor->can(PermissionName::PROCUREMENT_VIEW->value) && ! $isManager);

        $query = PurchaseRequest::query()
            ->with([
                'employee.department',
                'employee.manager.user',
                'department',
                'relatedRequest',
                'items',
                'purchaseOrder.issuer',
                'deliveries.recorder',
                'receipts.receiver',
                'managerApprover',
                'purchasingApprover',
            ])
            ->latest('id');

        if (! $canViewAll) {
            $query->where(function (Builder $builder) use ($actor, $employee, $isManager): void {
                if ($employee !== null) {
                    $builder->where('employee_id', $employee->id);
                } else {
                    $builder->whereRaw('1 = 0');
                }

                if ($isManager) {
                    $builder->orWhereHas('employee.manager', static fn (Builder $q) => $q->where('user_id', $actor->id));
                }
            });
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->string('status'));
        }

        if ($request->filled('request_type')) {
            $query->where('request_type', (string) $request->string('request_type'));
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', (int) $request->integer('department_id'));
        }

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->string('search')).'%';
            $query->where(function (Builder $q) use ($term): void {
                $q->where('request_number', 'like', $term)
                    ->orWhere('title', 'like', $term)
                    ->orWhereHas('employee', static fn (Builder $emp) => $emp->where('full_name', 'like', $term));
            });
        }

        $requests = $query->paginate(20)->withQueryString();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $requests]);
        }

        $recap = ($isPurchasing || $canViewAll)
            ? $this->procurementService->buildSummaryRecap()
            : ['byDepartment' => [], 'byBudgetCategory' => [], 'topItems' => []];

        $ownOrders = $employee !== null
            ? PurchaseRequest::query()
                ->where('employee_id', $employee->id)
                ->whereIn('status', [
                    PurchaseRequestStatus::SUBMITTED->value,
                    PurchaseRequestStatus::MANAGER_APPROVED->value,
                    PurchaseRequestStatus::PURCHASING_APPROVED->value,
                    PurchaseRequestStatus::PO_ISSUED->value,
                    PurchaseRequestStatus::SHIPPED->value,
                ])
                ->orderByDesc('id')
                ->get(['id', 'request_number', 'title', 'status'])
            : collect();

        $statusCounts = PurchaseRequest::query()
            ->when(! $canViewAll, function (Builder $builder) use ($actor, $employee, $isManager): void {
                $builder->where(function (Builder $q) use ($actor, $employee, $isManager): void {
                    if ($employee !== null) {
                        $q->where('employee_id', $employee->id);
                    } else {
                        $q->whereRaw('1 = 0');
                    }
                    if ($isManager) {
                        $q->orWhereHas('employee.manager', static fn (Builder $m) => $m->where('user_id', $actor->id));
                    }
                });
            })
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        return Inertia::render('Procurement/Index', [
            'requests' => $requests,
            'recap' => $recap,
            'ownActiveOrders' => $ownOrders,
            'statusCounts' => $statusCounts,
            'currentEmployeeId' => $employee?->id,
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'requestTypes' => array_map(
                static fn (PurchaseRequestType $t): array => ['value' => $t->value, 'label' => $t->label()],
                PurchaseRequestType::cases(),
            ),
            'conditionStatuses' => array_map(
                static fn (PurchaseConditionStatus $c): array => ['value' => $c->value, 'label' => $c->label()],
                PurchaseConditionStatus::cases(),
            ),
            'budgetCategories' => self::budgetCategoryOptions(),
            'capabilities' => [
                'canCreate' => $actor->can(PermissionName::PROCUREMENT_CREATE->value),
                'canApproveManager' => $isManager,
                'canManagePurchasing' => $isPurchasing,
            ],
            'filters' => $request->only(['status', 'request_type', 'department_id', 'search']),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', PurchaseRequest::class);

        $validated = $request->validate([
            'request_type' => ['required', 'string', Rule::in(PurchaseRequestType::values())],
            'related_request_id' => ['nullable', 'integer', 'exists:purchase_requests,id'],
            'budget_category' => ['nullable', 'string', 'max:60'],
            'title' => ['required', 'string', 'max:180'],
            'justification' => ['nullable', 'string', 'max:2000'],
            'request_date' => ['nullable', 'date'],
            'needed_by_date' => ['nullable', 'date'],
            'estimated_total' => ['nullable', 'numeric', 'min:0'],
            'items' => ['nullable', 'array'],
            'items.*.item_code' => ['nullable', 'string', 'max:60'],
            'items.*.item_name' => ['required_with:items', 'string', 'max:180'],
            'items.*.specification' => ['nullable', 'string', 'max:255'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0.01'],
            'items.*.estimated_unit_price' => ['nullable', 'numeric', 'min:0'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf,xlsx,docx', 'max:5120'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $employee = $this->employeeRepository->findByUserId($actor->id);
        if ($employee === null) {
            return $this->errorResponse($request, 'Profil karyawan tidak ditemukan untuk akun Anda.', 422);
        }

        try {
            $pr = $this->procurementService->submit(
                $actor,
                $employee,
                $validated,
                $request->file('attachment'),
            );
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $pr], 201);
        }

        return back()->with('success', "Permintaan pembelian {$pr->request_number} berhasil diajukan.");
    }

    public function approve(Request $request, PurchaseRequest $purchaseRequest): JsonResponse|RedirectResponse
    {
        $isManagerStage = Gate::allows('approveAsManager', $purchaseRequest);
        $isPurchasingStage = Gate::allows('managePurchasing', $purchaseRequest);

        if (! $isManagerStage && ! $isPurchasingStage) {
            abort(403, 'Anda tidak memiliki hak akses untuk menyetujui permintaan pembelian ini.');
        }

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
            'cancel_related_order' => ['nullable', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $updated = $this->procurementService->approve(
                $actor,
                $purchaseRequest,
                $validated['note'] ?? null,
                $isManagerStage,
                $isPurchasingStage,
                (bool) ($validated['cancel_related_order'] ?? false),
            );
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', "Permintaan {$updated->request_number} berhasil disetujui ({$updated->status->label()}).");
    }

    public function issuePo(Request $request, PurchaseRequest $purchaseRequest): JsonResponse|RedirectResponse
    {
        Gate::authorize('managePurchasing', $purchaseRequest);

        $validated = $request->validate([
            'supplier_name' => ['required', 'string', 'max:180'],
            'supplier_contact' => ['nullable', 'string', 'max:120'],
            'supplier_address' => ['nullable', 'string', 'max:255'],
            'po_date' => ['nullable', 'date'],
            'expected_delivery_date' => ['nullable', 'date'],
            'total_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_terms' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $po = $this->procurementService->issuePurchaseOrder($actor, $purchaseRequest, $validated);
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $po], 201);
        }

        return back()->with('success', "Purchase Order {$po->po_number} berhasil diterbitkan.");
    }

    public function recordDelivery(Request $request, PurchaseRequest $purchaseRequest): JsonResponse|RedirectResponse
    {
        Gate::authorize('managePurchasing', $purchaseRequest);

        $validated = $request->validate([
            'courier_name' => ['required', 'string', 'max:150'],
            'tracking_number' => ['nullable', 'string', 'max:120'],
            'shipped_date' => ['nullable', 'date'],
            'estimated_arrival_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $delivery = $this->procurementService->recordDelivery($actor, $purchaseRequest, $validated);
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $delivery], 201);
        }

        return back()->with('success', "Pengiriman {$delivery->delivery_number} berhasil dicatat.");
    }

    public function recordReceipt(Request $request, PurchaseRequest $purchaseRequest): JsonResponse|RedirectResponse
    {
        Gate::authorize('confirmReceipt', $purchaseRequest);

        $validated = $request->validate([
            'received_date' => ['nullable', 'date'],
            'condition_status' => ['required', 'string', Rule::in(PurchaseConditionStatus::values())],
            'received_qty_total' => ['required', 'numeric', 'min:0'],
            'shortage_qty' => ['nullable', 'numeric', 'min:0'],
            'damaged_qty' => ['nullable', 'numeric', 'min:0'],
            'discrepancy_notes' => ['nullable', 'string', 'max:1000'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $receipt = $this->procurementService->recordReceipt(
                $actor,
                $purchaseRequest,
                $validated,
                $request->file('attachment'),
            );
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $receipt], 201);
        }

        return back()->with('success', "Penerimaan barang {$receipt->receipt_number} berhasil dikonfirmasi.");
    }

    public function complete(Request $request, PurchaseRequest $purchaseRequest): JsonResponse|RedirectResponse
    {
        Gate::authorize('managePurchasing', $purchaseRequest);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $updated = $this->procurementService->complete($actor, $purchaseRequest, $validated['note'] ?? null);
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', "Pengadaan {$updated->request_number} ditandai Selesai.");
    }

    public function returnForRevision(Request $request, PurchaseRequest $purchaseRequest): JsonResponse|RedirectResponse
    {
        if (! Gate::allows('approveAsManager', $purchaseRequest) && ! Gate::allows('managePurchasing', $purchaseRequest)) {
            abort(403);
        }

        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $updated = $this->procurementService->returnForRevision($actor, $purchaseRequest, (string) $validated['reason']);
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', "Permintaan {$updated->request_number} dikembalikan untuk revisi.");
    }

    public function resubmit(Request $request, PurchaseRequest $purchaseRequest): JsonResponse|RedirectResponse
    {
        Gate::authorize('cancelOrResubmit', $purchaseRequest);

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:180'],
            'justification' => ['nullable', 'string', 'max:2000'],
            'budget_category' => ['nullable', 'string', 'max:60'],
            'estimated_total' => ['nullable', 'numeric', 'min:0'],
            'resubmit_note' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $updated = $this->procurementService->resubmit($actor, $purchaseRequest, $validated);
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', "Permintaan {$updated->request_number} berhasil diajukan ulang.");
    }

    public function reject(Request $request, PurchaseRequest $purchaseRequest): JsonResponse|RedirectResponse
    {
        if (! Gate::allows('approveAsManager', $purchaseRequest) && ! Gate::allows('managePurchasing', $purchaseRequest)) {
            abort(403);
        }

        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $updated = $this->procurementService->reject($actor, $purchaseRequest, (string) $validated['reason']);
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', "Permintaan {$updated->request_number} ditolak.");
    }

    public function cancel(Request $request, PurchaseRequest $purchaseRequest): JsonResponse|RedirectResponse
    {
        Gate::authorize('cancelOrResubmit', $purchaseRequest);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $updated = $this->procurementService->cancel($actor, $purchaseRequest, $validated['reason'] ?? null);
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', "Permintaan {$updated->request_number} dibatalkan.");
    }

    public function downloadRequestAttachment(PurchaseRequest $purchaseRequest): StreamedResponse
    {
        Gate::authorize('view', $purchaseRequest);

        if (! $purchaseRequest->attachment_path || ! Storage::disk('local')->exists($purchaseRequest->attachment_path)) {
            abort(404);
        }

        return Storage::disk('local')->response(
            $purchaseRequest->attachment_path,
            $purchaseRequest->attachment_original_name ?? 'lampiran-pr',
        );
    }

    public function downloadReceiptAttachment(PurchaseReceipt $purchaseReceipt): StreamedResponse
    {
        Gate::authorize('view', $purchaseReceipt->purchaseRequest);

        if (! $purchaseReceipt->attachment_path || ! Storage::disk('local')->exists($purchaseReceipt->attachment_path)) {
            abort(404);
        }

        return Storage::disk('local')->response(
            $purchaseReceipt->attachment_path,
            $purchaseReceipt->attachment_original_name ?? 'bukti-terima-barang',
        );
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function budgetCategoryOptions(): array
    {
        return [
            ['value' => 'OPEX_OPERATIONAL', 'label' => 'OPEX - Operasional Kantor & Pabrik'],
            ['value' => 'CAPEX_ASSET', 'label' => 'CAPEX - Pengadaan Aset & Mesin'],
            ['value' => 'IT_INFRA', 'label' => 'IT - Perangkat Keras & Infrastruktur'],
            ['value' => 'OFFICE_SUPPLIES', 'label' => 'ATK & Barang Habis Pakai'],
            ['value' => 'MAINTENANCE', 'label' => 'Pemeliharaan & Perbaikan Fasilitas'],
        ];
    }

    private function errorResponse(Request $request, string $message, int $status): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message], $status);
        }

        return back()->with('error', $message);
    }
}
