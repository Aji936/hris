<?php

declare(strict_types=1);

namespace App\Modules\Expense\Enums;

enum ExpenseClaimStatus: string
{
    case PENDING_MANAGER = 'PENDING_MANAGER';
    case PENDING_ACCOUNTING = 'PENDING_ACCOUNTING';
    case RETURNED = 'RETURNED';
    case APPROVED = 'APPROVED';
    case REJECTED = 'REJECTED';
    case CANCELLED = 'CANCELLED';

    public function label(): string
    {
        return match ($this) {
            self::PENDING_MANAGER => 'Menunggu Persetujuan Atasan',
            self::PENDING_ACCOUNTING => 'Menunggu Verifikasi Accounting',
            self::RETURNED => 'Dikembalikan (Perlu Revisi)',
            self::APPROVED => 'Disetujui Accounting',
            self::REJECTED => 'Ditolak',
            self::CANCELLED => 'Dibatalkan',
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
