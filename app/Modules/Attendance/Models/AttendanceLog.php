<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Modules\Attendance\Enums\AttendancePunchType;
use App\Modules\CoreHR\Models\Employee;
use App\Shared\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AttendanceLog extends Model
{
    use HasAuditColumns, SoftDeletes;

    protected $table = 'attendance_logs';

    protected $fillable = [
        'employee_id',
        'fingerprint_device_id',
        'punch_type',
        'punched_at',
        'source',
        'device_pin',
        'is_abnormal',
        'abnormal_reason',
        'raw_payload',
        'created_by',
        'updated_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'punch_type' => AttendancePunchType::class,
            'punched_at' => 'datetime',
            'is_abnormal' => 'boolean',
            'raw_payload' => 'array',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(FingerprintDevice::class, 'fingerprint_device_id');
    }
}
