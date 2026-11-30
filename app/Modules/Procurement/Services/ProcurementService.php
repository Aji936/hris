<?php

declare(strict_types=1);

namespace App\Modules\Procurement\Services;

use App\Models\User;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\Procurement\Enums\PurchaseConditionStatus;
use App\Modules\Procurement\Enums\PurchaseRequestStatus;
use App\Modules\Procurement\Enums\PurchaseRequestType;
use App\Modules\Procurement\Models\PurchaseDelivery;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseReceipt;
use App\Modules\Procurement\Models\PurchaseRequest;
use App\Modules\Procurement\Models\PurchaseRequestItem;
use App\Modules\RBAC\Services\AuditLogService;
use App\Shared\Exceptions\DomainException;
use App\Shared\Support\MoneyHelper;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ProcurementService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function submit(User $actor, Employee $employee, array $data, ?UploadedFile $attachment = null): PurchaseRequest
    {
        return DB::transaction(function () use ($actor, $employee, $data, $attachment): PurchaseRequest {
            $requestType = PurchaseRequestType::from((string) $data['request_type']);
            $items = is_array($data['items'] ?? null) ? $data['items'] : [];
            $relatedRequest = $this->resolveRelatedRequest($employee, $requestType, $data['related_request_id'] ?? null);

            $estimatedTotal = $this->calculateEstimatedTotal($data, $items);
            if ($requestType !== PurchaseRequestType::ORDER_MODIFICATION && MoneyHelper::compare($estimatedTotal, '0.00') <= 0) {
                throw new DomainException('Estimasi total permintaan pembelian harus lebih besar dari 0.');
            }

            $requestNumber = $this->generateSequentialNumber(PurchaseRequest::class, 'request_number', 'PR');
            $attachmentPath = null;
            $attachmentName = null;
            if ($attachment !== null) {
                $stored = $attachment->store("procurement-attachments/{$requestNumber}", 'local');
                if ($stored === false) {
                    throw new DomainException('Gagal menyimpan lampiran permintaan pembelian.');
                }
                $attachmentPath = $stored;
                $attachmentName = $attachment->getClientOriginalName();
            }

            $requestDate = Carbon::parse((string) ($data['request_date'] ?? now()->toDateString()))->toDateString();

            $purchaseRequest = PurchaseRequest::query()->create([
                'request_number' => $requestNumber,
                'employee_id' => $employee->id,
                'department_id' => $employee->department_id,
                'related_request_id' => $relatedRequest?->id,
                'request_type' => $requestType,
                'budget_category' => (string) ($data['budget_category'] ?? 'OPEX_OPERATIONAL'),
                'title' => trim((string) $data['title']),
                'justification' => isset($data['justification']) ? trim((string) $data['justification']) : null,
                'request_date' => $requestDate,
                'needed_by_date' => $data['needed_by_date'] ?? null,
                'estimated_total' => $estimatedTotal,
                'status' => PurchaseRequestStatus::SUBMITTED,
                'attachment_path' => $attachmentPath,
                'attachment_original_name' => $attachmentName,
                'revision_count' => 0,
                'status_timeline' => [
                    $this->timelineEntry(PurchaseRequestStatus::SUBMITTED->value, $actor, 'Permintaan pembelian diajukan.'),
                ],
                'submitted_at' => now(),
            ]);

            $this->syncItems($purchaseRequest, $items, $estimatedTotal);

            $this->auditLogService->record('purchase_request.submitted', $purchaseRequest, null, [
                'request_number' => $purchaseRequest->request_number,
                'request_type' => $purchaseRequest->request_type->value,
                'estimated_total' => $purchaseRequest->estimated_total,
                'status' => $purchaseRequest->status->value,
            ], $actor->id);

            return $purchaseRequest->fresh($this->defaultRelations());
        });
    }

    public function approve(
        User $actor,
        PurchaseRequest $purchaseRequest,
        ?string $note = null,
        bool $isManagerStage = false,
        bool $isPurchasingStage = false,
        bool $cancelRelatedOrder = false,
    ): PurchaseRequest {
        return DB::transaction(function () use ($actor, $purchaseRequest, $note, $isManagerStage, $isPurchasingStage, $cancelRelatedOrder): PurchaseRequest {
            /** @var PurchaseRequest $locked */
            $locked = PurchaseRequest::query()->with(['employee.manager', 'relatedRequest.purchaseOrders'])->lockForUpdate()->findOrFail($purchaseRequest->id);
            $oldStatus = $locked->status->value;
            $hasDirectManager = $locked->employee?->manager?->user_id !== null;

            if ($locked->status === PurchaseRequestStatus::SUBMITTED && $hasDirectManager && $isManagerStage) {
                $locked->manager_approver_id = $actor->id;
                $locked->manager_approved_at = now();
                $locked->status = PurchaseRequestStatus::MANAGER_APPROVED;
                $locked->status_timeline = $this->appendTimeline(
                    $locked->status_timeline ?? [],
                    PurchaseRequestStatus::MANAGER_APPROVED->value,
                    $actor,
                    $note ?: 'Disetujui oleh Atasan langsung.',
                );
                $locked->save();

                $this->auditLogService->record('purchase_request.manager_approved', $locked, ['status' => $oldStatus], [
                    'status' => $locked->status->value,
                    'note' => $note,
                ], $actor->id);

                return $locked->fresh($this->defaultRelations());
            }

            $canPurchasingApprove = $isPurchasingStage && (
                $locked->status === PurchaseRequestStatus::MANAGER_APPROVED
                || ($locked->status === PurchaseRequestStatus::SUBMITTED && ! $hasDirectManager)
            );

            if ($canPurchasingApprove) {
                $locked->purchasing_approver_id = $actor->id;
                $locked->purchasing_approved_at = now();
                $locked->status = PurchaseRequestStatus::PURCHASING_APPROVED;
                $locked->status_timeline = $this->appendTimeline(
                    $locked->status_timeline ?? [],
                    PurchaseRequestStatus::PURCHASING_APPROVED->value,
                    $actor,
                    $note ?: 'Disetujui oleh Tim Purchasing.',
                );

                if (
                    $locked->request_type === PurchaseRequestType::ORDER_MODIFICATION
                    && $cancelRelatedOrder
                    && $locked->relatedRequest !== null
                ) {
                    $related = $locked->relatedRequest;
                    $related->purchaseOrders()->update(['status' => 'CANCELLED']);
                    $related->status = PurchaseRequestStatus::CANCELLED;
                    $related->status_timeline = $this->appendTimeline(
                        $related->status_timeline ?? [],
                        PurchaseRequestStatus::CANCELLED->value,
                        $actor,
                        "Dibatalkan melalui {$locked->request_number}",
                    );
                    $related->save();

                    $locked->status = PurchaseRequestStatus::COMPLETED;
                    $locked->completed_at = now();
                    $locked->status_timeline = $this->appendTimeline(
                        $locked->status_timeline ?? [],
                        PurchaseRequestStatus::COMPLETED->value,
                        $actor,
                        'Permintaan pembatalan/modifikasi pesanan telah diterapkan.',
                    );
                }

                $locked->save();

                $this->auditLogService->record('purchase_request.purchasing_approved', $locked, ['status' => $oldStatus], [
                    'status' => $locked->status->value,
                    'note' => $note,
                ], $actor->id);

                return $locked->fresh($this->defaultRelations());
            }

            throw new DomainException('Permintaan pembelian pada status ini tidak dapat disetujui oleh peran Anda saat ini.');
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function issuePurchaseOrder(User $actor, PurchaseRequest $purchaseRequest, array $data): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $purchaseRequest, $data): PurchaseOrder {
            /** @var PurchaseRequest $locked */
            $locked = PurchaseRequest::query()->lockForUpdate()->findOrFail($purchaseRequest->id);

            if ($locked->status !== PurchaseRequestStatus::PURCHASING_APPROVED) {
                throw new DomainException('PO hanya dapat diterbitkan setelah pengajuan berstatus Disetujui Purchasing.');
            }

            $totalAmount = isset($data['total_amount']) && is_numeric((string) $data['total_amount'])
                ? MoneyHelper::normalize((string) $data['total_amount'])
                : MoneyHelper::normalize((string) $locked->estimated_total);

            $po = PurchaseOrder::query()->create([
                'po_number' => $this->generateSequentialNumber(PurchaseOrder::class, 'po_number', 'PO'),
                'purchase_request_id' => $locked->id,
                'supplier_name' => trim((string) $data['supplier_name']),
                'supplier_contact' => isset($data['supplier_contact']) ? trim((string) $data['supplier_contact']) : null,
                'supplier_address' => isset($data['supplier_address']) ? trim((string) $data['supplier_address']) : null,
                'po_date' => Carbon::parse((string) ($data['po_date'] ?? now()->toDateString()))->toDateString(),
                'expected_delivery_date' => $data['expected_delivery_date'] ?? null,
                'status' => 'ISSUED',
                'total_amount' => $totalAmount,
                'payment_terms' => isset($data['payment_terms']) ? trim((string) $data['payment_terms']) : null,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
                'issued_by' => $actor->id,
            ]);

            $oldStatus = $locked->status->value;
            $locked->status = PurchaseRequestStatus::PO_ISSUED;
            $locked->status_timeline = $this->appendTimeline(
                $locked->status_timeline ?? [],
                PurchaseRequestStatus::PO_ISSUED->value,
                $actor,
                "PO {$po->po_number} diterbitkan ke {$po->supplier_name}.",
            );
            $locked->save();

            $this->auditLogService->record('purchase_order.issued', $po, null, [
                'po_number' => $po->po_number,
                'supplier_name' => $po->supplier_name,
                'total_amount' => $po->total_amount,
                'request_status_from' => $oldStatus,
                'request_status_to' => $locked->status->value,
            ], $actor->id);

            return $po->fresh(['purchaseRequest', 'issuer']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordDelivery(User $actor, PurchaseRequest $purchaseRequest, array $data): PurchaseDelivery
    {
        return DB::transaction(function () use ($actor, $purchaseRequest, $data): PurchaseDelivery {
            /** @var PurchaseRequest $locked */
            $locked = PurchaseRequest::query()->with('purchaseOrder')->lockForUpdate()->findOrFail($purchaseRequest->id);

            if (! in_array($locked->status, [PurchaseRequestStatus::PO_ISSUED, PurchaseRequestStatus::SHIPPED], true)) {
                throw new DomainException('Pengiriman hanya dapat dicatat setelah PO diterbitkan.');
            }

            /** @var PurchaseOrder|null $po */
            $po = $locked->purchaseOrder;
            if ($po === null) {
                throw new DomainException('Purchase Order belum ditemukan untuk permintaan pembelian ini.');
            }

            $delivery = PurchaseDelivery::query()->create([
                'delivery_number' => $this->generateSequentialNumber(PurchaseDelivery::class, 'delivery_number', 'DLV'),
                'purchase_order_id' => $po->id,
                'purchase_request_id' => $locked->id,
                'courier_name' => isset($data['courier_name']) ? trim((string) $data['courier_name']) : null,
                'tracking_number' => isset($data['tracking_number']) ? trim((string) $data['tracking_number']) : null,
                'shipped_date' => Carbon::parse((string) ($data['shipped_date'] ?? now()->toDateString()))->toDateString(),
                'estimated_arrival_date' => $data['estimated_arrival_date'] ?? null,
                'status' => 'DISPATCHED',
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
                'recorded_by' => $actor->id,
            ]);

            $po->status = 'SHIPPED';
            $po->save();

            $locked->status = PurchaseRequestStatus::SHIPPED;
            $locked->status_timeline = $this->appendTimeline(
                $locked->status_timeline ?? [],
                PurchaseRequestStatus::SHIPPED->value,
                $actor,
                "Barang dikirim via {$delivery->courier_name}".($delivery->tracking_number ? " ({$delivery->tracking_number})" : ''),
            );
            $locked->save();

            $this->auditLogService->record('purchase_delivery.recorded', $delivery, null, [
                'delivery_number' => $delivery->delivery_number,
                'po_number' => $po->po_number,
                'tracking_number' => $delivery->tracking_number,
            ], $actor->id);

            return $delivery->fresh(['purchaseOrder', 'purchaseRequest', 'recorder']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordReceipt(
        User $actor,
        PurchaseRequest $purchaseRequest,
        array $data,
        ?UploadedFile $attachment = null,
    ): PurchaseReceipt {
        return DB::transaction(function () use ($actor, $purchaseRequest, $data, $attachment): PurchaseReceipt {
            /** @var PurchaseRequest $locked */
            $locked = PurchaseRequest::query()->with(['purchaseOrder', 'deliveries'])->lockForUpdate()->findOrFail($purchaseRequest->id);

            if (! in_array($locked->status, [PurchaseRequestStatus::PO_ISSUED, PurchaseRequestStatus::SHIPPED], true)) {
                throw new DomainException('Penerimaan barang hanya dapat dikonfirmasi saat PO Diterbitkan atau Dikirim.');
            }

            /** @var PurchaseOrder|null $po */
            $po = $locked->purchaseOrder;
            if ($po === null) {
                throw new DomainException('Purchase Order belum tersedia.');
            }

            $receiptNumber = $this->generateSequentialNumber(PurchaseReceipt::class, 'receipt_number', 'GRN');
            $attachmentPath = null;
            $attachmentName = null;
            if ($attachment !== null) {
                $stored = $attachment->store("procurement-receipts/{$receiptNumber}", 'local');
                if ($stored === false) {
                    throw new DomainException('Gagal menyimpan bukti penerimaan barang.');
                }
                $attachmentPath = $stored;
                $attachmentName = $attachment->getClientOriginalName();
            }

            $conditionStatus = PurchaseConditionStatus::from((string) $data['condition_status']);
            $latestDeliveryId = $locked->deliveries->first()?->id;

            $receipt = PurchaseReceipt::query()->create([
                'receipt_number' => $receiptNumber,
                'purchase_order_id' => $po->id,
                'purchase_request_id' => $locked->id,
                'purchase_delivery_id' => $data['purchase_delivery_id'] ?? $latestDeliveryId,
                'received_date' => Carbon::parse((string) ($data['received_date'] ?? now()->toDateString()))->toDateString(),
                'condition_status' => $conditionStatus,
                'received_qty_total' => MoneyHelper::normalize((string) ($data['received_qty_total'] ?? '0')),
                'shortage_qty' => MoneyHelper::normalize((string) ($data['shortage_qty'] ?? '0')),
                'damaged_qty' => MoneyHelper::normalize((string) ($data['damaged_qty'] ?? '0')),
                'discrepancy_notes' => isset($data['discrepancy_notes']) ? trim((string) $data['discrepancy_notes']) : null,
                'attachment_path' => $attachmentPath,
                'attachment_original_name' => $attachmentName,
                'received_by' => $actor->id,
            ]);

            if ($latestDeliveryId !== null) {
                PurchaseDelivery::query()->where('id', $latestDeliveryId)->update(['status' => 'ARRIVED']);
            }

            $po->status = 'DELIVERED';
            $po->save();

            $locked->status = PurchaseRequestStatus::RECEIVED;
            $locked->status_timeline = $this->appendTimeline(
                $locked->status_timeline ?? [],
                PurchaseRequestStatus::RECEIVED->value,
                $actor,
                "Barang diterima ({$conditionStatus->label()}) - {$receipt->receipt_number}.",
            );
            $locked->save();

            $this->auditLogService->record('purchase_receipt.recorded', $receipt, null, [
                'receipt_number' => $receipt->receipt_number,
                'condition_status' => $conditionStatus->value,
                'shortage_qty' => $receipt->shortage_qty,
                'damaged_qty' => $receipt->damaged_qty,
            ], $actor->id);

            return $receipt->fresh(['purchaseOrder', 'purchaseRequest', 'receiver']);
        });
    }

    public function complete(User $actor, PurchaseRequest $purchaseRequest, ?string $note = null): PurchaseRequest
    {
        return DB::transaction(function () use ($actor, $purchaseRequest, $note): PurchaseRequest {
            /** @var PurchaseRequest $locked */
            $locked = PurchaseRequest::query()->with('receipts')->lockForUpdate()->findOrFail($purchaseRequest->id);

            if ($locked->status !== PurchaseRequestStatus::RECEIVED) {
                throw new DomainException('Pengadaan hanya dapat diselesaikan setelah berstatus Diterima.');
            }

            $oldStatus = $locked->status->value;
            $locked->status = PurchaseRequestStatus::COMPLETED;
            $locked->completed_at = now();
            $locked->status_timeline = $this->appendTimeline(
                $locked->status_timeline ?? [],
                PurchaseRequestStatus::COMPLETED->value,
                $actor,
                $note ?: 'Proses pengadaan ditutup dan selesai.',
            );
            $locked->save();

            $locked->receipts()->whereNull('completed_at')->update([
                'verified_by_purchasing_id' => $actor->id,
                'completed_at' => now(),
            ]);

            $this->auditLogService->record('purchase_request.completed', $locked, ['status' => $oldStatus], [
                'status' => $locked->status->value,
                'note' => $note,
            ], $actor->id);

            return $locked->fresh($this->defaultRelations());
        });
    }

    public function returnForRevision(User $actor, PurchaseRequest $purchaseRequest, string $reason): PurchaseRequest
    {
        return DB::transaction(function () use ($actor, $purchaseRequest, $reason): PurchaseRequest {
            /** @var PurchaseRequest $locked */
            $locked = PurchaseRequest::query()->lockForUpdate()->findOrFail($purchaseRequest->id);

            if (! in_array($locked->status, [PurchaseRequestStatus::SUBMITTED, PurchaseRequestStatus::MANAGER_APPROVED], true)) {
                throw new DomainException('Hanya pengajuan pada tahap review yang dapat dikembalikan untuk revisi.');
            }

            $oldStatus = $locked->status->value;
            $trimmed = trim($reason);
            $locked->status = PurchaseRequestStatus::RETURNED;
            $locked->returned_reason = $trimmed;
            $locked->revision_count = $locked->revision_count + 1;
            $locked->status_timeline = $this->appendTimeline(
                $locked->status_timeline ?? [],
                PurchaseRequestStatus::RETURNED->value,
                $actor,
                $trimmed,
            );
            $locked->save();

            $this->auditLogService->record('purchase_request.returned', $locked, ['status' => $oldStatus], [
                'status' => $locked->status->value,
                'returned_reason' => $trimmed,
            ], $actor->id);

            return $locked->fresh($this->defaultRelations());
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function resubmit(User $actor, PurchaseRequest $purchaseRequest, array $data): PurchaseRequest
    {
        return DB::transaction(function () use ($actor, $purchaseRequest, $data): PurchaseRequest {
            /** @var PurchaseRequest $locked */
            $locked = PurchaseRequest::query()->lockForUpdate()->findOrFail($purchaseRequest->id);

            if ($locked->status !== PurchaseRequestStatus::RETURNED) {
                throw new DomainException('Hanya pengajuan yang dikembalikan yang dapat diajukan ulang.');
            }

            $items = is_array($data['items'] ?? null) ? $data['items'] : [];
            $estimatedTotal = count($items) > 0 || isset($data['estimated_total'])
                ? $this->calculateEstimatedTotal($data, $items)
                : MoneyHelper::normalize((string) $locked->estimated_total);

            $locked->fill([
                'title' => trim((string) ($data['title'] ?? $locked->title)),
                'justification' => isset($data['justification']) ? trim((string) $data['justification']) : $locked->justification,
                'budget_category' => (string) ($data['budget_category'] ?? $locked->budget_category),
                'estimated_total' => $estimatedTotal,
                'status' => PurchaseRequestStatus::SUBMITTED,
                'manager_approver_id' => null,
                'manager_approved_at' => null,
                'returned_reason' => null,
                'submitted_at' => now(),
            ]);
            $locked->status_timeline = $this->appendTimeline(
                $locked->status_timeline ?? [],
                PurchaseRequestStatus::SUBMITTED->value,
                $actor,
                isset($data['resubmit_note']) ? trim((string) $data['resubmit_note']) : 'Diajukan ulang setelah revisi.',
            );
            $locked->save();

            if (count($items) > 0) {
                $locked->items()->delete();
                $this->syncItems($locked, $items, $estimatedTotal);
            }

            $this->auditLogService->record('purchase_request.resubmitted', $locked, null, [
                'status' => $locked->status->value,
                'estimated_total' => $locked->estimated_total,
            ], $actor->id);

            return $locked->fresh($this->defaultRelations());
        });
    }

    public function reject(User $actor, PurchaseRequest $purchaseRequest, string $reason): PurchaseRequest
    {
        return DB::transaction(function () use ($actor, $purchaseRequest, $reason): PurchaseRequest {
            /** @var PurchaseRequest $locked */
            $locked = PurchaseRequest::query()->lockForUpdate()->findOrFail($purchaseRequest->id);

            if (! in_array($locked->status, [PurchaseRequestStatus::SUBMITTED, PurchaseRequestStatus::MANAGER_APPROVED], true)) {
                throw new DomainException('Pengajuan pada status ini tidak dapat ditolak.');
            }

            $oldStatus = $locked->status->value;
            $trimmed = trim($reason);
            $locked->status = PurchaseRequestStatus::REJECTED;
            $locked->rejection_reason = $trimmed;
            $locked->status_timeline = $this->appendTimeline(
                $locked->status_timeline ?? [],
                PurchaseRequestStatus::REJECTED->value,
                $actor,
                $trimmed,
            );
            $locked->save();

            $this->auditLogService->record('purchase_request.rejected', $locked, ['status' => $oldStatus], [
                'status' => $locked->status->value,
                'rejection_reason' => $trimmed,
            ], $actor->id);

            return $locked->fresh($this->defaultRelations());
        });
    }

    public function cancel(User $actor, PurchaseRequest $purchaseRequest, ?string $reason = null): PurchaseRequest
    {
        return DB::transaction(function () use ($actor, $purchaseRequest, $reason): PurchaseRequest {
            /** @var PurchaseRequest $locked */
            $locked = PurchaseRequest::query()->lockForUpdate()->findOrFail($purchaseRequest->id);

            if (in_array($locked->status, [PurchaseRequestStatus::COMPLETED, PurchaseRequestStatus::REJECTED, PurchaseRequestStatus::CANCELLED], true)) {
                throw new DomainException('Pengajuan yang sudah selesai, ditolak, atau dibatalkan tidak dapat dibatalkan.');
            }

            $oldStatus = $locked->status->value;
            $locked->status = PurchaseRequestStatus::CANCELLED;
            $locked->status_timeline = $this->appendTimeline(
                $locked->status_timeline ?? [],
                PurchaseRequestStatus::CANCELLED->value,
                $actor,
                $reason ?: 'Dibatalkan.',
            );
            $locked->save();

            $this->auditLogService->record('purchase_request.cancelled', $locked, ['status' => $oldStatus], [
                'status' => $locked->status->value,
                'reason' => $reason,
            ], $actor->id);

            return $locked->fresh($this->defaultRelations());
        });
    }

    /**
     * @return array{byDepartment: list<array<string, mixed>>, byBudgetCategory: list<array<string, mixed>>, topItems: list<array<string, mixed>>}
     */
    public function buildSummaryRecap(): array
    {
        $byDepartment = PurchaseRequest::query()
            ->leftJoin('departments', 'purchase_requests.department_id', '=', 'departments.id')
            ->whereNotIn('purchase_requests.status', [PurchaseRequestStatus::REJECTED->value, PurchaseRequestStatus::CANCELLED->value])
            ->selectRaw("COALESCE(departments.name, 'Umum') as department_name, COUNT(*) as request_count, COALESCE(SUM(purchase_requests.estimated_total), 0) as total_amount")
            ->groupBy('departments.name')
            ->orderByDesc('total_amount')
            ->get()
            ->map(static fn ($row): array => [
                'department_name' => (string) $row->department_name,
                'request_count' => (int) $row->request_count,
                'total_amount' => (string) $row->total_amount,
            ])
            ->all();

        $byBudgetCategory = PurchaseRequest::query()
            ->whereNotIn('status', [PurchaseRequestStatus::REJECTED->value, PurchaseRequestStatus::CANCELLED->value])
            ->selectRaw('budget_category, COUNT(*) as request_count, COALESCE(SUM(estimated_total), 0) as total_amount')
            ->groupBy('budget_category')
            ->orderByDesc('total_amount')
            ->get()
            ->map(static fn ($row): array => [
                'budget_category' => (string) $row->budget_category,
                'request_count' => (int) $row->request_count,
                'total_amount' => (string) $row->total_amount,
            ])
            ->all();

        $topItems = PurchaseRequestItem::query()
            ->join('purchase_requests', 'purchase_request_items.purchase_request_id', '=', 'purchase_requests.id')
            ->whereNotIn('purchase_requests.status', [PurchaseRequestStatus::REJECTED->value, PurchaseRequestStatus::CANCELLED->value])
            ->selectRaw('purchase_request_items.item_name, purchase_request_items.unit, COALESCE(SUM(purchase_request_items.quantity), 0) as total_qty, COALESCE(SUM(purchase_request_items.estimated_subtotal), 0) as total_amount')
            ->groupBy('purchase_request_items.item_name', 'purchase_request_items.unit')
            ->orderByDesc('total_amount')
            ->limit(10)
            ->get()
            ->map(static fn ($row): array => [
                'item_name' => (string) $row->item_name,
                'unit' => (string) $row->unit,
                'total_qty' => (string) $row->total_qty,
                'total_amount' => (string) $row->total_amount,
            ])
            ->all();

        return [
            'byDepartment' => $byDepartment,
            'byBudgetCategory' => $byBudgetCategory,
            'topItems' => $topItems,
        ];
    }

    private function resolveRelatedRequest(Employee $employee, PurchaseRequestType $requestType, mixed $relatedId): ?PurchaseRequest
    {
        if (! $relatedId) {
            return null;
        }

        /** @var PurchaseRequest|null $related */
        $related = PurchaseRequest::query()->find((int) $relatedId);
        if ($related === null) {
            throw new DomainException('Permintaan pembelian terkait tidak ditemukan.');
        }

        if ($requestType === PurchaseRequestType::ORDER_MODIFICATION && (int) $related->employee_id !== (int) $employee->id) {
            throw new DomainException('Pengajuan modifikasi/pembatalan hanya dapat menautkan permintaan milik Anda.');
        }

        return $related;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $items
     */
    private function calculateEstimatedTotal(array $data, array $items): string
    {
        $total = '0.00';
        foreach ($items as $item) {
            $qty = MoneyHelper::normalize((string) ($item['quantity'] ?? '1'));
            $unitPrice = MoneyHelper::normalize((string) ($item['estimated_unit_price'] ?? ($item['unit_price'] ?? '0')));
            $subtotal = isset($item['estimated_subtotal']) && is_numeric((string) $item['estimated_subtotal'])
                ? MoneyHelper::normalize((string) $item['estimated_subtotal'])
                : MoneyHelper::mul($qty, $unitPrice);
            $total = MoneyHelper::add($total, $subtotal);
        }

        if (MoneyHelper::compare($total, '0.00') > 0) {
            return $total;
        }

        return isset($data['estimated_total']) && is_numeric((string) $data['estimated_total'])
            ? MoneyHelper::normalize((string) $data['estimated_total'])
            : '0.00';
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function syncItems(PurchaseRequest $purchaseRequest, array $items, string $fallbackTotal): void
    {
        if (count($items) === 0) {
            if (MoneyHelper::compare($fallbackTotal, '0.00') > 0) {
                PurchaseRequestItem::query()->create([
                    'purchase_request_id' => $purchaseRequest->id,
                    'item_name' => $purchaseRequest->title,
                    'unit' => 'paket',
                    'quantity' => '1.00',
                    'estimated_unit_price' => $fallbackTotal,
                    'estimated_subtotal' => $fallbackTotal,
                ]);
            }

            return;
        }

        foreach ($items as $item) {
            $qty = MoneyHelper::normalize((string) ($item['quantity'] ?? '1'));
            $unitPrice = MoneyHelper::normalize((string) ($item['estimated_unit_price'] ?? ($item['unit_price'] ?? '0')));
            $subtotal = isset($item['estimated_subtotal']) && is_numeric((string) $item['estimated_subtotal'])
                ? MoneyHelper::normalize((string) $item['estimated_subtotal'])
                : MoneyHelper::mul($qty, $unitPrice);

            PurchaseRequestItem::query()->create([
                'purchase_request_id' => $purchaseRequest->id,
                'item_code' => isset($item['item_code']) ? trim((string) $item['item_code']) : null,
                'item_name' => trim((string) $item['item_name']),
                'specification' => isset($item['specification']) ? trim((string) $item['specification']) : null,
                'unit' => trim((string) ($item['unit'] ?? 'unit')),
                'quantity' => $qty,
                'estimated_unit_price' => $unitPrice,
                'estimated_subtotal' => $subtotal,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function timelineEntry(string $status, User $actor, ?string $note): array
    {
        return [
            'status' => $status,
            'actor_id' => $actor->id,
            'actor_name' => $actor->name,
            'note' => $note,
            'timestamp' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $timeline
     * @return list<array<string, mixed>>
     */
    private function appendTimeline(array $timeline, string $status, User $actor, ?string $note): array
    {
        $timeline[] = $this->timelineEntry($status, $actor, $note);

        return $timeline;
    }

    /**
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $modelClass
     */
    private function generateSequentialNumber(string $modelClass, string $column, string $prefixCode): string
    {
        $prefix = $prefixCode.'-'.now()->format('Ym').'-';
        $latest = $modelClass::withTrashed()
            ->where($column, 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value($column);

        $sequence = 1;
        if (is_string($latest) && preg_match('/-(\d+)$/', $latest, $matches) === 1) {
            $sequence = ((int) $matches[1]) + 1;
        }

        return $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    /**
     * @return list<string>
     */
    private function defaultRelations(): array
    {
        return [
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
        ];
    }
}
