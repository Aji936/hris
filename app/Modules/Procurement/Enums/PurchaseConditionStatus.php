<?php

declare(strict_types=1);

namespace App\Modules\Procurement\Enums;

enum PurchaseConditionStatus: string
{
    case COMPLETE_GOOD = 'COMPLETE_GOOD';
    case SHORTAGE = 'SHORTAGE';
    case DAMAGED = 'DAMAGED';
    case SHORTAGE_AND_DAMAGED = 'SHORTAGE_AND_DAMAGED';

    public function label(): string
    {
        return match ($this) {
            self::COMPLETE_GOOD => 'Lengkap & Baik',
            self::SHORTAGE => 'Barang Kurang',
            self::DAMAGED => 'Barang Rusak',
            self::SHORTAGE_AND_DAMAGED => 'Kurang & Rusak',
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
