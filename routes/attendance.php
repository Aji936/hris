<?php

declare(strict_types=1);

use App\Modules\Attendance\Controllers\AttendanceAdminController;
use App\Modules\Attendance\Controllers\AttendanceController;
use App\Modules\Attendance\Controllers\FingerprintDeviceController;
use App\Modules\Attendance\Controllers\LeaveRequestController;
use App\Modules\Attendance\Controllers\WorkPatternScheduleController;
use App\Modules\RBAC\Enums\PermissionName;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('attendance')->name('attendance.')->group(function (): void {
    Route::get('/', [AttendanceController::class, 'portal'])
        ->name('index');

    Route::get('/records', [AttendanceController::class, 'index'])
        ->middleware('permission:'.PermissionName::ATTENDANCE_VIEW->value)
        ->name('records.index');

    Route::post('/clock-in', [AttendanceController::class, 'clockIn'])
        ->name('clock-in');

    Route::post('/clock-out', [AttendanceController::class, 'clockOut'])
        ->name('clock-out');

    Route::post('/punch', [AttendanceController::class, 'punch'])
        ->name('punch');

    Route::post('/{attendance}/confirm', [AttendanceController::class, 'confirm'])
        ->whereNumber('attendance')
        ->name('confirm');

    Route::prefix('schedules')->name('schedules.')->group(function (): void {
        Route::get('/', [WorkPatternScheduleController::class, 'index'])->name('index');
        Route::post('/patterns', [WorkPatternScheduleController::class, 'upsertPattern'])->name('patterns.upsert');
        Route::post('/calendars', [WorkPatternScheduleController::class, 'upsertCalendar'])->name('calendars.upsert');
        Route::delete('/calendars/{calendar}', [WorkPatternScheduleController::class, 'destroyCalendar'])->whereNumber('calendar')->name('calendars.destroy');
        Route::post('/generate-rotation', [WorkPatternScheduleController::class, 'generateRotation'])->name('generate-rotation');
        Route::post('/override', [WorkPatternScheduleController::class, 'overrideSchedule'])->name('override');
    });

    Route::prefix('admin')->name('admin.')->group(function (): void {
        Route::get('/', [AttendanceAdminController::class, 'index'])->name('index');
        Route::post('/devices', [AttendanceAdminController::class, 'upsertDevice'])->name('devices.upsert');
        Route::post('/manual-punch', [AttendanceAdminController::class, 'recordManualPunch'])->name('manual-punch');
        Route::post('/import-logs', [AttendanceAdminController::class, 'importLogs'])->name('import-logs');
        Route::post('/monthly-closing', [AttendanceAdminController::class, 'closeMonth'])->name('monthly-closing');
        Route::get('/export-csv', [AttendanceAdminController::class, 'exportCsv'])->name('export-csv');
    });

    Route::prefix('devices')->name('devices.')->group(function (): void {
        Route::get('/', [FingerprintDeviceController::class, 'index'])->name('index');
        Route::post('/', [FingerprintDeviceController::class, 'upsert'])->name('upsert');
        Route::post('/{device}/sync', [FingerprintDeviceController::class, 'syncNow'])->whereNumber('device')->name('sync');
        Route::post('/upload-log', [FingerprintDeviceController::class, 'uploadLogFile'])->name('upload-log');
    });

    Route::prefix('leave-requests')->name('leave-requests.')->group(function (): void {
        Route::get('/', [LeaveRequestController::class, 'index'])
            ->name('index');

        Route::post('/', [LeaveRequestController::class, 'store'])
            ->name('store');

        Route::get('/{id}', [LeaveRequestController::class, 'show'])
            ->whereNumber('id')
            ->name('show');

        Route::post('/{id}/approve', [LeaveRequestController::class, 'approve'])
            ->whereNumber('id')
            ->name('approve');

        Route::post('/{id}/reject', [LeaveRequestController::class, 'reject'])
            ->whereNumber('id')
            ->name('reject');

        Route::post('/{id}/return', [LeaveRequestController::class, 'returnForRevision'])
            ->whereNumber('id')
            ->name('return');

        Route::post('/{id}/cancel', [LeaveRequestController::class, 'cancel'])
            ->whereNumber('id')
            ->name('cancel');

        Route::post('/{id}/resubmit', [LeaveRequestController::class, 'resubmit'])
            ->whereNumber('id')
            ->name('resubmit');
    });

    Route::get('/leave-permits/{id}/print', [LeaveRequestController::class, 'printPdf'])
        ->whereNumber('id')
        ->name('leave-permits.print');

    Route::match(['put', 'patch'], '/leave-types/{leaveType}', [LeaveRequestController::class, 'updateLeaveType'])
        ->whereNumber('leaveType')
        ->middleware('permission:'.PermissionName::EMPLOYEE_UPDATE->value)
        ->name('leave-types.update');

    Route::get('/leave-balances', [LeaveRequestController::class, 'leaveBalancesIndex'])
        ->name('leave-balances.index');

    Route::post('/leave-balances/bulk-initialize', [LeaveRequestController::class, 'bulkInitializeLeaveBalances'])
        ->name('leave-balances.bulk-init');

    Route::match(['put', 'patch'], '/leave-balances/{employee}', [LeaveRequestController::class, 'upsertLeaveBalance'])
        ->whereNumber('employee')
        ->name('leave-balances.upsert');
});
