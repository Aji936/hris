<?php

declare(strict_types=1);

namespace App\Modules\Expense\Enums;

enum ReceiptVerificationStatus: string
{
    case PENDING = 'PENDING';
    case COMPLETE = 'COMPLETE';
    case BLURRY_DAMAGED = 'BLURRY_DAMAGED';
    case RESUBMIT_REQUIRED = 'RESUBMIT_REQUIRED';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Belum Diverifikasi',
            self::COMPLETE => 'Lengkap',
            self::BLURRY_DAMAGED => 'Rusak / Buram',
            self::RESUBMIT_REQUIRED => 'Minta Kirim Ulang',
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
