<?php

declare(strict_types=1);

namespace App\Modules\Procurement\Models;

use App\Models\User;
use App\Modules\CoreHR\Models\Department;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\Procurement\Enums\PurchaseRequestStatus;
use App\Modules\Procurement\Enums\PurchaseRequestType;
use App\Shared\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseRequest extends Model
{
    use HasAuditColumns;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'purchase_requests';

    protected $fillable = [
        'request_number',
        'employee_id',
        'department_id',
        'related_request_id',
        'request_type',
        'budget_category',
        'title',
        'justification',
        'request_date',
        'needed_by_date',
        'estimated_total',
        'status',
        'attachment_path',
        'attachment_original_name',
        'manager_approver_id',
        'manager_approved_at',
        'purchasing_approver_id',
        'purchasing_approved_at',
        'returned_reason',
        'rejection_reason',
        'revision_count',
        'status_timeline',
        'submitted_at',
        'completed_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'request_type' => PurchaseRequestType::class,
            'status' => PurchaseRequestStatus::class,
            'request_date' => 'date',
            'needed_by_date' => 'date',
            'estimated_total' => 'decimal:2',
            'revision_count' => 'integer',
            'status_timeline' => 'array',
            'manager_approved_at' => 'datetime',
            'purchasing_approved_at' => 'datetime',
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function relatedRequest(): BelongsTo
    {
        return $this->belongsTo(self::class, 'related_request_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseRequestItem::class, 'purchase_request_id');
    }

    public function purchaseOrder(): HasOne
    {
        return $this->hasOne(PurchaseOrder::class, 'purchase_request_id')->latestOfMany();
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class, 'purchase_request_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(PurchaseDelivery::class, 'purchase_request_id')->latest('id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(PurchaseReceipt::class, 'purchase_request_id')->latest('id');
    }

    public function managerApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_approver_id');
    }

    public function purchasingApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'purchasing_approver_id');
    }
}
