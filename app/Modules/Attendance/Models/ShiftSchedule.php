<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Modules\CoreHR\Models\Employee;
use App\Shared\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ShiftSchedule extends Model
{
    use HasAuditColumns, SoftDeletes;

    protected $table = 'shift_schedules';

    protected $fillable = [
        'employee_id',
        'work_pattern_id',
        'shift_id',
        'schedule_date',
        'is_off_day',
        'is_holiday_override',
        'source',
        'notes',
        'created_by',
        'updated_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'schedule_date' => 'date',
            'is_off_day' => 'boolean',
            'is_holiday_override' => 'boolean',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function workPattern(): BelongsTo
    {
        return $this->belongsTo(WorkPattern::class, 'work_pattern_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'shift_id');
    }
}
