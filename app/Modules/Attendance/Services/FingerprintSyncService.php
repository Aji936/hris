<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Contracts\FingerprintDeviceClientInterface;
use App\Modules\Attendance\Enums\AttendancePunchType;
use App\Modules\Attendance\Enums\LeavePermitType;
use App\Modules\Attendance\Enums\LeaveRequestStatus;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\AttendanceRawLog;
use App\Modules\Attendance\Models\FingerprintDevice;
use App\Modules\Attendance\Models\LeaveRequest;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\CoreHR\Support\SpreadsheetHelper;
use App\Modules\RBAC\Services\AuditLogService;
use App\Shared\Exceptions\DomainException;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

class FingerprintSyncService
{
    public function __construct(
        private readonly FingerprintDeviceClientInterface $tcpClient,
        private readonly FingerprintLogImportService $fingerprintLogImportService,
        private readonly ShiftScheduleService $shiftScheduleService,
        private readonly WorkPatternCalendarService $workPatternCalendarService,
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Pull raw attendance logs from a single terminal over LAN (ZK_TCP) and process them.
     *
     * @return array{
     *   device_id: int,
     *   device_name: string,
     *   pulled_count: int,
     *   inserted_raw_count: int,
     *   duplicate_skipped_count: int,
     *   processed_count: int,
     *   unmatched_pin_count: int,
     *   status: string
     * }
     */
    public function syncDevice(FingerprintDevice $device, int $timeoutSeconds = 5): array
    {
        if (! $device->is_active) {
            throw new DomainException("Mesin '{$device->name}' berstatus nonaktif.");
        }

        if ($device->protocol !== 'ZK_TCP') {
            $device->update([
                'last_synced_at' => now(),
                'last_status' => "Protokol {$device->protocol} menggunakan mode push/import manual.",
            ]);

            $processed = $this->processUnprocessedLogs();

            return [
                'device_id' => $device->id,
                'device_name' => $device->name,
                'pulled_count' => 0,
                'inserted_raw_count' => 0,
                'duplicate_skipped_count' => 0,
                'processed_count' => $processed['processed_count'],
                'unmatched_pin_count' => $processed['unmatched_pin_count'],
                'status' => $device->last_status,
            ];
        }

        try {
            $records = $this->tcpClient->pullAttendanceLogs($device, $timeoutSeconds);
            $ingest = $this->storeRawRecords($records, $device->id);
            $processed = $this->processUnprocessedLogs();

            $statusText = "OK: {$ingest['inserted']} log baru ditarik, {$ingest['duplicates']} duplikat dilewati, {$processed['processed_count']} diproses.";
            $device->update([
                'connection_status' => 'ONLINE',
                'last_synced_at' => now(),
                'last_status' => $statusText,
            ]);

            $this->auditLogService->record('fingerprint_device.synced', $device, null, [
                'pulled_count' => count($records),
                'inserted_raw_count' => $ingest['inserted'],
                'processed_count' => $processed['processed_count'],
            ]);

            return [
                'device_id' => $device->id,
                'device_name' => $device->name,
                'pulled_count' => count($records),
                'inserted_raw_count' => $ingest['inserted'],
                'duplicate_skipped_count' => $ingest['duplicates'],
                'processed_count' => $processed['processed_count'],
                'unmatched_pin_count' => $processed['unmatched_pin_count'],
                'status' => $statusText,
            ];
        } catch (Throwable $exception) {
            $device->update([
                'connection_status' => 'OFFLINE',
                'last_synced_at' => now(),
                'last_status' => 'ERROR: '.$exception->getMessage(),
            ]);

            throw new DomainException("Gagal menarik data dari {$device->name} ({$device->ip_address}): {$exception->getMessage()}");
        }
    }

    /**
     * Sync all active ZK_TCP fingerprint devices safely (capturing per-device network errors).
     *
     * @return list<array<string, mixed>>
     */
    public function syncAllActiveDevices(?string $filterCodeOrId = null): array
    {
        $query = FingerprintDevice::query()->where('is_active', true)->orderBy('id');

        if ($filterCodeOrId !== null && trim($filterCodeOrId) !== '') {
            $val = trim($filterCodeOrId);
            $query->where(static function ($q) use ($val): void {
                if (is_numeric($val)) {
                    $q->where('id', (int) $val)->orWhere('code', $val);
                } else {
                    $q->where('code', strtoupper($val));
                }
            });
        }

        $results = [];
        foreach ($query->get() as $device) {
            try {
                $results[] = $this->syncDevice($device);
            } catch (Throwable $exception) {
                $results[] = [
                    'device_id' => $device->id,
                    'device_name' => $device->name,
                    'pulled_count' => 0,
                    'inserted_raw_count' => 0,
                    'duplicate_skipped_count' => 0,
                    'processed_count' => 0,
                    'unmatched_pin_count' => 0,
                    'status' => 'ERROR: '.$exception->getMessage(),
                ];
            }
        }

        // Also process any already-queued unprocessed raw logs (e.g., ADMS push or manual uploads)
        $this->processUnprocessedLogs();

        return $results;
    }

    /**
     * Ingest uploaded machine log file (.dat / .txt / .csv / .xlsx) into attendance_raw_logs and process.
     *
     * @return array{
     *   total_lines: int,
     *   inserted_raw_count: int,
     *   duplicate_skipped_count: int,
     *   processed_count: int,
     *   unmatched_pin_count: int,
     *   errors: list<string>
     * }
     */
    public function ingestLogFile(UploadedFile $file, ?FingerprintDevice $device = null): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: ($file->guessExtension() ?? 'dat'));
        $records = [];
        $errors = [];

