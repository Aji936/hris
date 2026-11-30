<?php

declare(strict_types=1);

use App\Modules\Workflow\Controllers\WorkflowHubController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('workflow')->name('workflow.')->group(function (): void {
    Route::get('/approvals', [WorkflowHubController::class, 'approvals'])->name('approvals');
    Route::get('/notifications', [WorkflowHubController::class, 'notifications'])->name('notifications');
    Route::get('/attachments', [WorkflowHubController::class, 'attachments'])->name('attachments');
    Route::get('/attachments/leave/{leaveRequest}', [WorkflowHubController::class, 'downloadLeaveAttachment'])
        ->whereNumber('leaveRequest')
        ->name('attachments.leave');
});
