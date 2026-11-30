<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Requests;

use App\Modules\Attendance\Enums\LeavePermitType;
use App\Modules\RBAC\Enums\PermissionName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubmitLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionName::LEAVE_CREATE->value) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'leave_type_id' => ['required_without:application_type', 'nullable', 'integer', 'exists:leave_types,id'],
            'application_type' => ['nullable', 'string', Rule::in(LeavePermitType::values())],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'start_time' => ['nullable', 'string', 'max:10'],
            'end_time' => ['nullable', 'string', 'max:10'],
            'total_days' => ['nullable', 'numeric', 'min:0.1'],
            'leave_duration_unit' => ['nullable', 'string', Rule::in(['FULL_DAY', 'HALF_DAY', 'HOURLY'])],
            'requested_hours' => ['nullable', 'numeric', 'min:0.5', 'max:24'],
            'overtime_mode' => ['nullable', 'string', Rule::in(['PRE_APPLICATION', 'POST_APPLICATION'])],
            'overtime_minutes' => ['nullable', 'integer', 'min:15', 'max:1440'],
            'correction_punch_type' => ['nullable', 'string', Rule::in(['CLOCK_IN', 'CLOCK_OUT', 'BREAK_START', 'BREAK_END'])],
            'original_timestamp' => ['nullable', 'date'],
            'corrected_timestamp' => ['nullable', 'date'],
            'original_work_pattern_id' => ['nullable', 'integer', 'exists:work_patterns,id'],
            'requested_work_pattern_id' => ['nullable', 'integer', 'exists:work_patterns,id'],
            'target_employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'is_special_event_day' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'attachment_path' => ['nullable', 'string', 'max:255'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ];
    }
}
