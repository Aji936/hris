<?php

declare(strict_types=1);

namespace App\Modules\Procurement\Enums;

enum PurchaseRequestType: string
{
    case GENERAL = 'GENERAL';
    case ASSET_EQUIPMENT = 'ASSET_EQUIPMENT';
    case CONSUMABLE = 'CONSUMABLE';
    case REPAIR_REPLACEMENT = 'REPAIR_REPLACEMENT';
    case ORDER_MODIFICATION = 'ORDER_MODIFICATION';

    public function label(): string
    {
        return match ($this) {
            self::GENERAL => 'Permintaan Pembelian Umum',
            self::ASSET_EQUIPMENT => 'Pembelian Aset / Peralatan',
            self::CONSUMABLE => 'Pembelian Barang Habis Pakai',
            self::REPAIR_REPLACEMENT => 'Permintaan Perbaikan / Penggantian',
            self::ORDER_MODIFICATION => 'Pembatalan / Modifikasi Pesanan',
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
