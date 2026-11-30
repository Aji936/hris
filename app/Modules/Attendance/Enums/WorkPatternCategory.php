<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Enums;

enum WorkPatternCategory: string
{
    case NON_SHIFT = 'NON_SHIFT';
    case SHIFT = 'SHIFT';

    public function label(): string
    {
        return match ($this) {
            self::NON_SHIFT => 'Non-Shift (Regular Mon-Fri)',
            self::SHIFT => 'Shift (Rotasi 2 Mingguan)',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
