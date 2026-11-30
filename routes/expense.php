<?php

declare(strict_types=1);

use App\Modules\Expense\Controllers\ExpenseClaimController;
use App\Modules\Expense\Controllers\SettlementController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function (): void {
    Route::prefix('expenses')->name('expenses.')->group(function (): void {
        Route::get('/', [ExpenseClaimController::class, 'index'])->name('index');
        Route::post('/', [ExpenseClaimController::class, 'store'])->name('store');
        Route::get('/{claim}', [ExpenseClaimController::class, 'show'])->whereNumber('claim')->name('show');
        Route::post('/{claim}/approve', [ExpenseClaimController::class, 'approve'])->whereNumber('claim')->name('approve');
        Route::post('/{claim}/return', [ExpenseClaimController::class, 'returnForRevision'])->whereNumber('claim')->name('return');
        Route::post('/{claim}/reject', [ExpenseClaimController::class, 'reject'])->whereNumber('claim')->name('reject');
        Route::post('/{claim}/cancel', [ExpenseClaimController::class, 'cancel'])->whereNumber('claim')->name('cancel');
        Route::post('/{claim}/resubmit', [ExpenseClaimController::class, 'resubmit'])->whereNumber('claim')->name('resubmit');
        Route::post('/{claim}/receipts', [ExpenseClaimController::class, 'uploadReceipts'])->whereNumber('claim')->name('receipts.upload');
        Route::post('/receipts/{receipt}/verify', [ExpenseClaimController::class, 'verifyReceipt'])->whereNumber('receipt')->name('receipts.verify');
        Route::get('/receipts/{receipt}/download', [ExpenseClaimController::class, 'downloadReceipt'])->whereNumber('receipt')->name('receipts.download');
    });

    Route::prefix('settlements')->name('settlements.')->group(function (): void {
        Route::get('/', [SettlementController::class, 'index'])->name('index');
        Route::get('/export-csv', [SettlementController::class, 'exportCsv'])->name('export-csv');
        Route::post('/{settlement}/disburse', [SettlementController::class, 'disburse'])->whereNumber('settlement')->name('disburse');
        Route::patch('/disbursements/{disbursement}/complete', [SettlementController::class, 'completeDisbursement'])->whereNumber('disbursement')->name('disbursements.complete');
    });
});
