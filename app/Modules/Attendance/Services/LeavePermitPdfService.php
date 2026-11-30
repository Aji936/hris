<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Enums\LeavePermitType;
use App\Modules\Attendance\Models\LeaveBalance;
use App\Modules\Attendance\Models\LeaveRequest;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

class LeavePermitPdfService
{
    /**
     * Render the official Leave & Permit Application form as a PDF binary response.
     */
    public function download(LeaveRequest $leaveRequest): Response
    {
        $year = (int) ($leaveRequest->start_date?->year ?? now()->year);

        $leaveRequest->loadMissing([
            'employee.department',
            'employee.position',
            'employee.leaveBalances' => static fn ($q) => $q->where('year', $year)->with('leaveType'),
            'leaveType',
            'approver',
            'approver1',
            'approver2',
            'approver3',
        ]);

        $balances = $leaveRequest->employee?->leaveBalances ?? collect();
        /** @var LeaveBalance|null $annualBalance */
        $annualBalance = $balances->firstWhere('leave_type_id', $leaveRequest->leave_type_id)
            ?? $balances->first(static fn (LeaveBalance $b): bool => in_array(strtoupper((string) ($b->leaveType?->code ?? '')), ['ANNUAL', 'ANNUAL_LEAVE'], true))
            ?? $balances->first();

        $permitType = $leaveRequest->application_type ?? LeavePermitType::ANNUAL_LEAVE;
        $deductsQuota = $permitType->deductsAnnualQuota()
            || (in_array($permitType, [LeavePermitType::LATE_COMING, LeavePermitType::EARLY_LEAVING], true) && (float) $leaveRequest->total_days < 1);

        $fallbackTaken = $deductsQuota ? (LeaveRequest::normalizeDays($leaveRequest->total_days) ?? 0) : 0;
        $fallbackPrev = $annualBalance !== null ? $annualBalance->remainingQuota() : 0;

        $previousBalance = $leaveRequest->previous_leave_balance !== null
            ? LeaveRequest::normalizeDays($leaveRequest->previous_leave_balance)
            : $fallbackPrev;
        $takenDays = $leaveRequest->current_leave_taken !== null
            ? LeaveRequest::normalizeDays($leaveRequest->current_leave_taken)
            : $fallbackTaken;
        $remainingBalance = $leaveRequest->remaining_leave_balance !== null
            ? LeaveRequest::normalizeDays($leaveRequest->remaining_leave_balance)
            : LeaveRequest::normalizeDays(max(0, (float) $previousBalance - (float) $takenDays));

        $pdf = Pdf::loadView('attendance.leave-permit-pdf', [
            'application' => $leaveRequest,
            'permitTypes' => LeavePermitType::cases(),
            'companyName' => config('app.name', 'PT HRIS Nusantara'),
            'previousBalance' => $previousBalance,
            'takenDays' => $takenDays,
            'remainingBalance' => $remainingBalance,
        ])->setPaper('a4', 'portrait');

        $filename = sprintf(
            'Leave-Permit-%s-%d.pdf',
            $leaveRequest->applicant_employee_code ?? $leaveRequest->employee?->employee_code ?? 'EMP',
            $leaveRequest->id,
        );

        return $pdf->download($filename);
    }
}
