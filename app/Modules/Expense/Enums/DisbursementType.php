<?php

declare(strict_types=1);

namespace App\Modules\Expense\Enums;

enum DisbursementType: string
{
    case BANK_TRANSFER_SCHEDULED = 'BANK_TRANSFER_SCHEDULED';
    case BANK_TRANSFER_COMPLETED = 'BANK_TRANSFER_COMPLETED';
    case CASH_PAYMENT = 'CASH_PAYMENT';
    case ADVANCE_REFUND = 'ADVANCE_REFUND';

    public function label(): string
    {
        return match ($this) {
            self::BANK_TRANSFER_SCHEDULED => 'Transfer Bank Terjadwal',
            self::BANK_TRANSFER_COMPLETED => 'Transfer Bank Selesai',
            self::CASH_PAYMENT => 'Pembayaran Tunai',
            self::ADVANCE_REFUND => 'Pengembalian Selisih Uang Muka',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
