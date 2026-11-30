<?php

declare(strict_types=1);

namespace App\Modules\Expense\Enums;

enum SettlementStatus: string
{
    case UNPAID = 'UNPAID';
    case PROCESSING = 'PROCESSING';
    case SETTLED = 'SETTLED';
    case DIFFERENCE = 'DIFFERENCE';

    public function label(): string
    {
        return match ($this) {
            self::UNPAID => 'Belum Lunas',
            self::PROCESSING => 'Sedang Diproses',
            self::SETTLED => 'Selesai',
            self::DIFFERENCE => 'Selisih Harga / Uang Muka',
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
