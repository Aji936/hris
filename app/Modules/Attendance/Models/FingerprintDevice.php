<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Shared\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class FingerprintDevice extends Model
{
    use HasAuditColumns, SoftDeletes;

    protected $table = 'fingerprint_devices';

    protected $fillable = [
        'code',
        'name',
        'location',
        'ip_address',
        'port',
        'comm_key',
        'protocol',
        'serial_number',
        'connection_status',
        'last_synced_at',
        'last_status',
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
            'port' => 'integer',
            'comm_key' => 'integer',
            'last_synced_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function rawLogs(): HasMany
    {
        return $this->hasMany(AttendanceRawLog::class, 'device_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(AttendanceLog::class, 'fingerprint_device_id');
    }
}
