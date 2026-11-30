<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Resources;

use App\Modules\Attendance\Models\Attendance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Attendance
 */
class AttendanceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'shift_id' => $this->shift_id,
            'work_pattern_id' => $this->work_pattern_id,
            'date' => $this->date?->toDateString(),
            'clock_in' => $this->clock_in?->toIso8601String(),
            'clock_out' => $this->clock_out?->toIso8601String(),
            'break_start_at' => $this->break_start_at?->toIso8601String(),
            'break_end_at' => $this->break_end_at?->toIso8601String(),
            'clock_in_ip' => $this->clock_in_ip,
            'clock_out_ip' => $this->clock_out_ip,
            'clock_in_location' => $this->clock_in_location,
            'clock_out_location' => $this->clock_out_location,
            'late_minutes' => $this->late_minutes,
            'early_leave_minutes' => $this->early_leave_minutes,
            'work_duration_minutes' => $this->work_duration_minutes,
            'overtime_minutes' => (int) ($this->overtime_minutes ?? 0),
            'late_night_overtime_minutes' => (int) ($this->late_night_overtime_minutes ?? 0),
            'status' => $this->status->value,
            'is_abnormal' => (bool) $this->is_abnormal,
            'abnormal_reason' => $this->abnormal_reason,
            'source' => $this->source ?? 'MOBILE',
            'is_confirmed_by_employee' => (bool) $this->is_confirmed_by_employee,
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'is_locked' => (bool) $this->is_locked,
            'notes' => $this->notes,
            'employee' => $this->whenLoaded('employee', fn () => [
                'id' => $this->employee?->id,
                'employee_code' => $this->employee?->employee_code,
                'full_name' => $this->employee?->full_name,
            ]),
            'shift' => $this->whenLoaded('shift', fn () => [
                'id' => $this->shift?->id,
                'name' => $this->shift?->name,
                'start_time' => $this->shift?->start_time,
                'end_time' => $this->shift?->end_time,
                'late_grace_period_minutes' => $this->shift?->late_grace_period_minutes,
            ]),
            'work_pattern' => $this->whenLoaded('workPattern', fn () => $this->workPattern ? [
                'id' => $this->workPattern->id,
                'code' => $this->workPattern->code,
                'name' => $this->workPattern->name,
                'category' => $this->workPattern->category->value,
            ] : null),
        ];
    }
}
