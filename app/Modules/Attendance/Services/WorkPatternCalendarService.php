<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Enums\CalendarDayType;
use App\Modules\Attendance\Enums\WorkPatternCategory;
use App\Modules\Attendance\Models\AnnualCalendar;
use App\Modules\Attendance\Models\CalendarChangeLog;
use App\Modules\Attendance\Models\Shift;
use App\Modules\Attendance\Models\WorkPattern;
use App\Modules\RBAC\Services\AuditLogService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class WorkPatternCalendarService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Ensure standard Indonesian operational work patterns exist in the database.
     *
     * @return Collection<int, WorkPattern>
     */
    public function ensureDefaultPatterns(): Collection
    {
        $definitions = [
            [
                'code' => 'NON_SHIFT',
                'name' => 'Non-Shift (Senin–Kamis 07:30–16:30, Jumat 07:30–17:00)',
                'category' => WorkPatternCategory::NON_SHIFT->value,
                'is_overnight' => false,
                'start_time' => '07:30:00',
                'end_time' => '16:30:00',
                'break_start_time' => '12:00:00',
                'break_end_time' => '13:00:00',
                'friday_start_time' => '07:30:00',
                'friday_end_time' => '17:00:00',
                'friday_break_start_time' => '11:30:00',
                'friday_break_end_time' => '13:00:00',
                'late_grace_period_minutes' => 5,
                'rotation_order' => null,
            ],
            [
                'code' => 'SHIFT_1',
                'name' => 'Shift 1 (Pagi 07:30–15:30)',
                'category' => WorkPatternCategory::SHIFT->value,
                'is_overnight' => false,
                'start_time' => '07:30:00',
                'end_time' => '15:30:00',
                'break_start_time' => '12:00:00',
                'break_end_time' => '13:00:00',
                'friday_start_time' => null,
                'friday_end_time' => null,
                'friday_break_start_time' => null,
                'friday_break_end_time' => null,
                'late_grace_period_minutes' => 5,
                'rotation_order' => 1,
            ],
            [
                'code' => 'SHIFT_2',
                'name' => 'Shift 2 (Sore 15:30–23:30)',
                'category' => WorkPatternCategory::SHIFT->value,
                'is_overnight' => false,
                'start_time' => '15:30:00',
                'end_time' => '23:30:00',
                'break_start_time' => '18:00:00',
                'break_end_time' => '19:00:00',
                'friday_start_time' => null,
                'friday_end_time' => null,
                'friday_break_start_time' => null,
                'friday_break_end_time' => null,
                'late_grace_period_minutes' => 5,
                'rotation_order' => 2,
            ],
            [
                'code' => 'SHIFT_3',
                'name' => 'Shift 3 (Malam Lintas Hari 23:30–07:30)',
                'category' => WorkPatternCategory::SHIFT->value,
                'is_overnight' => true,
                'start_time' => '23:30:00',
                'end_time' => '07:30:00',
                'break_start_time' => '04:00:00',
                'break_end_time' => '05:00:00',
                'friday_start_time' => null,
                'friday_end_time' => null,
                'friday_break_start_time' => null,
                'friday_break_end_time' => null,
                'late_grace_period_minutes' => 5,
                'rotation_order' => 3,
            ],
        ];

        return DB::transaction(function () use ($definitions): Collection {
            foreach ($definitions as $def) {
                $shift = Shift::query()->firstOrCreate(
                    ['name' => $def['code']],
                    [
                        'start_time' => $def['start_time'],
                        'end_time' => $def['end_time'],
                        'late_grace_period_minutes' => $def['late_grace_period_minutes'],
                        'is_active' => true,
                    ],
                );

                WorkPattern::query()->updateOrCreate(
                    ['code' => $def['code']],
                    [
                        ...$def,
                        'shift_id' => $shift->id,
                        'is_active' => true,
                    ],
                );
            }

            return WorkPattern::query()->orderByRaw('COALESCE(rotation_order, 0) ASC')->orderBy('id')->get();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function upsertWorkPattern(array $data, ?WorkPattern $existing = null): WorkPattern
    {
        return DB::transaction(function () use ($data, $existing): WorkPattern {
            $oldValues = $existing?->toArray();

            $shift = $existing?->shift ?? Shift::query()->firstOrCreate(
                ['name' => (string) $data['code']],
                [
                    'start_time' => (string) $data['start_time'],
                    'end_time' => (string) $data['end_time'],
                    'late_grace_period_minutes' => (int) ($data['late_grace_period_minutes'] ?? 0),
                    'is_active' => true,
                ],
            );

            $shift->update([
                'start_time' => (string) $data['start_time'],
                'end_time' => (string) $data['end_time'],
                'late_grace_period_minutes' => (int) ($data['late_grace_period_minutes'] ?? 0),
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);

            /** @var WorkPattern $pattern */
            $pattern = WorkPattern::query()->updateOrCreate(
                ['code' => strtoupper(trim((string) $data['code']))],
                [
                    'name' => (string) $data['name'],
                    'category' => (string) ($data['category'] ?? WorkPatternCategory::NON_SHIFT->value),
                    'shift_id' => $shift->id,
                    'is_overnight' => (bool) ($data['is_overnight'] ?? false),
                    'start_time' => (string) $data['start_time'],
                    'end_time' => (string) $data['end_time'],
                    'break_start_time' => $data['break_start_time'] ?? null,
                    'break_end_time' => $data['break_end_time'] ?? null,
                    'friday_start_time' => $data['friday_start_time'] ?? null,
                    'friday_end_time' => $data['friday_end_time'] ?? null,
                    'friday_break_start_time' => $data['friday_break_start_time'] ?? null,
                    'friday_break_end_time' => $data['friday_break_end_time'] ?? null,
                    'late_grace_period_minutes' => (int) ($data['late_grace_period_minutes'] ?? 0),
                    'rotation_order' => isset($data['rotation_order']) && $data['rotation_order'] !== '' ? (int) $data['rotation_order'] : null,
                    'is_active' => (bool) ($data['is_active'] ?? true),
                ],
            );

            $this->auditLogService->record(
                event: $existing === null ? 'work_pattern.created' : 'work_pattern.updated',
                auditable: $pattern,
                oldValues: $oldValues,
                newValues: $pattern->toArray(),
            );

            return $pattern->load('shift');
        });
    }

    /**
     * Create or update an annual calendar entry and append an immutable CalendarChangeLog record.
     *
     * @param  array<string, mixed>  $data
     */
    public function upsertCalendarEntry(array $data): AnnualCalendar
    {
        return DB::transaction(function () use ($data): AnnualCalendar {
            $date = CarbonImmutable::parse((string) $data['calendar_date'])->toDateString();
            $year = (int) CarbonImmutable::parse($date)->year;
            $dayType = CalendarDayType::from((string) $data['day_type']);

            /** @var AnnualCalendar|null $existing */
            $existing = AnnualCalendar::withTrashed()
                ->whereDate('calendar_date', $date)
                ->first();

            $oldValues = $existing !== null && ! $existing->trashed() ? [
                'calendar_date' => $existing->calendar_date?->toDateString(),
                'day_type' => $existing->day_type->value,
                'title' => $existing->title,
                'description' => $existing->description,
                'is_working_day' => $existing->is_working_day,
                'is_paid' => $existing->is_paid,
            ] : null;

            if ($existing !== null && $existing->trashed()) {
                $existing->restore();
            }

            $isWorkingDay = array_key_exists('is_working_day', $data)
                ? (bool) $data['is_working_day']
                : $dayType->defaultIsWorkingDay();

            /** @var AnnualCalendar $entry */
            $entry = AnnualCalendar::query()->updateOrCreate(
                ['calendar_date' => $date],
                [
                    'year' => $year,
                    'day_type' => $dayType->value,
                    'title' => trim((string) $data['title']),
                    'description' => $data['description'] ?? null,
                    'is_working_day' => $isWorkingDay,
                    'is_paid' => array_key_exists('is_paid', $data) ? (bool) $data['is_paid'] : true,
                ],
            );

            $newValues = [
                'calendar_date' => $entry->calendar_date?->toDateString(),
                'day_type' => $entry->day_type->value,
                'title' => $entry->title,
                'description' => $entry->description,
                'is_working_day' => $entry->is_working_day,
                'is_paid' => $entry->is_paid,
            ];

            $action = $oldValues === null ? 'CREATED' : 'UPDATED';

            CalendarChangeLog::query()->create([
                'annual_calendar_id' => $entry->id,
                'calendar_date' => $date,
                'action' => $action,
                'old_values' => $oldValues,
                'new_values' => $newValues,
                'reason' => $data['change_reason'] ?? ($action === 'CREATED' ? 'Penambahan entri kalender tahunan' : 'Pembaruan entri kalender tahunan'),
                'changed_by' => Auth::id(),
            ]);

            $this->auditLogService->record(
                event: 'annual_calendar.'.strtolower($action),
                auditable: $entry,
                oldValues: $oldValues,
                newValues: $newValues,
            );

            return $entry;
        });
    }

    public function deleteCalendarEntry(AnnualCalendar $entry, ?string $reason = null): void
    {
        DB::transaction(function () use ($entry, $reason): void {
            $oldValues = [
                'calendar_date' => $entry->calendar_date?->toDateString(),
                'day_type' => $entry->day_type->value,
                'title' => $entry->title,
                'is_working_day' => $entry->is_working_day,
            ];

            CalendarChangeLog::query()->create([
                'annual_calendar_id' => $entry->id,
                'calendar_date' => $entry->calendar_date?->toDateString(),
                'action' => 'DELETED',
                'old_values' => $oldValues,
                'new_values' => null,
                'reason' => $reason ?? 'Penghapusan entri kalender tahunan',
                'changed_by' => Auth::id(),
            ]);

            $this->auditLogService->record(
                event: 'annual_calendar.deleted',
                auditable: $entry,
                oldValues: $oldValues,
                newValues: null,
            );

            $entry->delete();
        });
    }
}
