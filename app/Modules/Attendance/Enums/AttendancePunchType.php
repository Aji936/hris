<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Enums;

enum AttendancePunchType: string
{
    case CLOCK_IN = 'CLOCK_IN';
    case CLOCK_OUT = 'CLOCK_OUT';
    case BREAK_START = 'BREAK_START';
    case BREAK_END = 'BREAK_END';

    public function label(): string
    {
        return match ($this) {
            self::CLOCK_IN => 'Masuk (Clock In)',
            self::CLOCK_OUT => 'Keluar (Clock Out)',
            self::BREAK_START => 'Mulai Istirahat (Break Start)',
            self::BREAK_END => 'Selesai Istirahat (Break End)',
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
