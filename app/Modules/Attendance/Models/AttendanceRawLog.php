<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Modules\CoreHR\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceRawLog extends Model
{
    protected $table = 'attendance_raw_logs';

    protected $fillable = [
        'device_id',
        'fingerprint_pin',
        'employee_id',
        'scanned_at',
        'verify_mode',
        'in_out_mode',
        'is_processed',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'scanned_at' => 'datetime',
            'verify_mode' => 'integer',
            'in_out_mode' => 'integer',
            'is_processed' => 'boolean',
            'raw_payload' => 'array',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(FingerprintDevice::class, 'device_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