        if ($ext === 'xlsx') {
            $rows = SpreadsheetHelper::parse($file->getRealPath(), 'xlsx');
            foreach ($rows as $row) {
                $d = $row['data'];
                $pin = trim((string) ($d['fingerprint_pin'] ?? $d['pin'] ?? $d['employee_code'] ?? $d['nik'] ?? ''));
                $ts = trim((string) ($d['scanned_at'] ?? $d['timestamp'] ?? $d['datetime'] ?? $d['waktu'] ?? ''));
                if ($pin === '' || $ts === '') {
                    $errors[] = "Baris {$row['row_number']}: PIN atau waktu scan kosong.";
                    continue;
                }
                $records[] = [
                    'fingerprint_pin' => $pin,
                    'scanned_at' => $this->normalizeTimestamp($ts),
                    'verify_mode' => (int) ($d['verify_mode'] ?? 1),
                    'in_out_mode' => $this->normalizeInOutMode($d['in_out_mode'] ?? $d['punch_type'] ?? $d['status'] ?? '0'),
                    'raw_payload' => $d,
                ];
            }
        } else {
            // Supports attlog.dat (tab/space separated) & .csv/.txt
            $content = (string) file_get_contents($file->getRealPath());
            $lines = preg_split('/\r\n|\r|\n/', trim($content)) ?: [];

            $headerMap = null;
            foreach ($lines as $idx => $rawLine) {
                $line = preg_replace('/^\xEF\xBB\xBF/', '', trim($rawLine)) ?? trim($rawLine);
                if ($line === '') {
                    continue;
                }

                // Detect delimiter: tab, semicolon, comma, or whitespace (attlog.dat)
                if (str_contains($line, "\t")) {
                    $cols = array_map('trim', explode("\t", $line));
                } elseif (str_contains($line, ';')) {
                    $cols = array_map('trim', str_getcsv($line, ';'));
                } elseif (str_contains($line, ',')) {
                    $cols = array_map('trim', str_getcsv($line, ','));
                } else {
                    // Standard attlog.dat whitespace separation where datetime might have space ("PIN 2026-11-30 07:25:00 1 0 1 0")
                    $cols = preg_split('/\s+/', $line) ?: [];
                    if (count($cols) >= 3 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $cols[1]) === 1 && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $cols[2]) === 1) {
                        $datetime = $cols[1].' '.$cols[2];
                        $rest = array_slice($cols, 3);
                        $cols = array_merge([$cols[0], $datetime], $rest);
                    }
                }

                if ($idx === 0 && $this->looksLikeHeader($cols)) {
                    $headerMap = array_map(static fn (string $h): string => strtolower(str_replace(' ', '_', trim($h))), $cols);
                    continue;
                }

