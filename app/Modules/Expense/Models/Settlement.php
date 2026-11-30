<?php

declare(strict_types=1);

namespace App\Modules\Expense\Models;

use App\Modules\CoreHR\Models\Employee;
use App\Modules\Expense\Enums\SettlementStatus;
use App\Shared\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Settlement extends Model
{
    use HasAuditColumns;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'settlements';

    protected $fillable = [
        'settlement_number',
        'expense_claim_id',
        'employee_id',
        'status',
        'cash_advance_amount',
        'actual_expense_amount',
        'difference_amount',
        'payable_amount',
        'paid_amount',
        'refunded_amount',
        'last_payment_method',
        'accounting_notes',
        'settled_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => SettlementStatus::class,
            'cash_advance_amount' => 'decimal:2',
            'actual_expense_amount' => 'decimal:2',
            'difference_amount' => 'decimal:2',
            'payable_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'settled_at' => 'datetime',
        ];
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(ExpenseClaim::class, 'expense_claim_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function disbursements(): HasMany
    {
        return $this->hasMany(PaymentDisbursement::class, 'settlement_id')->latest('id');
    }
}
