<?php

declare(strict_types=1);

namespace App\Modules\Procurement\Models;

use App\Models\User;
use App\Modules\Procurement\Enums\PurchaseConditionStatus;
use App\Shared\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseReceipt extends Model
{
    use HasAuditColumns;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'purchase_receipts';

    protected $fillable = [
        'receipt_number',
        'purchase_order_id',
        'purchase_request_id',
        'purchase_delivery_id',
        'received_date',
        'condition_status',
        'received_qty_total',
        'shortage_qty',
        'damaged_qty',
        'discrepancy_notes',
        'attachment_path',
        'attachment_original_name',
        'received_by',
        'verified_by_purchasing_id',
        'completed_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'received_date' => 'date',
            'condition_status' => PurchaseConditionStatus::class,
            'received_qty_total' => 'decimal:2',
            'shortage_qty' => 'decimal:2',
            'damaged_qty' => 'decimal:2',
            'completed_at' => 'datetime',
        ];
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function purchaseRequest(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class, 'purchase_request_id');
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(PurchaseDelivery::class, 'purchase_delivery_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function purchasingVerifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_purchasing_id');
    }
}
