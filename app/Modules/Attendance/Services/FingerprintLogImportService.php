<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Enums\AttendancePunchType;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\AttendanceLog;
use App\Modules\Attendance\Models\FingerprintDevice;
use App\Modules\Attendance\Models\Shift;
use App\Modules\Attendance\Models\WorkPattern;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\RBAC\Services\AuditLogService;
use App\Shared\Exceptions\DomainException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class FingerprintLogImportService
{
    public function __construct(
        private readonly ShiftScheduleService $shiftScheduleService,
        private readonly WorkPatternCalendarService $workPatternCalendarService,
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function upsertDevice(array $data, ?FingerprintDevice $device = null): FingerprintDevice
    {
        return DB::transaction(function () use ($data, $device): FingerprintDevice {
            $oldValues = $device?->toArray();

            $code = ! empty($data['code'])
                ? strtoupper(trim((string) $data['code']))
                : 'FP-'.strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $data['name']) ?: 'DEV', 0, 8)).'-'.random_int(10, 99);

            /** @var FingerprintDevice $saved */
            $saved = FingerprintDevice::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name' => trim((string) $data['name']),
                    'location' => trim((string) $data['location']),
                    'ip_address' => $data['ip_address'] ?? null,
                    'port' => isset($data['port']) ? (int) $data['port'] : 4370,
                    'comm_key' => isset($data['comm_key']) ? (int) $data['comm_key'] : ($device?->comm_key ?? 0),
                    'protocol' => (string) ($data['protocol'] ?? ($device?->protocol ?? 'ZK_TCP')),
                    'serial_number' => $data['serial_number'] ?? null,
                    'connection_status' => (string) ($data['connection_status'] ?? 'ONLINE'),
                    'last_synced_at' => $data['last_synced_at'] ?? ($device?->last_synced_at ?? now()),
                    'last_status' => $data['last_status'] ?? $device?->last_status,
                    'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                ],
            );

            $this->auditLogService->record(
                event: $device === null ? 'fingerprint_device.created' : 'fingerprint_device.updated',
                auditable: $saved,
                oldValues: $oldValues,
                newValues: $saved->toArray(),
            );

            return $saved;
        });
    }

    /**
     * Record a single time punch (CLOCK_IN, CLOCK_OUT, BREAK_START, BREAK_END) from Fingerprint, Manual, or Mobile
     * and synchronize the daily attendance summary record.
     */
    public function recordPunch(
        Employee $employee,
        AttendancePunchType $punchType,
        string $punchedAtStr,
        string $source = 'MANUAL',
        ?FingerprintDevice $device = null,
        ?string $devicePin = null,
        ?array $rawPayload = null,
    ): AttendanceLog {
        $punchedAt = CarbonImmutable::parse($punchedAtStr);

        return DB::transaction(function () use ($employee, $punchType, $punchedAt, $source, $device, $devicePin, $rawPayload): AttendanceLog {
            $attendanceDate = $this->resolveAttendanceDateForPunch($employee, $punchType, $punchedAt);

            $existingAttendance = Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('date', $attendanceDate)
                ->lockForUpdate()
                ->first();

            if ($existingAttendance !== null && $existingAttendance->is_locked) {
                throw new DomainException("Attendance record for {$attendanceDate} is locked by Monthly Closing.");
            }

            $isAbnormal = false;
            $abnormalReason = null;

            $recentDuplicate = AttendanceLog::query()
                ->where('employee_id', $employee->id)
                ->where('punch_type', $punchType->value)
                ->whereBetween('punched_at', [$punchedAt->subMinutes(2), $punchedAt->addMinutes(2)])
                ->exists();

            if ($recentDuplicate) {
                $isAbnormal = true;
                $abnormalReason = 'Duplikasi stempel dalam rentang < 2 menit';
            }

            if ($punchType === AttendancePunchType::CLOCK_OUT && ($existingAttendance === null || $existingAttendance->clock_in === null)) {
                $isAbnormal = true;
                $abnormalReason = 'Stempel Keluar tanpa catatan Masuk (Clock-In)';
            }

            /** @var AttendanceLog $log */
            $log = AttendanceLog::query()->create([
                'employee_id' => $employee->id,
                'fingerprint_device_id' => $device?->id,
                'punch_type' => $punchType->value,
                'punched_at' => $punchedAt,
                'source' => $source,
                'device_pin' => $devicePin ?? $employee->fingerprint_pin,
                'is_abnormal' => $isAbnormal,
                'abnormal_reason' => $abnormalReason,
                'raw_payload' => $rawPayload,
            ]);

            $this->syncDailyAttendanceFromPunch($employee, $attendanceDate, $punchType, $punchedAt, $source, $isAbnormal, $abnormalReason);

            if ($device !== null) {
                $device->update(['last_synced_at' => now()]);
            }

            return $log->load(['employee:id,employee_code,full_name', 'device:id,code,name,location']);
        });
    }

    /**
     * Parse CSV / TSV batch rows exported from Excel or Fingerprint terminals and import them.
     *
     * @return array{imported_count: int, abnormal_count: int, skipped_count: int, errors: list<string>}
     */
    public function importCsvContent(string $csvContent, ?int $deviceId = null): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csvContent)) ?: [];
        if (count($lines) === 0) {
            throw new DomainException('File log sidik jari kosong.');
        }

        $firstLine = $lines[0];
        $delimiter = str_contains($firstLine, ';') ? ';' : (str_contains($firstLine, "\t") ? "\t" : ',');

        $rows = [];
        $header = null;

        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cols = str_getcsv($line, $delimiter);
            if ($index === 0 && $this->looksLikeHeader($cols)) {
                $header = array_map(static fn (?string $h): string => strtolower(trim((string) $h)), $cols);
                continue;
            }

            if ($header !== null) {
                $assoc = [];
                foreach ($header as $colIdx => $colName) {
                    $assoc[$colName] = isset($cols[$colIdx]) ? trim((string) $cols[$colIdx]) : '';
                }
                $rows[] = [
                    'employee_identifier' => $assoc['employee_code'] ?? $assoc['pin'] ?? $assoc['fingerprint_pin'] ?? $assoc['nik'] ?? ($cols[0] ?? ''),
                    'punched_at' => $assoc['punched_at'] ?? $assoc['timestamp'] ?? $assoc['datetime'] ?? $assoc['waktu'] ?? ($cols[1] ?? ''),
                    'punch_type' => $assoc['punch_type'] ?? $assoc['type'] ?? $assoc['status'] ?? ($cols[2] ?? 'CLOCK_IN'),
                ];
            } else {
                $rows[] = [
                    'employee_identifier' => trim((string) ($cols[0] ?? '')),
                    'punched_at' => trim((string) ($cols[1] ?? '')),
                    'punch_type' => trim((string) ($cols[2] ?? 'CLOCK_IN')),
                ];
            }
        }

        return $this->importBatch($rows, $deviceId);
    }

    /**
     * @param  list<array{employee_identifier?: string, employee_code?: string, fingerprint_pin?: string, punched_at: string, punch_type?: string}>  $rows
     * @return array{imported_count: int, abnormal_count: int, skipped_count: int, errors: list<string>}
     */
    public function importBatch(array $rows, ?int $deviceId = null): array
    {
        $device = $deviceId !== null ? FingerprintDevice::query()->find($deviceId) : null;

        $imported = 0;
        $abnormal = 0;
        $skipped = 0;
        $errors = [];

        foreach ($rows as $idx => $row) {
            $identifier = trim((string) ($row['employee_identifier'] ?? $row['employee_code'] ?? $row['fingerprint_pin'] ?? ''));
            $punchedAtStr = trim((string) ($row['punched_at'] ?? ''));
            $rawPunchType = strtoupper(trim((string) ($row['punch_type'] ?? 'CLOCK_IN')));

            if ($identifier === '' || $punchedAtStr === '') {
                $skipped++;
                $errors[] = 'Baris '.($idx + 1).': kode karyawan/PIN atau waktu kosong.';
                continue;
            }

            $employee = Employee::query()
                ->where('employee_code', $identifier)
                ->orWhere('fingerprint_pin', $identifier)
                ->first();

            if ($employee === null) {
                $skipped++;
                $errors[] = 'Baris '.($idx + 1).": karyawan [{$identifier}] tidak ditemukan.";
                continue;
            }

            $punchType = $this->normalizePunchType($rawPunchType);

            try {
                $log = $this->recordPunch(
                    employee: $employee,
                    punchType: $punchType,
                    punchedAtStr: $punchedAtStr,
                    source: 'FINGERPRINT',
                    device: $device,
                    devicePin: $identifier,
                    rawPayload: $row,
                );
                $imported++;
                if ($log->is_abnormal) {
                    $abnormal++;
                }
            } catch (\Throwable $e) {
                $skipped++;
                $errors[] = 'Baris '.($idx + 1).': '.$e->getMessage();
            }
        }

        return [
            'imported_count' => $imported,
            'abnormal_count' => $abnormal,
            'skipped_count' => $skipped,
            'errors' => $errors,
        ];
    }

    private function resolveAttendanceDateForPunch(Employee $employee, AttendancePunchType $punchType, CarbonImmutable $punchedAt): string
    {
        if ($punchType === AttendancePunchType::CLOCK_OUT && $punchedAt->hour < 11) {
            // Handle overnight Shift 3 clock-out on the following morning
            $prevDate = $punchedAt->subDay()->toDateString();
            $openPrev = Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('date', $prevDate)
                ->whereNotNull('clock_in')
                ->whereNull('clock_out')
                ->first();
            if ($openPrev !== null) {
                return $prevDate;
            }
        }

        return $punchedAt->toDateString();
    }

    private function syncDailyAttendanceFromPunch(
        Employee $employee,
        string $attendanceDate,
        AttendancePunchType $punchType,
        CarbonImmutable $punchedAt,
        string $source,
        bool $isAbnormal,
        ?string $abnormalReason,
    ): void {
        $schedule = $this->shiftScheduleService->resolveEffectiveSchedule($employee, CarbonImmutable::parse($attendanceDate));
        /** @var WorkPattern|null $pattern */
        $pattern = $schedule['work_pattern'];
        /** @var Shift|null $shift */
        $shift = $schedule['shift'];

        if ($shift === null) {
            $patterns = $this->workPatternCalendarService->ensureDefaultPatterns();
            $pattern = $pattern ?? $patterns->first();
            $shift = $pattern?->shift ?? Shift::query()->first();
        }

        /** @var Attendance $attendance */
        $attendance = Attendance::query()->firstOrNew([
            'employee_id' => $employee->id,
            'date' => $attendanceDate,
        ]);

        if (! $attendance->exists) {
            $attendance->shift_id = $shift?->id;
            $attendance->work_pattern_id = $pattern?->id;
            $attendance->late_minutes = 0;
            $attendance->early_leave_minutes = 0;
            $attendance->work_duration_minutes = 0;
            $attendance->overtime_minutes = 0;
            $attendance->late_night_overtime_minutes = 0;
            $attendance->status = AttendanceStatus::PRESENT->value;
        }

        $attendance->source = $source;

        if ($punchType === AttendancePunchType::CLOCK_IN) {
            if ($attendance->clock_in === null || $punchedAt->lt(CarbonImmutable::instance($attendance->clock_in))) {
                $attendance->clock_in = $punchedAt;
            }
        } elseif ($punchType === AttendancePunchType::CLOCK_OUT) {
            if ($attendance->clock_out === null || $punchedAt->gt(CarbonImmutable::instance($attendance->clock_out))) {
                $attendance->clock_out = $punchedAt;
            }
        } elseif ($punchType === AttendancePunchType::BREAK_START) {
            $attendance->break_start_at = $punchedAt;
        } elseif ($punchType === AttendancePunchType::BREAK_END) {
            $attendance->break_end_at = $punchedAt;
        }

        $this->recalculateAttendanceMetrics($attendance, $pattern, $shift, $attendanceDate);

        if ($isAbnormal) {
            $attendance->is_abnormal = true;
            $attendance->abnormal_reason = $abnormalReason;
        } elseif ($attendance->clock_in === null && $attendance->clock_out !== null) {
            $attendance->is_abnormal = true;
            $attendance->abnormal_reason = 'Stempel Keluar tanpa Masuk';
        }

        $attendance->save();
    }

    public function recalculateAttendanceMetrics(
        Attendance $attendance,
        ?WorkPattern $pattern,
        ?Shift $shift,
        string $attendanceDate,
    ): void {
        $dateObj = CarbonImmutable::parse($attendanceDate);
        $times = $pattern?->effectiveTimesForDate($dateObj) ?? [
            'start_time' => $shift?->start_time ?? '07:30:00',
            'end_time' => $shift?->end_time ?? '16:30:00',
        ];
        $graceMinutes = $pattern?->late_grace_period_minutes ?? $shift?->late_grace_period_minutes ?? 0;

        if ($attendance->clock_in !== null) {
            $clockInAt = CarbonImmutable::instance($attendance->clock_in);
            $scheduledStart = CarbonImmutable::parse($attendanceDate.' '.$times['start_time'], $clockInAt->getTimezone());
            $graceDeadline = $scheduledStart->addMinutes($graceMinutes);

            if ($clockInAt->lte($graceDeadline)) {
                $attendance->late_minutes = 0;
                $attendance->status = AttendanceStatus::PRESENT->value;
            } else {
                $attendance->late_minutes = (int) floor($scheduledStart->diffInSeconds($clockInAt) / 60);
                $attendance->status = AttendanceStatus::LATE->value;
            }
        }

        if ($attendance->clock_in !== null && $attendance->clock_out !== null) {
            $clockInAt = CarbonImmutable::instance($attendance->clock_in);
            $clockOutAt = CarbonImmutable::instance($attendance->clock_out);

            if ($clockOutAt->gte($clockInAt)) {
                $attendance->work_duration_minutes = (int) floor($clockInAt->diffInSeconds($clockOutAt) / 60);
            }

            $scheduledStart = CarbonImmutable::parse($attendanceDate.' '.$times['start_time'], $clockOutAt->getTimezone());
            $scheduledEnd = CarbonImmutable::parse($attendanceDate.' '.$times['end_time'], $clockOutAt->getTimezone());
            if ($scheduledEnd->lte($scheduledStart)) {
                $scheduledEnd = $scheduledEnd->addDay();
            }

            $attendance->early_leave_minutes = $clockOutAt->lt($scheduledEnd)
                ? (int) floor($clockOutAt->diffInSeconds($scheduledEnd) / 60)
                : 0;
        }
    }

    private function normalizePunchType(string $raw): AttendancePunchType
    {
        return match ($raw) {
            '0', 'IN', 'CHECKIN', 'CHECK_IN', 'CLOCK_IN', 'MASUK' => AttendancePunchType::CLOCK_IN,
            '1', 'OUT', 'CHECKOUT', 'CHECK_OUT', 'CLOCK_OUT', 'KELUAR', 'PULANG' => AttendancePunchType::CLOCK_OUT,
            '2', 'BREAK_START', 'BREAK_OUT', 'ISTIRAHAT_MULAI' => AttendancePunchType::BREAK_START,
            '3', 'BREAK_END', 'BREAK_IN', 'ISTIRAHAT_SELESAI' => AttendancePunchType::BREAK_END,
            default => AttendancePunchType::CLOCK_IN,
        };
    }

    /**
     * @param  array<int, string|null>  $cols
     */
    private function looksLikeHeader(array $cols): bool
    {
        $joined = strtolower(implode(' ', array_map(static fn (?string $c): string => (string) $c, $cols)));

        return str_contains($joined, 'employee') || str_contains($joined, 'pin') || str_contains($joined, 'punch') || str_contains($joined, 'time');
    }
}
