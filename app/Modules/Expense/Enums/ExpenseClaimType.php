<?php

declare(strict_types=1);

namespace App\Modules\Expense\Enums;

enum ExpenseClaimType: string
{
    case REIMBURSEMENT = 'REIMBURSEMENT';
    case CASH_ADVANCE = 'CASH_ADVANCE';
    case ADVANCE_SETTLEMENT = 'ADVANCE_SETTLEMENT';
    case TRAVEL_TRANSPORT = 'TRAVEL_TRANSPORT';
    case ADDITIONAL_RECEIPT = 'ADDITIONAL_RECEIPT';

    public function label(): string
    {
        return match ($this) {
            self::REIMBURSEMENT => 'Klaim Biaya Tunai / Reimbursement',
            self::CASH_ADVANCE => 'Permohonan Uang Muka (Cash Advance)',
            self::ADVANCE_SETTLEMENT => 'Penyelesaian Uang Muka (Advance Settlement)',
            self::TRAVEL_TRANSPORT => 'Biaya Perjalanan Dinas & Transportasi',
            self::ADDITIONAL_RECEIPT => 'Pengajuan Tanda Terima / Kuitansi Tambahan',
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
