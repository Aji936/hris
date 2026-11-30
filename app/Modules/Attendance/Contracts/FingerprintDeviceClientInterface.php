<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Contracts;

use App\Modules\Attendance\Models\FingerprintDevice;

interface FingerprintDeviceClientInterface
{
    /**
     * Pull attendance scan records from a biometric terminal over TCP/LAN.
     *
     * @return list<array{
     *   fingerprint_pin: string,
     *   scanned_at: string,
     *   verify_mode: int,
     *   in_out_mode: int,
     *   raw_payload?: array<string, mixed>
     * }>
     */
    public function pullAttendanceLogs(FingerprintDevice $device, int $timeoutSeconds = 5): array;
}
