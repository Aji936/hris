<?php

declare(strict_types=1);

namespace App\Modules\CoreHR\Models;

use App\Models\User;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\AttendanceLog;
use App\Modules\Attendance\Models\LeaveBalance;
use App\Modules\Attendance\Models\LeaveRequest;
use App\Modules\Attendance\Models\Shift;
use App\Modules\Attendance\Models\ShiftSchedule;
use App\Modules\Attendance\Models\WorkPattern;
use App\Modules\CoreHR\Enums\EmploymentStatus;
use App\Modules\CoreHR\Enums\MaritalStatus;
use App\Modules\Payroll\Models\EmployeeSalary;
use App\Modules\Payroll\Models\Payslip;
use App\Shared\Traits\HasAuditColumns;
use Carbon\CarbonImmutable;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Employee extends Model
{
    /** @use HasFactory<EmployeeFactory> */
    use HasAuditColumns, HasFactory, SoftDeletes;

    public const RETIREMENT_AGE_YEARS = 55;

    protected $table = 'employees';

    protected $fillable = [
        'user_id',
        'employee_code',
        'fingerprint_pin',
        'full_name',
        'gender',
        'date_of_birth',
        'retirement_date',
        'phone_number',
        'address',
        'marital_status',
        'dependents_count',
        'department_id',
        'position_id',
        'shift_id',
        'work_category',
        'work_pattern_id',
        'manager_id',
        'join_date',
        'status',
        'salary_grade',
        'basic_salary',
        'national_id_number',
        'tax_id_number',
        'bpjs_kesehatan',
        'bpjs_ketenagakerjaan',
        'bank_account_number',
        'bank_name',
        'created_by',
        'updated_by',
    ];

    /**
     * Prevent accidental exposure of sensitive PII and financial fields in default serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'national_id_number',
        'tax_id_number',
        'bpjs_kesehatan',
        'bpjs_ketenagakerjaan',
        'bank_account_number',
        'basic_salary',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'retirement_date' => 'date',
            'join_date' => 'date',
            'status' => EmploymentStatus::class,
            'marital_status' => MaritalStatus::class,
            'dependents_count' => 'integer',
            'basic_salary' => 'decimal:2',
            'national_id_number' => 'encrypted',
            'tax_id_number' => 'encrypted',
            'bank_account_number' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (self $employee): void {
            if ($employee->employee_code !== null && trim((string) $employee->employee_code) !== '') {
                $pin = trim((string) ($employee->fingerprint_pin ?? ''));
                if ($pin === '' || ($employee->exists && $employee->isDirty('employee_code'))) {
                    $employee->fingerprint_pin = trim((string) $employee->employee_code);
                }
            }

            if ($employee->date_of_birth === null) {
                return;
            }

            $shouldAutoCalculate = $employee->retirement_date === null
                || ($employee->isDirty('date_of_birth') && ! $employee->isDirty('retirement_date'));

            if ($shouldAutoCalculate) {
                $dob = CarbonImmutable::parse($employee->date_of_birth)->startOfDay();
                $employee->retirement_date = $dob->addYears(self::RETIREMENT_AGE_YEARS)->toDateString();
            }
        });
    }

    /**
     * Determine whether the given user is authorized as an approver for this employee
     * via legacy direct manager linkage or Department + Position hierarchy.
     */
    public function isDepartmentApproverFor(User $actor): bool
    {
        if ($this->user_id !== null && (int) $this->user_id === (int) $actor->id) {
            return false;
        }

        if ($this->manager !== null && $this->manager->user_id !== null && (int) $this->manager->user_id === (int) $actor->id) {
            return true;
        }

        if ($this->department_id === null) {
            return false;
        }

        $actorEmployee = self::query()
            ->with('position:id,title,level')
            ->where('user_id', $actor->id)
            ->first();

        if ($actorEmployee === null || (int) $actorEmployee->department_id !== (int) $this->department_id) {
            return false;
        }

        $rankMap = [
            'manager' => 1,
            'assistant manager' => 2,
            'supervisor' => 3,
            'leader' => 4,
            'sub leader' => 5,
            'operator' => 6,
        ];

        $actorTitle = mb_strtolower(trim((string) ($actorEmployee->position?->title ?? '')));
        $requesterTitle = mb_strtolower(trim((string) ($this->position?->title ?? '')));
        $actorRank = $rankMap[$actorTitle] ?? ($actor->hasRole('Manager') ? 1 : 99);
        $requesterRank = $rankMap[$requesterTitle] ?? 6;

        return $actorRank <= 3 && $actorRank < $requesterRank;
    }

    protected static function newFactory(): EmployeeFactory
    {
        return EmployeeFactory::new();
    }

    public function getAgeAttribute(): ?int
    {
        if ($this->date_of_birth === null) {
            return null;
        }

        return (int) CarbonImmutable::instance($this->date_of_birth)->age;
    }

    public function getDaysUntilRetirementAttribute(): ?int
    {
        if ($this->retirement_date === null) {
            return null;
        }

        $today = CarbonImmutable::now()->startOfDay();
        $retirement = CarbonImmutable::instance($this->retirement_date)->startOfDay();

        return (int) $today->diffInDays($retirement, false);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'position_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'shift_id');
    }

    public function workPattern(): BelongsTo
    {
        return $this->belongsTo(WorkPattern::class, 'work_pattern_id');
    }

    public function shiftSchedules(): HasMany
    {
        return $this->hasMany(ShiftSchedule::class, 'employee_id');
    }

    public function attendanceLogs(): HasMany
    {
        return $this->hasMany(AttendanceLog::class, 'employee_id');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'manager_id');
    }

    public function subordinates(): HasMany
    {
        return $this->hasMany(self::class, 'manager_id');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class, 'employee_id');
    }

    public function leaveBalances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class, 'employee_id');
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class, 'employee_id');
    }

    public function salaries(): HasMany
    {
        return $this->hasMany(EmployeeSalary::class, 'employee_id');
    }

    public function activeSalary(): HasOne
    {
        return $this->hasOne(EmployeeSalary::class, 'employee_id')
            ->where('is_active', true)
            ->orderByDesc('effective_date')
            ->orderByDesc('id');
    }

    public function payslips(): HasMany
    {
        return $this->hasMany(Payslip::class, 'employee_id');
    }
}
