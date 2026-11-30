<?php

declare(strict_types=1);

namespace App\Modules\Expense\Models;

use App\Models\User;
use App\Modules\CoreHR\Models\Department;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\Expense\Enums\ExpenseClaimStatus;
use App\Modules\Expense\Enums\ExpenseClaimType;
use App\Modules\Expense\Enums\ReceiptVerificationStatus;
use App\Shared\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class ExpenseClaim extends Model
{
    use HasAuditColumns;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'expense_claims';

    protected $fillable = [
        'claim_number',
        'employee_id',
        'department_id',
        'related_advance_id',
        'claim_type',
        'category',
        'expense_account',
        'title',
        'description',
        'claim_date',
        'period_start',
        'period_end',
        'destination',
        'currency',
        'cash_advance_amount',
        'actual_amount',
        'difference_amount',
        'status',
        'receipt_status',
        'revision_count',
        'revision_history',
        'manager_approver_id',
        'manager_approved_at',
        'accounting_approver_id',
        'accounting_approved_at',
        'returned_reason',
        'rejection_reason',
        'accounting_notes',
        'submitted_at',
        'cancelled_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'claim_type' => ExpenseClaimType::class,
            'status' => ExpenseClaimStatus::class,
            'receipt_status' => ReceiptVerificationStatus::class,
            'claim_date' => 'date',
            'period_start' => 'date',
            'period_end' => 'date',
            'cash_advance_amount' => 'decimal:2',
            'actual_amount' => 'decimal:2',
            'difference_amount' => 'decimal:2',
            'revision_count' => 'integer',
            'revision_history' => 'array',
            'manager_approved_at' => 'datetime',
            'accounting_approved_at' => 'datetime',
            'submitted_at' => 'datetime',
            'cancelled_at' => 'datetime',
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

    public function relatedAdvance(): BelongsTo
    {
        return $this->belongsTo(self::class, 'related_advance_id');
    }

    public function linkedSettlementClaims(): HasMany
    {
        return $this->hasMany(self::class, 'related_advance_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ExpenseClaimItem::class, 'expense_claim_id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(ExpenseReceipt::class, 'expense_claim_id');
    }

    public function settlement(): HasOne
    {
        return $this->hasOne(Settlement::class, 'expense_claim_id');
    }

    public function managerApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_approver_id');
    }

    public function accountingApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accounting_approver_id');
    }
}
