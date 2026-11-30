<?php

declare(strict_types=1);

namespace App\Modules\Expense\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExpenseClaimItem extends Model
{
    use HasFactory;

    protected $table = 'expense_claim_items';

    protected $fillable = [
        'expense_claim_id',
        'item_date',
        'category',
        'expense_account',
        'description',
        'quantity',
        'unit_price',
        'amount',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'item_date' => 'date',
            'quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'amount' => 'decimal:2',
        ];
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(ExpenseClaim::class, 'expense_claim_id');
    }
}
