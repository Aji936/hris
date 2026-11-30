<?php

declare(strict_types=1);

namespace App\Modules\Expense\Models;

use App\Models\User;
use App\Modules\Expense\Enums\ReceiptVerificationStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExpenseReceipt extends Model
{
    use HasFactory;

    protected $table = 'expense_receipts';

    protected $fillable = [
        'expense_claim_id',
        'uploaded_by',
        'receipt_number',
        'receipt_date',
        'amount',
        'file_path',
        'original_name',
        'mime_type',
        'file_size',
        'verification_status',
        'verification_note',
        'verified_by',
        'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'receipt_date' => 'date',
            'amount' => 'decimal:2',
            'file_size' => 'integer',
            'verification_status' => ReceiptVerificationStatus::class,
            'verified_at' => 'datetime',
        ];
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(ExpenseClaim::class, 'expense_claim_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
