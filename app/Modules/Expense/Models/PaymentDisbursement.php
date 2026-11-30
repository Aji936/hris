<?php

declare(strict_types=1);

namespace App\Modules\Expense\Models;

use App\Models\User;
use App\Modules\Expense\Enums\DisbursementType;
use App\Shared\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class PaymentDisbursement extends Model
{
    use HasAuditColumns;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'payment_disbursements';

    protected $fillable = [
        'disbursement_number',
        'settlement_id',
        'disbursement_type',
        'status',
        'amount',
        'scheduled_date',
        'paid_at',
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
        'reference_no',
        'notes',
        'processed_by',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'disbursement_type' => DisbursementType::class,
            'amount' => 'decimal:2',
            'scheduled_date' => 'date',
            'paid_at' => 'datetime',
        ];
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class, 'settlement_id');
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }
}
