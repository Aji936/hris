<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Modules\Attendance\Enums\CalendarDayType;
use App\Shared\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AnnualCalendar extends Model
{
    use HasAuditColumns, SoftDeletes;

    protected $table = 'annual_calendars';

    protected $fillable = [
        'calendar_date',
        'year',
        'day_type',
        'title',
        'description',
        'is_working_day',
        'is_paid',
        'created_by',
        'updated_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'calendar_date' => 'date',
            'year' => 'integer',
            'day_type' => CalendarDayType::class,
            'is_working_day' => 'boolean',
            'is_paid' => 'boolean',
        ];
    }

    public function changeLogs(): HasMany
    {
        return $this->hasMany(CalendarChangeLog::class, 'annual_calendar_id');
    }
}
