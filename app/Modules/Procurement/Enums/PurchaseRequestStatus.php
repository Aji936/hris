<?php

declare(strict_types=1);

namespace App\Modules\Procurement\Enums;

enum PurchaseRequestStatus: string
{
    case SUBMITTED = 'SUBMITTED';
    case MANAGER_APPROVED = 'MANAGER_APPROVED';
    case PURCHASING_APPROVED = 'PURCHASING_APPROVED';
    case PO_ISSUED = 'PO_ISSUED';
    case SHIPPED = 'SHIPPED';
    case RECEIVED = 'RECEIVED';
    case COMPLETED = 'COMPLETED';
    case RETURNED = 'RETURNED';
    case REJECTED = 'REJECTED';
    case CANCELLED = 'CANCELLED';

    public function label(): string
    {
        return match ($this) {
            self::SUBMITTED => 'Diajukan',
            self::MANAGER_APPROVED => 'Disetujui Atasan',
            self::PURCHASING_APPROVED => 'Disetujui Purchasing',
            self::PO_ISSUED => 'PO Diterbitkan',
            self::SHIPPED => 'Dikirim',
            self::RECEIVED => 'Diterima',
            self::COMPLETED => 'Selesai',
            self::RETURNED => 'Dikembalikan (Revisi)',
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
