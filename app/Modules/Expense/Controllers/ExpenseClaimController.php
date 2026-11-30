<?php

declare(strict_types=1);

namespace App\Modules\Expense\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\CoreHR\Contracts\EmployeeRepositoryInterface;
use App\Modules\CoreHR\Models\Department;
use App\Modules\Expense\Enums\ExpenseClaimStatus;
use App\Modules\Expense\Enums\ExpenseClaimType;
use App\Modules\Expense\Enums\ReceiptVerificationStatus;
use App\Modules\Expense\Models\ExpenseClaim;
use App\Modules\Expense\Models\ExpenseReceipt;
use App\Modules\Expense\Requests\StoreExpenseClaimRequest;
use App\Modules\Expense\Requests\VerifyReceiptRequest;
use App\Modules\Expense\Services\ExpenseClaimService;
use App\Modules\RBAC\Enums\PermissionName;
use App\Shared\Exceptions\DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExpenseClaimController extends Controller
{
    public function __construct(
        private readonly ExpenseClaimService $expenseClaimService,
        private readonly EmployeeRepositoryInterface $employeeRepository,
    ) {}

    public function index(Request $request): JsonResponse|InertiaResponse
    {
        Gate::authorize('viewAny', ExpenseClaim::class);

        /** @var User $actor */
        $actor = $request->user();
        $employee = $this->employeeRepository->findByUserId($actor->id);

        $query = ExpenseClaim::query()
            ->with([
                'employee.department',
                'employee.manager.user',
                'relatedAdvance',
                'items',
                'receipts.verifier',
                'settlement.disbursements',
                'managerApprover',
                'accountingApprover',
            ])
            ->latest('id');

        $isAccounting = $actor->can(PermissionName::EXPENSE_VERIFY_ACCOUNTING->value);
        $isManager = $actor->can(PermissionName::EXPENSE_APPROVE_MANAGER->value);

        if (! $isAccounting) {
            $query->where(function (Builder $builder) use ($actor, $employee, $isManager): void {
                if ($employee !== null) {
                    $builder->where('employee_id', $employee->id);
                } else {
                    $builder->whereRaw('1 = 0');
                }

                if ($isManager) {
                    $builder->orWhereHas('employee.manager', function (Builder $mgrQuery) use ($actor): void {
                        $mgrQuery->where('user_id', $actor->id);
                    });
                }
            });
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->string('status'));
        }

        if ($request->filled('claim_type')) {
            $query->where('claim_type', (string) $request->string('claim_type'));
        }

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->string('search')).'%';
            $query->where(function (Builder $q) use ($term): void {
                $q->where('claim_number', 'like', $term)
                    ->orWhere('title', 'like', $term)
                    ->orWhereHas('employee', static fn (Builder $emp) => $emp->where('full_name', 'like', $term));
            });
        }

        $claims = $query->paginate(20)->withQueryString();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $claims]);
        }

        $approvedAdvances = $employee !== null
            ? ExpenseClaim::query()
                ->where('employee_id', $employee->id)
                ->where('claim_type', ExpenseClaimType::CASH_ADVANCE->value)
                ->where('status', ExpenseClaimStatus::APPROVED->value)
                ->orderByDesc('id')
                ->get(['id', 'claim_number', 'title', 'cash_advance_amount', 'claim_date'])
            : collect();

        $summaryBase = ExpenseClaim::query();
        if (! $isAccounting) {
            $summaryBase->where(function (Builder $builder) use ($actor, $employee, $isManager): void {
                if ($employee !== null) {
                    $builder->where('employee_id', $employee->id);
                } else {
                    $builder->whereRaw('1 = 0');
                }
                if ($isManager) {
                    $builder->orWhereHas('employee.manager', function (Builder $mgrQuery) use ($actor): void {
                        $mgrQuery->where('user_id', $actor->id);
                    });
                }
            });
        }

        $statusCounts = (clone $summaryBase)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        return Inertia::render('Expense/Index', [
            'claims' => $claims,
            'approvedAdvances' => $approvedAdvances,
            'statusCounts' => $statusCounts,
            'currentEmployeeId' => $employee?->id,
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'claimTypes' => array_map(
                static fn (ExpenseClaimType $t): array => ['value' => $t->value, 'label' => $t->label()],
                ExpenseClaimType::cases(),
            ),
            'receiptStatuses' => array_map(
                static fn (ReceiptVerificationStatus $s): array => ['value' => $s->value, 'label' => $s->label()],
                ReceiptVerificationStatus::cases(),
            ),
            'expenseAccounts' => self::expenseAccountOptions(),
            'categories' => self::categoryOptions(),
            'capabilities' => [
                'canCreate' => $actor->can(PermissionName::EXPENSE_CREATE->value),
                'canApproveManager' => $isManager,
                'canVerifyAccounting' => $isAccounting,
                'canManageSettlements' => $actor->can(PermissionName::SETTLEMENT_MANAGE->value),
            ],
            'filters' => $request->only(['status', 'claim_type', 'search']),
        ]);
    }

    public function store(StoreExpenseClaimRequest $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', ExpenseClaim::class);

        /** @var User $actor */
        $actor = $request->user();
        $employee = $this->employeeRepository->findByUserId($actor->id);

        if ($employee === null) {
            return $this->errorResponse($request, 'Profil karyawan tidak ditemukan untuk akun Anda.', 422);
        }

        try {
            $files = $request->file('receipts', []);
            if (! is_array($files)) {
                $files = [$files];
            }

            $claim = $this->expenseClaimService->submit(
                $actor,
                $employee,
                $request->validated(),
                array_values(array_filter($files)),
            );
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $claim], 201);
        }

        return back()->with('success', "Pengajuan pengeluaran {$claim->claim_number} berhasil dikirim.");
    }

    public function show(Request $request, ExpenseClaim $claim): JsonResponse
    {
        Gate::authorize('view', $claim);

        $claim->load([
            'employee.department',
            'relatedAdvance',
            'items',
            'receipts.verifier',
            'settlement.disbursements.processor',
            'managerApprover',
            'accountingApprover',
        ]);

        return response()->json(['data' => $claim]);
    }

    public function approve(Request $request, ExpenseClaim $claim): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $isManagerStage = Gate::allows('approveAsManager', $claim);
        $isAccountingStage = Gate::allows('verifyAsAccounting', $claim);

        if (! $isManagerStage && ! $isAccountingStage) {
            abort(403, 'Anda tidak memiliki hak akses untuk menyetujui klaim ini.');
        }

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $updated = $this->expenseClaimService->approve(
                $actor,
                $claim,
                $validated['note'] ?? null,
                $isManagerStage,
                $isAccountingStage,
            );
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', "Klaim {$updated->claim_number} berhasil diproses.");
    }

    public function returnForRevision(Request $request, ExpenseClaim $claim): JsonResponse|RedirectResponse
    {
        $isManagerStage = Gate::allows('approveAsManager', $claim);
        $isAccountingStage = Gate::allows('verifyAsAccounting', $claim);

        if (! $isManagerStage && ! $isAccountingStage) {
            abort(403, 'Anda tidak memiliki hak akses untuk mengembalikan klaim ini.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $updated = $this->expenseClaimService->returnForRevision($actor, $claim, (string) $validated['reason']);
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', "Klaim {$updated->claim_number} dikembalikan ke karyawan untuk revisi.");
    }

    public function reject(Request $request, ExpenseClaim $claim): JsonResponse|RedirectResponse
    {
        $isManagerStage = Gate::allows('approveAsManager', $claim);
        $isAccountingStage = Gate::allows('verifyAsAccounting', $claim);

        if (! $isManagerStage && ! $isAccountingStage) {
            abort(403, 'Anda tidak memiliki hak akses untuk menolak klaim ini.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $updated = $this->expenseClaimService->reject($actor, $claim, (string) $validated['reason']);
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', "Klaim {$updated->claim_number} ditolak.");
    }

    public function cancel(Request $request, ExpenseClaim $claim): JsonResponse|RedirectResponse
    {
        Gate::authorize('cancel', $claim);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $updated = $this->expenseClaimService->cancel($actor, $claim, $validated['reason'] ?? null);
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', "Klaim {$updated->claim_number} berhasil dibatalkan.");
    }

    public function resubmit(Request $request, ExpenseClaim $claim): JsonResponse|RedirectResponse
    {
        Gate::authorize('resubmit', $claim);

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'max:60'],
            'expense_account' => ['nullable', 'string', 'max:60'],
            'claim_date' => ['nullable', 'date'],
            'cash_advance_amount' => ['nullable', 'numeric', 'min:0'],
            'actual_amount' => ['nullable', 'numeric', 'min:0'],
            'resubmit_note' => ['nullable', 'string', 'max:500'],
            'items' => ['nullable', 'array'],
            'items.*.description' => ['required_with:items', 'string', 'max:200'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.amount' => ['nullable', 'numeric', 'min:0'],
            'receipts' => ['nullable', 'array'],
            'receipts.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $files = $request->file('receipts', []);
            if (! is_array($files)) {
                $files = [$files];
            }

            $updated = $this->expenseClaimService->resubmit(
                $actor,
                $claim,
                $validated,
                array_values(array_filter($files)),
            );
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', "Klaim {$updated->claim_number} berhasil diajukan ulang.");
    }

    public function uploadReceipts(Request $request, ExpenseClaim $claim): JsonResponse|RedirectResponse
    {
        Gate::authorize('uploadReceipt', $claim);

        $request->validate([
            'receipts' => ['required', 'array', 'min:1'],
            'receipts.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $files = $request->file('receipts', []);
            $updated = $this->expenseClaimService->uploadAdditionalReceipts($actor, $claim, array_values($files));
        } catch (DomainException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', 'Lampiran tanda terima tambahan berhasil diunggah.');
    }

    public function verifyReceipt(VerifyReceiptRequest $request, ExpenseReceipt $receipt): JsonResponse|RedirectResponse
    {
        Gate::authorize('verifyAsAccounting', $receipt->claim);

        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();

        $updated = $this->expenseClaimService->verifyReceipt(
            $actor,
            $receipt,
            ReceiptVerificationStatus::from((string) $validated['verification_status']),
            $validated['verification_note'] ?? null,
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', 'Status verifikasi kuitansi diperbarui.');
    }

    public function downloadReceipt(ExpenseReceipt $receipt): StreamedResponse
    {
        Gate::authorize('view', $receipt->claim);

        if (! Storage::disk('local')->exists($receipt->file_path)) {
            abort(404, 'Berkas tanda terima tidak ditemukan.');
        }

        return Storage::disk('local')->response($receipt->file_path, $receipt->original_name);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function expenseAccountOptions(): array
    {
        return [
            ['value' => '6100-OPERASIONAL', 'label' => '6100 - Biaya Operasional Umum'],
            ['value' => '6200-PERJALANAN_DINAS', 'label' => '6200 - Biaya Perjalanan Dinas'],
            ['value' => '6300-TRANSPORTASI', 'label' => '6300 - Biaya Transportasi & BBM'],
            ['value' => '6400-KONSUMSI_RAPAT', 'label' => '6400 - Konsumsi & Jamuan'],
            ['value' => '6500-PERLENGKAPAN_KANTOR', 'label' => '6500 - Perlengkapan & ATK'],
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function categoryOptions(): array
    {
        return [
            ['value' => 'TRANSPORT', 'label' => 'Transportasi / Tol / BBM'],
            ['value' => 'MEALS', 'label' => 'Konsumsi & Uang Makan'],
            ['value' => 'ACCOMMODATION', 'label' => 'Akomodasi / Hotel'],
            ['value' => 'SUPPLIES', 'label' => 'Perlengkapan & Material'],
            ['value' => 'CLIENT_ENTERTAINMENT', 'label' => 'Jamuan Klien'],
            ['value' => 'OTHER', 'label' => 'Pengeluaran Lainnya'],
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
