<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CalendarChangeLog extends Model
{
    protected $table = 'calendar_change_logs';

    protected $fillable = [
        'annual_calendar_id',
        'calendar_date',
        'action',
        'old_values',
        'new_values',
        'reason',
        'changed_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'calendar_date' => 'date',
            'old_values' => 'array',
            'new_values' => 'array',
        ];
    }

    public function calendar(): BelongsTo
    {
        return $this->belongsTo(AnnualCalendar::class, 'annual_calendar_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
