<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Enums;

enum LeavePermitType: string
{
    case SICK = 'SICK';
    case SPECIAL_PERMISSION = 'SPECIAL_PERMISSION';
    case ANNUAL_LEAVE = 'ANNUAL_LEAVE';
    case LATE_COMING = 'LATE_COMING';
    case EARLY_LEAVING = 'EARLY_LEAVING';
    case NO_ABSENT_RECORD = 'NO_ABSENT_RECORD';
    case OVERTIME = 'OVERTIME';
    case TIMESTAMP_CORRECTION = 'TIMESTAMP_CORRECTION';
    case SHIFT_CHANGE = 'SHIFT_CHANGE';
    case ABSENCE_PERMIT = 'ABSENCE_PERMIT';
    case HOLIDAY_WORK = 'HOLIDAY_WORK';
    case COMPENSATORY_LEAVE = 'COMPENSATORY_LEAVE';

    public function label(): string
    {
        return match ($this) {
            self::SICK => 'Sick / Sakit',
            self::SPECIAL_PERMISSION => 'Special Permission / Izin Khusus',
            self::ANNUAL_LEAVE => 'Annual Leave / Cuti Tahunan',
            self::LATE_COMING => 'Late Coming / Datang Terlambat',
            self::EARLY_LEAVING => 'Early Leaving / Pulang Awal',
            self::NO_ABSENT_RECORD => 'No Absent Record / Lupa Absen',
            self::OVERTIME => 'Overtime / Permintaan Lembur',
            self::TIMESTAMP_CORRECTION => 'Timestamp Correction / Koreksi Cap Waktu',
            self::SHIFT_CHANGE => 'Shift Change / Perubahan & Tukar Shift',
            self::ABSENCE_PERMIT => 'Absence Permit / Izin Tidak Hadir',
            self::HOLIDAY_WORK => 'Holiday Work / Kerja di Hari Libur',
            self::COMPENSATORY_LEAVE => 'Compensatory Leave / Cuti Kompensasi',
        };
    }

    public function usesTimeWindow(): bool
    {
        return in_array($this, [
            self::LATE_COMING,
            self::EARLY_LEAVING,
            self::NO_ABSENT_RECORD,
            self::OVERTIME,
            self::TIMESTAMP_CORRECTION,
            self::HOLIDAY_WORK,
        ], true);
    }

    public function deductsAnnualQuota(): bool
    {
        return $this === self::ANNUAL_LEAVE;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $type): string => $type->value,
            self::cases(),
        );
    }
}
