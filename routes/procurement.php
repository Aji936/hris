<?php

declare(strict_types=1);

use App\Modules\Procurement\Controllers\ProcurementController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('procurement')->name('procurement.')->group(function (): void {
    Route::get('/', [ProcurementController::class, 'index'])->name('index');
    Route::post('/', [ProcurementController::class, 'store'])->name('store');
    Route::post('/{purchaseRequest}/approve', [ProcurementController::class, 'approve'])->whereNumber('purchaseRequest')->name('approve');
    Route::post('/{purchaseRequest}/issue-po', [ProcurementController::class, 'issuePo'])->whereNumber('purchaseRequest')->name('issue-po');
    Route::post('/{purchaseRequest}/deliveries', [ProcurementController::class, 'recordDelivery'])->whereNumber('purchaseRequest')->name('deliveries.store');
    Route::post('/{purchaseRequest}/receipts', [ProcurementController::class, 'recordReceipt'])->whereNumber('purchaseRequest')->name('receipts.store');
    Route::post('/{purchaseRequest}/complete', [ProcurementController::class, 'complete'])->whereNumber('purchaseRequest')->name('complete');
    Route::post('/{purchaseRequest}/return', [ProcurementController::class, 'returnForRevision'])->whereNumber('purchaseRequest')->name('return');
    Route::post('/{purchaseRequest}/resubmit', [ProcurementController::class, 'resubmit'])->whereNumber('purchaseRequest')->name('resubmit');
    Route::post('/{purchaseRequest}/reject', [ProcurementController::class, 'reject'])->whereNumber('purchaseRequest')->name('reject');
    Route::post('/{purchaseRequest}/cancel', [ProcurementController::class, 'cancel'])->whereNumber('purchaseRequest')->name('cancel');
    Route::get('/{purchaseRequest}/attachment', [ProcurementController::class, 'downloadRequestAttachment'])->whereNumber('purchaseRequest')->name('attachment');
    Route::get('/receipts/{purchaseReceipt}/attachment', [ProcurementController::class, 'downloadReceiptAttachment'])->whereNumber('purchaseReceipt')->name('receipts.attachment');
});
