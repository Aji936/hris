<?php

declare(strict_types=1);

namespace App\Modules\Expense\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\CoreHR\Models\Department;
use App\Modules\Expense\Enums\DisbursementType;
use App\Modules\Expense\Enums\SettlementStatus;
use App\Modules\Expense\Models\PaymentDisbursement;
use App\Modules\Expense\Models\Settlement;
use App\Modules\Expense\Requests\RecordDisbursementRequest;
use App\Modules\Expense\Services\SettlementPaymentService;
use App\Shared\Exceptions\DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SettlementController extends Controller
{
    public function __construct(
        private readonly SettlementPaymentService $settlementPaymentService,
    ) {}

    public function index(Request $request): JsonResponse|InertiaResponse
    {
        Gate::authorize('viewAny', Settlement::class);

        $query = $this->filteredSettlementQuery($request)
            ->with([
                'claim.department',
                'claim.relatedAdvance',
                'claim.receipts',
                'employee.department',
                'disbursements.processor',
            ])
            ->latest('id');

        $settlements = $query->paginate(20)->withQueryString();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $settlements]);
        }

        $statusCounts = Settlement::query()
            ->selectRaw('status, COUNT(*) as total, COALESCE(SUM(payable_amount - paid_amount), 0) as outstanding_total')
            ->groupBy('status')
            ->get()
            ->mapWithKeys(static fn ($row): array => [
                (string) ($row->status instanceof SettlementStatus ? $row->status->value : $row->status) => [
                    'count' => (int) $row->total,
                    'outstanding' => (string) $row->outstanding_total,
                ],
            ])
            ->all();

        return Inertia::render('Expense/Settlements/Index', [
            'settlements' => $settlements,
            'statusCounts' => $statusCounts,
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'expenseAccounts' => ExpenseClaimController::expenseAccountOptions(),
            'disbursementTypes' => array_map(
                static fn (DisbursementType $t): array => ['value' => $t->value, 'label' => $t->label()],
                DisbursementType::cases(),
            ),
            'filters' => $request->only(['status', 'month', 'department_id', 'expense_account', 'search']),
        ]);
    }

    public function disburse(RecordDisbursementRequest $request, Settlement $settlement): JsonResponse|RedirectResponse
    {
        Gate::authorize('manage', $settlement);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $disbursement = $this->settlementPaymentService->recordDisbursement(
                $actor,
                $settlement,
                $request->validated(),
            );
        } catch (DomainException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $disbursement], 201);
        }

        return back()->with('success', "Transaksi {$disbursement->disbursement_number} berhasil dicatat.");
    }

    public function completeDisbursement(Request $request, PaymentDisbursement $disbursement): JsonResponse|RedirectResponse
    {
        Gate::authorize('manage', $disbursement->settlement);

        $validated = $request->validate([
            'reference_no' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $updated = $this->settlementPaymentService->completeScheduledDisbursement($actor, $disbursement, $validated);
        } catch (DomainException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', "Pembayaran {$updated->disbursement_number} ditandai selesai.");
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        Gate::authorize('export', Settlement::class);

        $rows = $this->filteredSettlementQuery($request)
            ->with(['claim.department', 'employee.department'])
            ->orderBy('settlements.id')
            ->get();

        $monthLabel = trim((string) $request->string('month')) ?: now()->format('Y-m');
        $filename = "accounting-settlements-{$monthLabel}.csv";

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            // UTF-8 BOM for Microsoft Excel compatibility
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'No. Settlement',
                'No. Klaim',
                'Tanggal Klaim',
                'NIK Karyawan',
                'Nama Karyawan',
                'Departemen',
                'Jenis Pengajuan',
                'Kategori',
                'Akun Biaya',
                'Uang Muka (IDR)',
                'Biaya Aktual (IDR)',
                'Selisih (IDR)',
                'Tagihan Dibayarkan (IDR)',
                'Sudah Dibayar (IDR)',
                'Pengembalian Uang Muka (IDR)',
                'Status Settlement',
                'Metode Pembayaran Terakhir',
                'Tanggal Selesai',
            ]);

            foreach ($rows as $settlement) {
                $claim = $settlement->claim;
                $emp = $settlement->employee;

                fputcsv($handle, [
                    $settlement->settlement_number,
                    $claim?->claim_number ?? '-',
                    $claim?->claim_date?->toDateString() ?? '-',
                    $emp?->employee_code ?? '-',
                    $emp?->full_name ?? '-',
                    $claim?->department?->name ?? $emp?->department?->name ?? '-',
                    $claim?->claim_type?->label() ?? '-',
                    $claim?->category ?? '-',
                    $claim?->expense_account ?? '-',
                    (string) $settlement->cash_advance_amount,
                    (string) $settlement->actual_expense_amount,
                    (string) $settlement->difference_amount,
                    (string) $settlement->payable_amount,
                    (string) $settlement->paid_amount,
                    (string) $settlement->refunded_amount,
                    $settlement->status->label(),
                    $settlement->last_payment_method ?? '-',
                    $settlement->settled_at?->format('Y-m-d H:i:s') ?? '-',
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function filteredSettlementQuery(Request $request): Builder
    {
        $query = Settlement::query();

        if ($request->filled('status')) {
            $query->where('status', (string) $request->string('status'));
        }

        if ($request->filled('month')) {
            $month = trim((string) $request->string('month'));
            if (preg_match('/^(\d{4})-(\d{2})$/', $month, $m) === 1) {
                $query->whereHas('claim', static function (Builder $q) use ($m): void {
                    $q->whereYear('claim_date', (int) $m[1])
                        ->whereMonth('claim_date', (int) $m[2]);
                });
            }
        }

        if ($request->filled('department_id')) {
            $deptId = (int) $request->integer('department_id');
            $query->whereHas('claim', static fn (Builder $q) => $q->where('department_id', $deptId));
        }

        if ($request->filled('expense_account')) {
            $account = (string) $request->string('expense_account');
            $query->whereHas('claim', static fn (Builder $q) => $q->where('expense_account', $account));
        }

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->string('search')).'%';
            $query->where(function (Builder $q) use ($term): void {
                $q->where('settlement_number', 'like', $term)
                    ->orWhereHas('claim', static fn (Builder $c) => $c->where('claim_number', 'like', $term)->orWhere('title', 'like', $term))
                    ->orWhereHas('employee', static fn (Builder $e) => $e->where('full_name', 'like', $term));
            });
        }

        return $query;
    }
}
