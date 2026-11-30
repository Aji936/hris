<?php

declare(strict_types=1);

use App\Modules\Workflow\Controllers\WorkflowHubController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('workflow')->name('workflow.')->group(function (): void {
    Route::get('/approvals', [WorkflowHubController::class, 'approvals'])->name('approvals');
    Route::get('/routing', [WorkflowHubController::class, 'routing'])->name('routing');
    Route::post('/routing', [WorkflowHubController::class, 'upsertRouting'])->name('routing.upsert');
    Route::get('/notifications', [WorkflowHubController::class, 'notifications'])->name('notifications');
    Route::get('/attachments', [WorkflowHubController::class, 'attachments'])->name('attachments');
    Route::get('/attachments/export-csv', [WorkflowHubController::class, 'exportAttachmentsCsv'])->name('attachments.export-csv');
    Route::get('/attachments/leave/{leaveRequest}', [WorkflowHubController::class, 'downloadLeaveAttachment'])
        ->whereNumber('leaveRequest')
        ->name('attachments.leave');
    Route::get('/reports', [WorkflowHubController::class, 'reports'])->name('reports');
    Route::get('/exports/{type}', [WorkflowHubController::class, 'exportCsv'])->name('exports.csv');
});
