<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Enums;

enum CalendarDayType: string
{
    case NATIONAL_HOLIDAY = 'NATIONAL_HOLIDAY';
    case JOINT_LEAVE = 'JOINT_LEAVE';
    case COMPANY_HOLIDAY = 'COMPANY_HOLIDAY';
    case SPECIAL_WORKING_DAY = 'SPECIAL_WORKING_DAY';

    public function label(): string
    {
        return match ($this) {
            self::NATIONAL_HOLIDAY => 'Hari Libur Nasional',
            self::JOINT_LEAVE => 'Cuti Bersama',
            self::COMPANY_HOLIDAY => 'Hari Libur Perusahaan',
            self::SPECIAL_WORKING_DAY => 'Hari Kerja Acara Khusus',
        };
    }

    public function defaultIsWorkingDay(): bool
    {
        return $this === self::SPECIAL_WORKING_DAY;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
