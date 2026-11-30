<?php

declare(strict_types=1);

namespace App\Modules\Expense\Services;

use App\Models\User;
use App\Modules\Expense\Enums\DisbursementType;
use App\Modules\Expense\Enums\ExpenseClaimType;
use App\Modules\Expense\Enums\SettlementStatus;
use App\Modules\Expense\Models\ExpenseClaim;
use App\Modules\Expense\Models\PaymentDisbursement;
use App\Modules\Expense\Models\Settlement;
use App\Modules\RBAC\Services\AuditLogService;
use App\Shared\Exceptions\DomainException;
use App\Shared\Support\MoneyHelper;
use Illuminate\Support\Facades\DB;

class SettlementPaymentService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    public function createOrSyncFromApprovedClaim(ExpenseClaim $claim, User $actor): Settlement
    {
        return DB::transaction(function () use ($claim, $actor): Settlement {
            $existing = Settlement::query()->where('expense_claim_id', $claim->id)->first();
            if ($existing !== null) {
                return $existing;
            }

            $cashAdvance = MoneyHelper::normalize((string) $claim->cash_advance_amount);
            $actualExpense = MoneyHelper::normalize((string) $claim->actual_amount);
            $difference = MoneyHelper::normalize((string) $claim->difference_amount);

            [$initialStatus, $payableAmount] = $this->resolveInitialSettlementState($claim->claim_type, $cashAdvance, $actualExpense, $difference);

            $settlement = Settlement::query()->create([
                'settlement_number' => $this->generateSettlementNumber(),
                'expense_claim_id' => $claim->id,
                'employee_id' => $claim->employee_id,
                'status' => $initialStatus,
                'cash_advance_amount' => $cashAdvance,
                'actual_expense_amount' => $actualExpense,
                'difference_amount' => $difference,
                'payable_amount' => $payableAmount,
                'paid_amount' => '0.00',
                'refunded_amount' => '0.00',
                'settled_at' => $initialStatus === SettlementStatus::SETTLED ? now() : null,
            ]);

            $this->auditLogService->record('settlement.created', $settlement, null, [
                'settlement_number' => $settlement->settlement_number,
                'status' => $settlement->status->value,
                'payable_amount' => $settlement->payable_amount,
                'difference_amount' => $settlement->difference_amount,
            ], $actor->id);

            return $settlement;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordDisbursement(User $actor, Settlement $settlement, array $data): PaymentDisbursement
    {
        return DB::transaction(function () use ($actor, $settlement, $data): PaymentDisbursement {
            /** @var Settlement $locked */
            $locked = Settlement::query()->with('claim')->lockForUpdate()->findOrFail($settlement->id);

            if ($locked->status === SettlementStatus::SETTLED) {
                throw new DomainException('Settlement ini sudah berstatus Selesai (Lunas).');
            }

            $type = DisbursementType::from((string) $data['disbursement_type']);
            $amount = MoneyHelper::normalize((string) $data['amount']);

            if (MoneyHelper::compare($amount, '0.00') <= 0) {
                throw new DomainException('Nominal pembayaran / pengembalian harus lebih besar dari 0.');
            }

            if ($type === DisbursementType::ADVANCE_REFUND) {
                if (MoneyHelper::compare((string) $locked->difference_amount, '0.00') >= 0) {
                    throw new DomainException('Pengembalian uang muka hanya berlaku untuk selisih lebih bayar (Actual < Cash Advance).');
                }
                $expectedRefund = MoneyHelper::sub('0.00', (string) $locked->difference_amount);
                $remainingRefund = MoneyHelper::sub($expectedRefund, (string) $locked->refunded_amount);
                if (MoneyHelper::compare($amount, $remainingRefund) > 0) {
                    throw new DomainException('Nominal pengembalian melebihi sisa selisih uang muka yang wajib dikembalikan.');
                }
            } else {
                $remainingPayable = MoneyHelper::sub((string) $locked->payable_amount, (string) $locked->paid_amount);
                if (MoneyHelper::compare($amount, $remainingPayable) > 0) {
                    throw new DomainException('Nominal pembayaran melebihi sisa tagihan yang harus dibayarkan.');
                }
            }

            $isCompleted = $type !== DisbursementType::BANK_TRANSFER_SCHEDULED;
            $disbursement = PaymentDisbursement::query()->create([
                'disbursement_number' => $this->generateDisbursementNumber(),
                'settlement_id' => $locked->id,
                'disbursement_type' => $type,
                'status' => $isCompleted ? 'COMPLETED' : 'SCHEDULED',
                'amount' => $amount,
                'scheduled_date' => $data['scheduled_date'] ?? now()->toDateString(),
                'paid_at' => $isCompleted ? now() : null,
                'bank_name' => isset($data['bank_name']) ? trim((string) $data['bank_name']) : null,
                'bank_account_number' => isset($data['bank_account_number']) ? trim((string) $data['bank_account_number']) : null,
                'bank_account_holder' => isset($data['bank_account_holder']) ? trim((string) $data['bank_account_holder']) : null,
                'reference_no' => isset($data['reference_no']) ? trim((string) $data['reference_no']) : null,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
                'processed_by' => $actor->id,
            ]);

            $oldStatus = $locked->status->value;
            $locked->last_payment_method = $type->value;

            if ($isCompleted) {
                if ($type === DisbursementType::ADVANCE_REFUND) {
                    $locked->refunded_amount = MoneyHelper::add((string) $locked->refunded_amount, $amount);
                } else {
                    $locked->paid_amount = MoneyHelper::add((string) $locked->paid_amount, $amount);
                }
            }

            $this->refreshSettlementStatus($locked);

            $this->auditLogService->record('settlement.disbursement_recorded', $locked, ['status' => $oldStatus], [
                'disbursement_number' => $disbursement->disbursement_number,
                'disbursement_type' => $type->value,
                'disbursement_status' => $disbursement->status,
                'amount' => $amount,
                'settlement_status' => $locked->status->value,
            ], $actor->id);

            return $disbursement->fresh(['settlement', 'processor']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function completeScheduledDisbursement(User $actor, PaymentDisbursement $disbursement, array $data = []): PaymentDisbursement
    {
        return DB::transaction(function () use ($actor, $disbursement, $data): PaymentDisbursement {
            /** @var PaymentDisbursement $lockedDisb */
            $lockedDisb = PaymentDisbursement::query()->with('settlement')->lockForUpdate()->findOrFail($disbursement->id);

            if ($lockedDisb->status !== 'SCHEDULED') {
                throw new DomainException('Hanya transfer bank terjadwal yang dapat ditandai selesai.');
            }

            /** @var Settlement $lockedSettlement */
            $lockedSettlement = Settlement::query()->lockForUpdate()->findOrFail($lockedDisb->settlement_id);
            $oldStatus = $lockedSettlement->status->value;

            $lockedDisb->disbursement_type = DisbursementType::BANK_TRANSFER_COMPLETED;
            $lockedDisb->status = 'COMPLETED';
            $lockedDisb->paid_at = now();
            if (! empty($data['reference_no'])) {
                $lockedDisb->reference_no = trim((string) $data['reference_no']);
            }
            if (! empty($data['notes'])) {
                $lockedDisb->notes = trim((string) $data['notes']);
            }
            $lockedDisb->processed_by = $actor->id;
            $lockedDisb->save();

            $lockedSettlement->paid_amount = MoneyHelper::add((string) $lockedSettlement->paid_amount, (string) $lockedDisb->amount);
            $lockedSettlement->last_payment_method = DisbursementType::BANK_TRANSFER_COMPLETED->value;
            $this->refreshSettlementStatus($lockedSettlement);

            $this->auditLogService->record('settlement.disbursement_completed', $lockedSettlement, ['status' => $oldStatus], [
                'disbursement_number' => $lockedDisb->disbursement_number,
                'paid_amount' => $lockedSettlement->paid_amount,
                'settlement_status' => $lockedSettlement->status->value,
            ], $actor->id);

            return $lockedDisb->fresh(['settlement', 'processor']);
        });
    }

    private function refreshSettlementStatus(Settlement $settlement): void
    {
        $isRefundScenario = MoneyHelper::compare((string) $settlement->difference_amount, '0.00') < 0
            && $settlement->claim?->claim_type === ExpenseClaimType::ADVANCE_SETTLEMENT;

        if ($isRefundScenario) {
            $requiredRefund = MoneyHelper::sub('0.00', (string) $settlement->difference_amount);
            if (MoneyHelper::compare((string) $settlement->refunded_amount, $requiredRefund) >= 0) {
                $settlement->status = SettlementStatus::SETTLED;
                $settlement->settled_at = now();
            } else {
                $settlement->status = MoneyHelper::compare((string) $settlement->refunded_amount, '0.00') > 0
                    ? SettlementStatus::PROCESSING
                    : SettlementStatus::DIFFERENCE;
            }
            $settlement->save();

            return;
        }

        if (MoneyHelper::compare((string) $settlement->paid_amount, (string) $settlement->payable_amount) >= 0) {
            $settlement->status = SettlementStatus::SETTLED;
            $settlement->settled_at = now();
        } else {
            $settlement->status = SettlementStatus::PROCESSING;
        }

        $settlement->save();
    }

    /**
     * @return array{0: SettlementStatus, 1: string}
     */
    private function resolveInitialSettlementState(
        ExpenseClaimType $claimType,
        string $cashAdvance,
        string $actualExpense,
        string $difference,
    ): array {
        if ($claimType === ExpenseClaimType::CASH_ADVANCE) {
            return [SettlementStatus::UNPAID, $cashAdvance];
        }

        if ($claimType === ExpenseClaimType::ADVANCE_SETTLEMENT) {
            $cmp = MoneyHelper::compare($difference, '0.00');
            if ($cmp === 0) {
                return [SettlementStatus::SETTLED, '0.00'];
            }
            if ($cmp > 0) {
                // Employee spent more than advance -> company pays difference
                return [SettlementStatus::DIFFERENCE, $difference];
            }

            // Employee spent less than advance -> employee refunds abs(difference)
            return [SettlementStatus::DIFFERENCE, '0.00'];
        }

        if (MoneyHelper::compare($actualExpense, '0.00') <= 0) {
            return [SettlementStatus::SETTLED, '0.00'];
        }

        return [SettlementStatus::UNPAID, $actualExpense];
    }

    private function generateSettlementNumber(): string
    {
        $prefix = 'STL-'.now()->format('Ym').'-';
        $latest = Settlement::withTrashed()
            ->where('settlement_number', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('settlement_number');

        $sequence = 1;
        if (is_string($latest) && preg_match('/-(\d+)$/', $latest, $matches) === 1) {
            $sequence = ((int) $matches[1]) + 1;
        }

        return $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    private function generateDisbursementNumber(): string
    {
        $prefix = 'PAY-'.now()->format('Ym').'-';
        $latest = PaymentDisbursement::withTrashed()
            ->where('disbursement_number', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('disbursement_number');

        $sequence = 1;
        if (is_string($latest) && preg_match('/-(\d+)$/', $latest, $matches) === 1) {
            $sequence = ((int) $matches[1]) + 1;
        }

        return $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }
}