                try {
                    if ($headerMap !== null) {
                        $assoc = [];
                        foreach ($headerMap as $i => $key) {
                            $assoc[$key] = $cols[$i] ?? '';
                        }
                        $pin = trim((string) ($assoc['fingerprint_pin'] ?? $assoc['pin'] ?? $assoc['employee_code'] ?? $assoc['nik'] ?? ($cols[0] ?? '')));
                        $ts = trim((string) ($assoc['scanned_at'] ?? $assoc['timestamp'] ?? $assoc['datetime'] ?? $assoc['waktu'] ?? ($cols[1] ?? '')));
                        $inOut = $this->normalizeInOutMode($assoc['in_out_mode'] ?? $assoc['punch_type'] ?? $assoc['status'] ?? ($cols[2] ?? '0'));
                        $verify = (int) ($assoc['verify_mode'] ?? ($cols[3] ?? 1));
                    } else {
                        $pin = trim((string) ($cols[0] ?? ''));
                        $ts = trim((string) ($cols[1] ?? ''));
                        // ZKTeco attlog.dat: [0]=PIN, [1]=Datetime, [2]=DeviceID/InOut?, [3]=InOut/Verify
                        // If 4+ columns like [PIN, Datetime, State/InOut, Verify, ...], column[2] is status/inOut (or reserved 1 then inOut[3]).
                        $inOut = $this->normalizeInOutMode($cols[2] ?? '0');
                        $verify = (int) ($cols[3] ?? 1);
                    }

                    if ($pin === '' || $ts === '') {
                        $errors[] = 'Baris '.($idx + 1).': PIN atau timestamp kosong.';
                        continue;
                    }

                    $records[] = [
                        'fingerprint_pin' => $pin,
                        'scanned_at' => $this->normalizeTimestamp($ts),
                        'verify_mode' => $verify,
                        'in_out_mode' => $inOut,
                        'raw_payload' => ['raw_line' => $line],
                    ];
                } catch (Throwable $exception) {
                    $errors[] = 'Baris '.($idx + 1).': '.$exception->getMessage();
                }
            }
        }

        $ingest = $this->storeRawRecords($records, $device?->id);
        $processed = $this->processUnprocessedLogs();

        if ($device !== null) {
            $device->update([
                'last_synced_at' => now(),
                'last_status' => "Import file {$file->getClientOriginalName()}: {$ingest['inserted']} baru, {$ingest['duplicates']} duplikat.",
            ]);
        }

        return [
            'total_lines' => count($records) + count($errors),
            'inserted_raw_count' => $ingest['inserted'],
            'duplicate_skipped_count' => $ingest['duplicates'],
            'processed_count' => $processed['processed_count'],
            'unmatched_pin_count' => $processed['unmatched_pin_count'],
            'errors' => $errors,
        ];
    }

    /**
     * Process all unprocessed attendance_raw_logs into attendances (matching schedule + approved overtime).
     *
     * @return array{processed_count: int, unmatched_pin_count: int}
     */
    public function processUnprocessedLogs(): array
    {
        $rawLogs = AttendanceRawLog::query()
            ->with('device')
            ->where('is_processed', false)
            ->orderBy('scanned_at')
            ->get();

        $processedCount = 0;
        $unmatchedCount = 0;

        foreach ($rawLogs as $rawLog) {
            $employee = $rawLog->employee_id !== null
                ? Employee::query()->find($rawLog->employee_id)
                : Employee::query()
                    ->where('fingerprint_pin', $rawLog->fingerprint_pin)
                    ->orWhere('employee_code', $rawLog->fingerprint_pin)
                    ->first();

            if ($employee === null) {
                $unmatchedCount++;
                continue;
            }

            if ($rawLog->employee_id === null) {
                $rawLog->employee_id = $employee->id;
            }

            $scannedAt = CarbonImmutable::instance($rawLog->scanned_at);
            $punchType = $this->resolvePunchType($employee, $rawLog->in_out_mode, $scannedAt);

            $attLog = $this->fingerprintLogImportService->recordPunch(
                employee: $employee,
                punchType: $punchType,
                punchedAtStr: $scannedAt->format('Y-m-d H:i:s'),
                source: 'FINGERPRINT',
                device: $rawLog->device,
                devicePin: $rawLog->fingerprint_pin,
                rawPayload: $rawLog->raw_payload,
            );

            // Sync approved overtime if employee has an approved OVERTIME request on that date
            $attendanceDate = $this->resolveShiftDate($employee, $punchType, $scannedAt);
            $this->applyApprovedOvertimeIfPresent($employee, $attendanceDate);

            $rawLog->is_processed = true;
            $rawLog->save();
            $processedCount++;
        }

        return [
            'processed_count' => $processedCount,
            'unmatched_pin_count' => $unmatchedCount,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array{inserted: int, duplicates: int}
     */
    private function storeRawRecords(array $records, ?int $deviceId): array
    {
        if (count($records) === 0) {
            return ['inserted' => 0, 'duplicates' => 0];
        }

        $pins = array_values(array_unique(array_column($records, 'fingerprint_pin')));
        $employeeMap = Employee::query()
            ->whereIn('fingerprint_pin', $pins)
            ->orWhereIn('employee_code', $pins)
            ->get(['id', 'fingerprint_pin', 'employee_code'])
            ->reduce(static function (array $carry, Employee $emp): array {
                if ($emp->fingerprint_pin !== null && $emp->fingerprint_pin !== '') {
                    $carry[$emp->fingerprint_pin] = $emp->id;
                }
                $carry[$emp->employee_code] = $emp->id;

                return $carry;
            }, []);

        $inserted = 0;
        $duplicates = 0;

        foreach ($records as $record) {
            $pin = trim((string) $record['fingerprint_pin']);
            $scannedAt = $record['scanned_at'];

            $exists = AttendanceRawLog::query()
                ->where('fingerprint_pin', $pin)
                ->where('scanned_at', $scannedAt)
                ->exists();

            if ($exists) {
                $duplicates++;
                continue;
            }

            AttendanceRawLog::query()->create([
                'device_id' => $deviceId,
                'fingerprint_pin' => $pin,
                'employee_id' => $employeeMap[$pin] ?? null,
                'scanned_at' => $scannedAt,
                'verify_mode' => (int) ($record['verify_mode'] ?? 1),
                'in_out_mode' => (int) ($record['in_out_mode'] ?? 0),
                'is_processed' => false,
                'raw_payload' => $record['raw_payload'] ?? null,
            ]);
            $inserted++;
        }

        return ['inserted' => $inserted, 'duplicates' => $duplicates];
    }

    private function resolvePunchType(Employee $employee, int $inOutMode, CarbonImmutable $scannedAt): AttendancePunchType
    {
        if (in_array($inOutMode, [1, 5], true)) {
            return AttendancePunchType::CLOCK_OUT;
        }
        if ($inOutMode === 2) {
            return AttendancePunchType::BREAK_START;
        }
        if ($inOutMode === 3) {
            return AttendancePunchType::BREAK_END;
        }

        // Smart inference when machine sends all scans with in_out_mode = 0:
        // 1. Check Shift 3 cross-day check-out before 11:00 if previous day has open clock_in
        if ($scannedAt->hour < 11) {
            $prevDate = $scannedAt->subDay()->toDateString();
            $openPrev = Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('date', $prevDate)
                ->whereNotNull('clock_in')
                ->whereNull('clock_out')
                ->first();

            if ($openPrev !== null && CarbonImmutable::instance($openPrev->clock_in)->diffInMinutes($scannedAt) >= 60) {
                return AttendancePunchType::CLOCK_OUT;
            }
        }

        // 2. Same-day second tap >= 60 mins after clock_in -> CLOCK_OUT
        $sameDay = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', $scannedAt->toDateString())
            ->whereNotNull('clock_in')
            ->first();

        if ($sameDay !== null && CarbonImmutable::instance($sameDay->clock_in)->diffInMinutes($scannedAt) >= 60) {
            return AttendancePunchType::CLOCK_OUT;
        }

        return AttendancePunchType::CLOCK_IN;
    }

    private function resolveShiftDate(Employee $employee, AttendancePunchType $punchType, CarbonImmutable $scannedAt): string
    {
        if ($punchType === AttendancePunchType::CLOCK_OUT && $scannedAt->hour < 11) {
            $prevDate = $scannedAt->subDay()->toDateString();
            $hasPrev = Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('date', $prevDate)
                ->whereNotNull('clock_in')
                ->exists();
            if ($hasPrev) {
                return $prevDate;
            }
        }

        return $scannedAt->toDateString();
    }

    private function applyApprovedOvertimeIfPresent(Employee $employee, string $attendanceDate): void
    {
        /** @var Attendance|null $attendance */
        $attendance = Attendance::query()
            ->with(['workPattern', 'shift'])
            ->where('employee_id', $employee->id)
            ->whereDate('date', $attendanceDate)
            ->first();

        if ($attendance === null || $attendance->clock_in === null || $attendance->clock_out === null) {
            return;
        }

        /** @var LeaveRequest|null $approvedOt */
        $approvedOt = LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->where('application_type', LeavePermitType::OVERTIME->value)
            ->whereIn('status', [LeaveRequestStatus::APPROVED->value, LeaveRequestStatus::APPROVED_HRD->value])
            ->whereDate('start_date', '<=', $attendanceDate)
            ->whereDate('end_date', '>=', $attendanceDate)
            ->first();

        if ($approvedOt === null) {
            return;
        }

        $schedule = $this->shiftScheduleService->resolveEffectiveSchedule($employee, CarbonImmutable::parse($attendanceDate));
        $pattern = $schedule['work_pattern'] ?? $attendance->workPattern;
        $times = $pattern?->effectiveTimesForDate(CarbonImmutable::parse($attendanceDate)) ?? [
            'start_time' => $attendance->shift?->start_time ?? '07:30:00',
            'end_time' => $attendance->shift?->end_time ?? '16:30:00',
        ];

        $clockOutAt = CarbonImmutable::instance($attendance->clock_out);
        $scheduledStart = CarbonImmutable::parse($attendanceDate.' '.$times['start_time'], $clockOutAt->getTimezone());
        $scheduledEnd = CarbonImmutable::parse($attendanceDate.' '.$times['end_time'], $clockOutAt->getTimezone());
        if ($scheduledEnd->lte($scheduledStart)) {
            $scheduledEnd = $scheduledEnd->addDay();
        }

        if ($clockOutAt->lte($scheduledEnd)) {
            return;
        }

        $actualOtMinutes = (int) floor($scheduledEnd->diffInSeconds($clockOutAt) / 60);
        $approvedReg = (int) ($approvedOt->overtime_minutes ?? 0);
        $approvedNight = (int) ($approvedOt->late_night_overtime_minutes ?? 0);
        $approvedTotal = $approvedReg + $approvedNight;
        if ($approvedTotal <= 0 && $approvedOt->requested_hours > 0) {
            $approvedTotal = (int) round(((float) $approvedOt->requested_hours) * 60);
            $approvedReg = $approvedTotal;
        }

        $effectiveTotal = min($actualOtMinutes, max($approvedTotal, 0));
        if ($effectiveTotal <= 0) {
            return;
        }

        $effectiveNight = min($approvedNight, $effectiveTotal);
        $effectiveReg = max(0, $effectiveTotal - $effectiveNight);

        $attendance->overtime_minutes = $effectiveReg;
        $attendance->late_night_overtime_minutes = $effectiveNight;
        $attendance->save();
    }

    private function normalizeTimestamp(string $raw): string
    {
        $ts = trim($raw);
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'd/m/Y H:i:s', 'd/m/Y H:i', 'd-m-Y H:i:s'] as $fmt) {
            try {
                $dt = CarbonImmutable::createFromFormat('!'.$fmt, $ts);
                if ($dt !== false) {
                    return $dt->format('Y-m-d H:i:s');
                }
            } catch (Throwable) {
                // next
            }
        }

        return CarbonImmutable::parse($ts)->format('Y-m-d H:i:s');
    }

    private function normalizeInOutMode(mixed $raw): int
    {
        if (is_numeric((string) $raw)) {
            return (int) $raw;
        }

        $upper = strtoupper(trim((string) $raw));

        return match ($upper) {
            'OUT', 'CHECKOUT', 'CHECK_OUT', 'CLOCK_OUT', 'KELUAR', 'PULANG' => 1,
            'BREAK_START', 'BREAK_OUT' => 2,
            'BREAK_END', 'BREAK_IN' => 3,
            default => 0,
        };
    }

    /**
     * @param  list<string>  $cols
     */
    private function looksLikeHeader(array $cols): bool
    {
        $joined = strtolower(implode(' ', $cols));

        return str_contains($joined, 'pin')
            || str_contains($joined, 'employee')
            || str_contains($joined, 'scanned')
            || str_contains($joined, 'time');
    }
}
