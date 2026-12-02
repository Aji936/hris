<?php

declare(strict_types=1);

namespace App\Modules\Expense\Services;

use App\Models\User;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\Expense\Enums\ExpenseClaimStatus;
use App\Modules\Expense\Enums\ExpenseClaimType;
use App\Modules\Expense\Enums\ReceiptVerificationStatus;
use App\Modules\Expense\Models\ExpenseClaim;
use App\Modules\Expense\Models\ExpenseClaimItem;
use App\Modules\Expense\Models\ExpenseReceipt;
use App\Modules\RBAC\Enums\RoleName;
use App\Modules\RBAC\Services\AuditLogService;
use App\Shared\Exceptions\DomainException;
use App\Shared\Support\MoneyHelper;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ExpenseClaimService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly SettlementPaymentService $settlementPaymentService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  list<UploadedFile>  $files
     */
    public function submit(User $actor, Employee $employee, array $data, array $files = []): ExpenseClaim
    {
        return DB::transaction(function () use ($actor, $employee, $data, $files): ExpenseClaim {
            $claimType = ExpenseClaimType::from((string) $data['claim_type']);
            $items = is_array($data['items'] ?? null) ? $data['items'] : [];

            $relatedAdvance = $this->resolveRelatedAdvance($employee, $claimType, $data['related_advance_id'] ?? null);
            $amounts = $this->calculateClaimAmounts($claimType, $data, $items, $relatedAdvance);

            $initialStatus = $this->determineInitialStatus($employee);
            $claimDate = Carbon::parse((string) $data['claim_date'])->toDateString();

            $claim = ExpenseClaim::query()->create([
                'claim_number' => $this->generateClaimNumber(),
                'employee_id' => $employee->id,
                'department_id' => $employee->department_id,
                'related_advance_id' => $relatedAdvance?->id,
                'claim_type' => $claimType,
                'category' => (string) $data['category'],
                'expense_account' => (string) ($data['expense_account'] ?? '6100-OPERASIONAL'),
                'title' => trim((string) $data['title']),
                'description' => isset($data['description']) ? trim((string) $data['description']) : null,
                'claim_date' => $claimDate,
                'period_start' => $data['period_start'] ?? null,
                'period_end' => $data['period_end'] ?? null,
                'destination' => isset($data['destination']) ? trim((string) $data['destination']) : null,
                'currency' => 'IDR',
                'cash_advance_amount' => $amounts['cash_advance_amount'],
                'actual_amount' => $amounts['actual_amount'],
                'difference_amount' => $amounts['difference_amount'],
                'status' => $initialStatus,
                'receipt_status' => count($files) > 0
                    ? ReceiptVerificationStatus::PENDING
                    : ($claimType === ExpenseClaimType::CASH_ADVANCE
                        ? ReceiptVerificationStatus::COMPLETE
                        : ReceiptVerificationStatus::PENDING),
                'revision_count' => 0,
                'revision_history' => [
                    [
                        'action' => 'SUBMITTED',
                        'actor_id' => $actor->id,
                        'actor_name' => $actor->name,
                        'status' => $initialStatus->value,
                        'note' => null,
                        'timestamp' => now()->toIso8601String(),
                    ],
                ],
                'submitted_at' => now(),
            ]);

            $this->syncItems($claim, $items, $claimDate, (string) $data['category'], (string) ($data['expense_account'] ?? '6100-OPERASIONAL'), $amounts['actual_amount']);
            $this->storeUploadedReceipts($claim, $actor, $files, $claimDate, $amounts['actual_amount']);

            $claim->refresh();
            $this->auditLogService->record('expense_claim.submitted', $claim, null, [
                'claim_number' => $claim->claim_number,
                'claim_type' => $claim->claim_type->value,
                'cash_advance_amount' => $claim->cash_advance_amount,
                'actual_amount' => $claim->actual_amount,
                'difference_amount' => $claim->difference_amount,
                'status' => $claim->status->value,
            ], $actor->id);

            return $claim->load(['employee.department', 'relatedAdvance', 'items', 'receipts', 'settlement.disbursements']);
        });
    }

    public function approve(User $actor, ExpenseClaim $claim, ?string $note = null, bool $isManagerStage = false, bool $isAccountingStage = false): ExpenseClaim
    {
        return DB::transaction(function () use ($actor, $claim, $note, $isManagerStage, $isAccountingStage): ExpenseClaim {
            /** @var ExpenseClaim $locked */
            $locked = ExpenseClaim::query()->with(['employee.department', 'receipts'])->lockForUpdate()->findOrFail($claim->id);
            $oldStatus = $locked->status->value;

            if ($locked->status === ExpenseClaimStatus::PENDING_MANAGER) {
                if (! $isManagerStage) {
                    throw new DomainException('Klaim masih menunggu persetujuan Atasan terlebih dahulu.');
                }

                $locked->manager_approver_id = $actor->id;
                $locked->manager_approved_at = now();
                $locked->status = ExpenseClaimStatus::PENDING_ACCOUNTING;
                $locked->revision_history = $this->appendRevisionHistory(
                    $locked->revision_history ?? [],
                    'MANAGER_APPROVED',
                    $actor,
                    $locked->status->value,
                    $note,
                );
                $locked->save();

                $this->auditLogService->record('expense_claim.manager_approved', $locked, ['status' => $oldStatus], [
                    'status' => $locked->status->value,
                    'note' => $note,
                ], $actor->id);

                return $locked->fresh(['employee.department', 'relatedAdvance', 'items', 'receipts', 'settlement.disbursements']);
            }

            if ($locked->status === ExpenseClaimStatus::PENDING_ACCOUNTING) {
                if (! $isAccountingStage) {
                    throw new DomainException('Klaim menunggu verifikasi dan persetujuan Accounting.');
                }

                $hasInvalidReceipt = $locked->receipts->contains(
                    static fn (ExpenseReceipt $receipt): bool => in_array(
                        $receipt->verification_status,
                        [ReceiptVerificationStatus::BLURRY_DAMAGED, ReceiptVerificationStatus::RESUBMIT_REQUIRED],
                        true,
                    ),
                );

                if ($hasInvalidReceipt) {
                    throw new DomainException('Kuitansi masih berstatus Rusak/Buram atau Minta Kirim Ulang. Kembalikan klaim atau verifikasi ulang kuitansi.');
                }

                $locked->accounting_approver_id = $actor->id;
                $locked->accounting_approved_at = now();
                if ($note !== null && trim($note) !== '') {
                    $locked->accounting_notes = trim($note);
                }
                $locked->status = ExpenseClaimStatus::APPROVED;
                $locked->revision_history = $this->appendRevisionHistory(
                    $locked->revision_history ?? [],
                    'ACCOUNTING_APPROVED',
                    $actor,
                    $locked->status->value,
                    $note,
                );
                $locked->save();

                $this->settlementPaymentService->createOrSyncFromApprovedClaim($locked, $actor);

                $this->auditLogService->record('expense_claim.accounting_approved', $locked, ['status' => $oldStatus], [
                    'status' => $locked->status->value,
                    'note' => $note,
                ], $actor->id);

                return $locked->fresh(['employee.department', 'relatedAdvance', 'items', 'receipts', 'settlement.disbursements']);
            }

            throw new DomainException('Status klaim saat ini tidak dapat disetujui.');
        });
    }

    public function returnForRevision(User $actor, ExpenseClaim $claim, string $reason): ExpenseClaim
    {
        return DB::transaction(function () use ($actor, $claim, $reason): ExpenseClaim {
            /** @var ExpenseClaim $locked */
            $locked = ExpenseClaim::query()->lockForUpdate()->findOrFail($claim->id);

            if (! in_array($locked->status, [ExpenseClaimStatus::PENDING_MANAGER, ExpenseClaimStatus::PENDING_ACCOUNTING], true)) {
                throw new DomainException('Hanya klaim berstatus Menunggu yang dapat dikembalikan untuk revisi.');
            }

            $oldStatus = $locked->status->value;
            $trimmedReason = trim($reason);
            $locked->status = ExpenseClaimStatus::RETURNED;
            $locked->returned_reason = $trimmedReason;
            $locked->revision_count = $locked->revision_count + 1;
            $locked->revision_history = $this->appendRevisionHistory(
                $locked->revision_history ?? [],
                'RETURNED',
                $actor,
                $locked->status->value,
                $trimmedReason,
            );
            $locked->save();

            $this->auditLogService->record('expense_claim.returned', $locked, ['status' => $oldStatus], [
                'status' => $locked->status->value,
                'returned_reason' => $trimmedReason,
                'revision_count' => $locked->revision_count,
            ], $actor->id);

            return $locked->fresh(['employee.department', 'relatedAdvance', 'items', 'receipts', 'settlement.disbursements']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<UploadedFile>  $files
     */
    public function resubmit(User $actor, ExpenseClaim $claim, array $data, array $files = []): ExpenseClaim
    {
        return DB::transaction(function () use ($actor, $claim, $data, $files): ExpenseClaim {
            /** @var ExpenseClaim $locked */
            $locked = ExpenseClaim::query()->with(['employee', 'items', 'receipts'])->lockForUpdate()->findOrFail($claim->id);

            if ($locked->status !== ExpenseClaimStatus::RETURNED) {
                throw new DomainException('Hanya klaim yang dikembalikan yang dapat diajukan ulang.');
            }

            $oldSnapshot = [
                'status' => $locked->status->value,
                'actual_amount' => $locked->actual_amount,
                'cash_advance_amount' => $locked->cash_advance_amount,
                'difference_amount' => $locked->difference_amount,
            ];

            $claimType = isset($data['claim_type'])
                ? ExpenseClaimType::from((string) $data['claim_type'])
                : $locked->claim_type;
            $items = is_array($data['items'] ?? null) ? $data['items'] : [];
            $relatedAdvance = $this->resolveRelatedAdvance(
                $locked->employee,
                $claimType,
                $data['related_advance_id'] ?? $locked->related_advance_id,
            );
            $amounts = $this->calculateClaimAmounts($claimType, array_merge([
                'cash_advance_amount' => $locked->cash_advance_amount,
                'actual_amount' => $locked->actual_amount,
            ], $data), $items, $relatedAdvance);

            $claimDate = isset($data['claim_date'])
                ? Carbon::parse((string) $data['claim_date'])->toDateString()
                : $locked->claim_date->toDateString();
            $category = (string) ($data['category'] ?? $locked->category);
            $expenseAccount = (string) ($data['expense_account'] ?? $locked->expense_account);

            $nextStatus = $this->determineInitialStatus($locked->employee);

            $locked->fill([
                'claim_type' => $claimType,
                'related_advance_id' => $relatedAdvance?->id,
                'category' => $category,
                'expense_account' => $expenseAccount,
                'title' => trim((string) ($data['title'] ?? $locked->title)),
                'description' => isset($data['description']) ? trim((string) $data['description']) : $locked->description,
                'claim_date' => $claimDate,
                'period_start' => $data['period_start'] ?? $locked->period_start?->toDateString(),
                'period_end' => $data['period_end'] ?? $locked->period_end?->toDateString(),
                'destination' => isset($data['destination']) ? trim((string) $data['destination']) : $locked->destination,
                'cash_advance_amount' => $amounts['cash_advance_amount'],
                'actual_amount' => $amounts['actual_amount'],
                'difference_amount' => $amounts['difference_amount'],
                'status' => $nextStatus,
                'manager_approver_id' => null,
                'manager_approved_at' => null,
                'returned_reason' => null,
                'submitted_at' => now(),
            ]);

            if (count($files) > 0) {
                $locked->receipt_status = ReceiptVerificationStatus::PENDING;
            }

            $locked->revision_history = $this->appendRevisionHistory(
                $locked->revision_history ?? [],
                'RESUBMITTED',
                $actor,
                $nextStatus->value,
                isset($data['resubmit_note']) ? trim((string) $data['resubmit_note']) : null,
            );
            $locked->save();

            if (count($items) > 0) {
                $locked->items()->delete();
                $this->syncItems($locked, $items, $claimDate, $category, $expenseAccount, $amounts['actual_amount']);
            }

            if (count($files) > 0) {
                $this->storeUploadedReceipts($locked, $actor, $files, $claimDate, $amounts['actual_amount']);
            }

            $this->recomputeAggregateReceiptStatus($locked->fresh('receipts'));

            $this->auditLogService->record('expense_claim.resubmitted', $locked, $oldSnapshot, [
                'status' => $locked->status->value,
                'actual_amount' => $locked->actual_amount,
                'difference_amount' => $locked->difference_amount,
            ], $actor->id);

            return $locked->fresh(['employee.department', 'relatedAdvance', 'items', 'receipts', 'settlement.disbursements']);
        });
    }

    public function reject(User $actor, ExpenseClaim $claim, string $reason): ExpenseClaim
    {
        return DB::transaction(function () use ($actor, $claim, $reason): ExpenseClaim {
            /** @var ExpenseClaim $locked */
            $locked = ExpenseClaim::query()->lockForUpdate()->findOrFail($claim->id);

            if (! in_array($locked->status, [ExpenseClaimStatus::PENDING_MANAGER, ExpenseClaimStatus::PENDING_ACCOUNTING], true)) {
                throw new DomainException('Klaim pada status ini tidak dapat ditolak.');
            }

            $oldStatus = $locked->status->value;
            $trimmedReason = trim($reason);
            $locked->status = ExpenseClaimStatus::REJECTED;
            $locked->rejection_reason = $trimmedReason;
            $locked->revision_history = $this->appendRevisionHistory(
                $locked->revision_history ?? [],
                'REJECTED',
                $actor,
                $locked->status->value,
                $trimmedReason,
            );
            $locked->save();

            $this->auditLogService->record('expense_claim.rejected', $locked, ['status' => $oldStatus], [
                'status' => $locked->status->value,
                'rejection_reason' => $trimmedReason,
            ], $actor->id);

            return $locked->fresh(['employee.department', 'relatedAdvance', 'items', 'receipts', 'settlement.disbursements']);
        });
    }

    public function cancel(User $actor, ExpenseClaim $claim, ?string $reason = null): ExpenseClaim
    {
        return DB::transaction(function () use ($actor, $claim, $reason): ExpenseClaim {
            /** @var ExpenseClaim $locked */
            $locked = ExpenseClaim::query()->lockForUpdate()->findOrFail($claim->id);

            if (! in_array($locked->status, [ExpenseClaimStatus::PENDING_MANAGER, ExpenseClaimStatus::PENDING_ACCOUNTING, ExpenseClaimStatus::RETURNED], true)) {
                throw new DomainException('Klaim yang sudah disetujui, ditolak, atau dibatalkan tidak dapat dibatalkan.');
            }

            $oldStatus = $locked->status->value;
            $locked->status = ExpenseClaimStatus::CANCELLED;
            $locked->cancelled_at = now();
            $locked->revision_history = $this->appendRevisionHistory(
                $locked->revision_history ?? [],
                'CANCELLED',
                $actor,
                $locked->status->value,
                $reason,
            );
            $locked->save();

            $this->auditLogService->record('expense_claim.cancelled', $locked, ['status' => $oldStatus], [
                'status' => $locked->status->value,
                'reason' => $reason,
            ], $actor->id);

            return $locked->fresh(['employee.department', 'relatedAdvance', 'items', 'receipts', 'settlement.disbursements']);
        });
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    public function uploadAdditionalReceipts(User $actor, ExpenseClaim $claim, array $files): ExpenseClaim
    {
        return DB::transaction(function () use ($actor, $claim, $files): ExpenseClaim {
            /** @var ExpenseClaim $locked */
            $locked = ExpenseClaim::query()->lockForUpdate()->findOrFail($claim->id);

            $this->storeUploadedReceipts($locked, $actor, $files, $locked->claim_date->toDateString(), (string) $locked->actual_amount);
            $this->recomputeAggregateReceiptStatus($locked->fresh('receipts'));

            $this->auditLogService->record('expense_claim.receipts_uploaded', $locked, null, [
                'uploaded_count' => count($files),
            ], $actor->id);

            return $locked->fresh(['employee.department', 'relatedAdvance', 'items', 'receipts', 'settlement.disbursements']);
        });
    }

    public function verifyReceipt(
        User $actor,
        ExpenseReceipt $receipt,
        ReceiptVerificationStatus $status,
        ?string $note = null,
    ): ExpenseReceipt {
        return DB::transaction(function () use ($actor, $receipt, $status, $note): ExpenseReceipt {
            /** @var ExpenseReceipt $locked */
            $locked = ExpenseReceipt::query()->with('claim.receipts')->lockForUpdate()->findOrFail($receipt->id);
            $oldStatus = $locked->verification_status->value;

            $locked->verification_status = $status;
            $locked->verification_note = $note !== null && trim($note) !== '' ? trim($note) : null;
            $locked->verified_by = $actor->id;
            $locked->verified_at = now();
            $locked->save();

            $this->recomputeAggregateReceiptStatus($locked->claim->fresh('receipts'));

            $this->auditLogService->record('expense_receipt.verified', $locked, ['verification_status' => $oldStatus], [
                'verification_status' => $status->value,
                'verification_note' => $locked->verification_note,
            ], $actor->id);

            return $locked->fresh(['verifier']);
        });
    }

    private function resolveRelatedAdvance(Employee $employee, ExpenseClaimType $claimType, mixed $relatedAdvanceId): ?ExpenseClaim
    {
        if (! $relatedAdvanceId) {
            return null;
        }

        /** @var ExpenseClaim|null $advance */
        $advance = ExpenseClaim::query()->find((int) $relatedAdvanceId);

        if ($advance === null) {
            throw new DomainException('Referensi Cash Advance / Klaim terkait tidak ditemukan.');
        }

        if ((int) $advance->employee_id !== (int) $employee->id) {
            throw new DomainException('Klaim uang muka yang ditautkan harus milik karyawan yang sama.');
        }

        if ($claimType === ExpenseClaimType::ADVANCE_SETTLEMENT && $advance->claim_type !== ExpenseClaimType::CASH_ADVANCE) {
            throw new DomainException('Penyelesaian Uang Muka hanya dapat ditautkan ke pengajuan Cash Advance.');
        }

        if ($claimType === ExpenseClaimType::ADVANCE_SETTLEMENT && $advance->status !== ExpenseClaimStatus::APPROVED) {
            throw new DomainException('Cash Advance yang dipilih belum disetujui Accounting.');
        }

        return $advance;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $items
     * @return array{cash_advance_amount: string, actual_amount: string, difference_amount: string}
     */
    private function calculateClaimAmounts(
        ExpenseClaimType $claimType,
        array $data,
        array $items,
        ?ExpenseClaim $relatedAdvance,
    ): array {
        $itemsTotal = '0.00';
        foreach ($items as $item) {
            $qty = MoneyHelper::normalize((string) ($item['quantity'] ?? '1'));
            $unitPrice = MoneyHelper::normalize((string) ($item['unit_price'] ?? ($item['amount'] ?? '0')));
            $lineAmount = isset($item['amount']) && is_numeric((string) $item['amount'])
                ? MoneyHelper::normalize((string) $item['amount'])
                : MoneyHelper::mul($qty, $unitPrice);

            $itemsTotal = MoneyHelper::add($itemsTotal, $lineAmount);
        }

        $providedActual = isset($data['actual_amount']) && is_numeric((string) $data['actual_amount'])
            ? MoneyHelper::normalize((string) $data['actual_amount'])
            : '0.00';
        $actualAmount = MoneyHelper::compare($itemsTotal, '0.00') > 0 ? $itemsTotal : $providedActual;

        $cashAdvanceAmount = $relatedAdvance !== null
            ? MoneyHelper::normalize((string) $relatedAdvance->cash_advance_amount)
            : (isset($data['cash_advance_amount']) && is_numeric((string) $data['cash_advance_amount'])
                ? MoneyHelper::normalize((string) $data['cash_advance_amount'])
                : '0.00');

        if ($claimType === ExpenseClaimType::CASH_ADVANCE) {
            if (MoneyHelper::compare($cashAdvanceAmount, '0.00') <= 0) {
                $cashAdvanceAmount = $actualAmount;
            }
            if (MoneyHelper::compare($cashAdvanceAmount, '0.00') <= 0) {
                throw new DomainException('Nominal Cash Advance harus lebih besar dari 0.');
            }

            return [
                'cash_advance_amount' => $cashAdvanceAmount,
                'actual_amount' => '0.00',
                'difference_amount' => $cashAdvanceAmount,
            ];
        }

        if ($claimType === ExpenseClaimType::ADVANCE_SETTLEMENT) {
            if (MoneyHelper::compare($cashAdvanceAmount, '0.00') <= 0) {
                throw new DomainException('Penyelesaian Uang Muka membutuhkan nominal Cash Advance atau referensi Uang Muka.');
            }

            $difference = MoneyHelper::sub($actualAmount, $cashAdvanceAmount);

            return [
                'cash_advance_amount' => $cashAdvanceAmount,
                'actual_amount' => $actualAmount,
                'difference_amount' => $difference,
            ];
        }

        if ($claimType !== ExpenseClaimType::ADDITIONAL_RECEIPT && MoneyHelper::compare($actualAmount, '0.00') <= 0) {
            throw new DomainException('Nominal klaim pengeluaran harus lebih besar dari 0.');
        }

        return [
            'cash_advance_amount' => '0.00',
            'actual_amount' => $actualAmount,
            'difference_amount' => $actualAmount,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function syncItems(
        ExpenseClaim $claim,
        array $items,
        string $defaultDate,
        string $defaultCategory,
        string $defaultAccount,
        string $fallbackAmount,
    ): void {
        if (count($items) === 0) {
            if (MoneyHelper::compare($fallbackAmount, '0.00') > 0) {
                ExpenseClaimItem::query()->create([
                    'expense_claim_id' => $claim->id,
                    'item_date' => $defaultDate,
                    'category' => $defaultCategory,
                    'expense_account' => $defaultAccount,
                    'description' => $claim->title,
                    'quantity' => '1.00',
                    'unit_price' => $fallbackAmount,
                    'amount' => $fallbackAmount,
                ]);
            }

            return;
        }

        foreach ($items as $item) {
            $qty = MoneyHelper::normalize((string) ($item['quantity'] ?? '1'));
            $unitPrice = MoneyHelper::normalize((string) ($item['unit_price'] ?? ($item['amount'] ?? '0')));
            $lineAmount = isset($item['amount']) && is_numeric((string) $item['amount'])
                ? MoneyHelper::normalize((string) $item['amount'])
                : MoneyHelper::mul($qty, $unitPrice);

            ExpenseClaimItem::query()->create([
                'expense_claim_id' => $claim->id,
                'item_date' => $item['item_date'] ?? $defaultDate,
                'category' => (string) ($item['category'] ?? $defaultCategory),
                'expense_account' => (string) ($item['expense_account'] ?? $defaultAccount),
                'description' => trim((string) $item['description']),
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'amount' => $lineAmount,
                'notes' => isset($item['notes']) ? trim((string) $item['notes']) : null,
            ]);
        }
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    private function storeUploadedReceipts(
        ExpenseClaim $claim,
        User $actor,
        array $files,
        string $defaultDate,
        string $defaultAmount,
    ): void {
        $fileCount = count($files);
        foreach ($files as $index => $file) {
            $path = $file->store("expense-receipts/{$claim->id}", 'local');
            if ($path === false) {
                throw new DomainException('Gagal menyimpan lampiran tanda terima.');
            }

            ExpenseReceipt::query()->create([
                'expense_claim_id' => $claim->id,
                'uploaded_by' => $actor->id,
                'receipt_number' => null,
                'receipt_date' => $defaultDate,
                'amount' => $fileCount === 1 && $index === 0 ? $defaultAmount : '0.00',
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getClientMimeType(),
                'file_size' => (int) ($file->getSize() ?? 0),
                'verification_status' => ReceiptVerificationStatus::PENDING,
            ]);
        }
    }

    private function recomputeAggregateReceiptStatus(ExpenseClaim $claim): void
    {
        $receipts = $claim->receipts;
        if ($receipts->isEmpty()) {
            $next = $claim->claim_type === ExpenseClaimType::CASH_ADVANCE
                ? ReceiptVerificationStatus::COMPLETE
                : ReceiptVerificationStatus::PENDING;
        } elseif ($receipts->contains(static fn (ExpenseReceipt $r): bool => $r->verification_status === ReceiptVerificationStatus::RESUBMIT_REQUIRED)) {
            $next = ReceiptVerificationStatus::RESUBMIT_REQUIRED;
        } elseif ($receipts->contains(static fn (ExpenseReceipt $r): bool => $r->verification_status === ReceiptVerificationStatus::BLURRY_DAMAGED)) {
            $next = ReceiptVerificationStatus::BLURRY_DAMAGED;
        } elseif ($receipts->every(static fn (ExpenseReceipt $r): bool => $r->verification_status === ReceiptVerificationStatus::COMPLETE)) {
            $next = ReceiptVerificationStatus::COMPLETE;
        } else {
            $next = ReceiptVerificationStatus::PENDING;
        }

        if ($claim->receipt_status !== $next) {
            $claim->receipt_status = $next;
            $claim->save();
        }
    }

    private function determineInitialStatus(Employee $employee): ExpenseClaimStatus
    {
        if ($employee->manager_id !== null && $employee->manager?->user_id !== null) {
            return ExpenseClaimStatus::PENDING_MANAGER;
        }

        if ($employee->department_id !== null) {
            $hasDepartmentManager = Employee::query()
                ->where('department_id', $employee->department_id)
                ->where('id', '!=', $employee->id)
                ->whereHas('user.roles', static fn ($q) => $q->where('name', RoleName::MANAGER->value))
                ->exists();

            if ($hasDepartmentManager) {
                return ExpenseClaimStatus::PENDING_MANAGER;
            }
        }

        return ExpenseClaimStatus::PENDING_ACCOUNTING;
    }

    /**
     * @param  list<array<string, mixed>>  $history
     * @return list<array<string, mixed>>
     */
    private function appendRevisionHistory(
        array $history,
        string $action,
        User $actor,
        string $status,
        ?string $note,
    ): array {
        $history[] = [
            'action' => $action,
            'actor_id' => $actor->id,
            'actor_name' => $actor->name,
            'status' => $status,
            'note' => $note,
            'timestamp' => now()->toIso8601String(),
        ];

        return $history;
    }

    private function generateClaimNumber(): string
    {
        $prefix = 'EXP-'.now()->format('Ym').'-';
        $latest = ExpenseClaim::withTrashed()
            ->where('claim_number', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('claim_number');

        $sequence = 1;
        if (is_string($latest) && preg_match('/-(\d+)$/', $latest, $matches) === 1) {
            $sequence = ((int) $matches[1]) + 1;
        }

        return $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }
}
