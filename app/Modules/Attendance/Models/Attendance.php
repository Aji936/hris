<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\CoreHR\Models\Employee;
use App\Shared\Traits\HasAuditColumns;
use Database\Factories\AttendanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Attendance extends Model
{
    /** @use HasFactory<AttendanceFactory> */
    use HasAuditColumns, HasFactory, SoftDeletes;

    protected $table = 'attendances';

    protected $fillable = [
        'employee_id',
        'shift_id',
        'work_pattern_id',
        'date',
        'clock_in',
        'clock_out',
        'break_start_at',
        'break_end_at',
        'clock_in_ip',
        'clock_out_ip',
        'clock_in_location',
        'clock_out_location',
        'late_minutes',
        'early_leave_minutes',
        'work_duration_minutes',
        'overtime_minutes',
        'late_night_overtime_minutes',
        'status',
        'is_abnormal',
        'abnormal_reason',
        'source',
        'is_confirmed_by_employee',
        'confirmed_at',
        'is_locked',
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
            'date' => 'date',
            'clock_in' => 'datetime',
            'clock_out' => 'datetime',
            'break_start_at' => 'datetime',
            'break_end_at' => 'datetime',
            'late_minutes' => 'integer',
            'early_leave_minutes' => 'integer',
            'work_duration_minutes' => 'integer',
            'overtime_minutes' => 'integer',
            'late_night_overtime_minutes' => 'integer',
            'status' => AttendanceStatus::class,
            'is_abnormal' => 'boolean',
            'is_confirmed_by_employee' => 'boolean',
            'confirmed_at' => 'datetime',
            'is_locked' => 'boolean',
        ];
    }

    protected static function newFactory(): AttendanceFactory
    {
        return AttendanceFactory::new();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'shift_id');
    }

    public function workPattern(): BelongsTo
    {
        return $this->belongsTo(WorkPattern::class, 'work_pattern_id');
    }
}
