<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Models\User;
use App\Shared\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AttendanceMonthlyClosing extends Model
{
    use HasAuditColumns, SoftDeletes;

    protected $table = 'attendance_monthly_closings';

    protected $fillable = [
        'period',
        'start_date',
        'end_date',
        'status',
        'closed_by',
        'closed_at',
        'total_employees',
        'total_work_minutes',
        'total_overtime_minutes',
        'total_late_night_overtime_minutes',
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
            'start_date' => 'date',
            'end_date' => 'date',
            'closed_at' => 'datetime',
            'total_employees' => 'integer',
            'total_work_minutes' => 'integer',
            'total_overtime_minutes' => 'integer',
            'total_late_night_overtime_minutes' => 'integer',
        ];
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
