<?php

declare(strict_types=1);

namespace App\Modules\Procurement\Models;

use App\Models\User;
use App\Shared\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseDelivery extends Model
{
    use HasAuditColumns;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'purchase_deliveries';

    protected $fillable = [
        'delivery_number',
        'purchase_order_id',
        'purchase_request_id',
        'courier_name',
        'tracking_number',
        'shipped_date',
        'estimated_arrival_date',
        'status',
        'notes',
        'recorded_by',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'shipped_date' => 'date',
            'estimated_arrival_date' => 'date',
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

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
