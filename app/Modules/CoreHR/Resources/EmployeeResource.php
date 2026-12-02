<?php

declare(strict_types=1);

namespace App\Modules\CoreHR\Resources;

use App\Modules\Attendance\Enums\WorkPatternCategory;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\RBAC\Enums\PermissionName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Employee
 */
class EmployeeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $actor = $request->user();
        $canViewSensitive = $actor !== null && (
            $actor->can(PermissionName::EMPLOYEE_CREATE->value)
            || $actor->can(PermissionName::EMPLOYEE_UPDATE->value)
            || (int) $this->user_id === (int) $actor->id
        );

        $annualBalance = null;
        if ($this->relationLoaded('leaveBalances')) {
            $annualBalance = $this->leaveBalances->first(static function ($bal): bool {
                $code = strtoupper((string) ($bal->leaveType?->code ?? ''));

                return in_array($code, ['ANNUAL', 'ANNUAL_LEAVE'], true);
            }) ?? $this->leaveBalances->first();
        }

        $workCategory = $this->work_category ?: WorkPatternCategory::NON_SHIFT->value;

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'nik' => $this->employee_code,
            'employee_code' => $this->employee_code,
            'fingerprint_pin' => $this->fingerprint_pin ?: $this->employee_code,
            'full_name' => $this->full_name ?? $this->user?->name,
            'gender' => $this->gender,
            'date_of_birth' => $this->date_of_birth?->toDateString(),
            'retirement_date' => $this->retirement_date?->toDateString(),
            'age' => $this->age,
            'days_until_retirement' => $this->days_until_retirement,
            'phone_number' => $this->phone_number,
            'address' => $this->address,
            'marital_status' => $this->marital_status?->value ?? 'SINGLE',
            'dependents_count' => (int) ($this->dependents_count ?? 0),
            'work_category' => $workCategory,
            'work_category_label' => $workCategory === WorkPatternCategory::SHIFT->value ? 'Shift' : 'Non Shift',
            'work_pattern_id' => $this->work_pattern_id,
            'join_date' => $this->join_date?->toDateString(),
            'status' => $this->status->value,
            'salary_grade' => $this->salary_grade,
            'bank_name' => $this->bank_name,
            'annual_leave_quota' => $annualBalance !== null ? $annualBalance->total_quota : 12,
            'annual_leave_used' => $annualBalance !== null ? $annualBalance->used_quota : 0,
            'annual_leave_pending' => $annualBalance !== null ? $annualBalance->pending_quota : 0,
            'annual_leave_remaining' => $annualBalance !== null ? $annualBalance->remainingQuota() : null,
            'has_annual_leave_balance' => $annualBalance !== null,
            'user' => $this->whenLoaded('user', fn () => [
                'id' => $this->user?->id,
                'name' => $this->user?->name,
                'email' => $this->user?->email,
                'is_active' => $this->user?->is_active,
            ]),
            'department' => $this->whenLoaded('department', fn () => [
                'id' => $this->department?->id,
                'code' => $this->department?->code,
                'name' => $this->department?->name,
            ]),
            'position' => $this->whenLoaded('position', fn () => [
                'id' => $this->position?->id,
                'code' => $this->position?->code,
                'title' => $this->position?->title,
                'level' => $this->position?->level,
            ]),
            $this->mergeWhen($canViewSensitive, fn (): array => [
                'ktp_number' => $this->national_id_number,
                'national_id_number' => $this->national_id_number,
                'tax_id_number' => $this->tax_id_number,
                'bpjs_kesehatan' => $this->bpjs_kesehatan,
                'bpjs_ketenagakerjaan' => $this->bpjs_ketenagakerjaan,
                'bank_account_number' => $this->bank_account_number,
                'basic_salary' => $this->basic_salary !== null ? (string) $this->basic_salary : null,
            ]),
        ];
    }
}
