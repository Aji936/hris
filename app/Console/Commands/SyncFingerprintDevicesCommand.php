<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Attendance\Services\FingerprintSyncService;
use Illuminate\Console\Command;

class SyncFingerprintDevicesCommand extends Command
{
    protected $signature = 'attendance:sync-devices {--device= : Optional fingerprint device ID or code}';

    protected $description = 'Pull attendance raw logs from active fingerprint terminals (ZK_TCP) and process daily attendance & overtime';

    public function handle(FingerprintSyncService $syncService): int
    {
        $deviceFilter = $this->option('device');
        $results = $syncService->syncAllActiveDevices(is_string($deviceFilter) ? $deviceFilter : null);

        if (count($results) === 0) {
            $this->info('Tidak ada perangkat fingerprint aktif ditemukan (memproses log mentah tertunda jika ada).');

            return self::SUCCESS;
        }

        foreach ($results as $res) {
            $this->line("[{$res['device_name']}] {$res['status']}");
        }

        return self::SUCCESS;
    }
}
