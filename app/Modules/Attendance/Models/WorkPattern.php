<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Modules\Attendance\Enums\WorkPatternCategory;
use App\Shared\Traits\HasAuditColumns;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class WorkPattern extends Model
{
    use HasAuditColumns, SoftDeletes;

    protected $table = 'work_patterns';

    protected $fillable = [
        'code',
        'name',
        'category',
        'shift_id',
        'is_overnight',
        'start_time',
        'end_time',
        'break_start_time',
        'break_end_time',
        'friday_start_time',
        'friday_end_time',
        'friday_break_start_time',
        'friday_break_end_time',
        'late_grace_period_minutes',
        'rotation_order',
        'is_active',
        'created_by',
        'updated_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => WorkPatternCategory::class,
            'is_overnight' => 'boolean',
            'late_grace_period_minutes' => 'integer',
            'rotation_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'shift_id');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(ShiftSchedule::class, 'work_pattern_id');
    }

    /**
     * Resolve effective start, end, and break times for a given date (handling Non-Shift Friday rules).
     *
     * @return array{start_time: string, end_time: string, break_start_time: ?string, break_end_time: ?string}
     */
    public function effectiveTimesForDate(CarbonInterface $date): array
    {
        $isFriday = $date->isFriday();

        return [
            'start_time' => $isFriday && $this->friday_start_time !== null
                ? $this->friday_start_time
                : $this->start_time,
            'end_time' => $isFriday && $this->friday_end_time !== null
                ? $this->friday_end_time
                : $this->end_time,
            'break_start_time' => $isFriday && $this->friday_break_start_time !== null
                ? $this->friday_break_start_time
                : $this->break_start_time,
            'break_end_time' => $isFriday && $this->friday_break_end_time !== null
                ? $this->friday_break_end_time
                : $this->break_end_time,
        ];
    }
}
