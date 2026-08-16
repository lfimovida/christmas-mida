<?php

use App\Http\Controllers\CommissionController;
use App\Http\Controllers\NewsController;
use App\Http\Controllers\ProposalsController;
use App\Http\Controllers\SimulateController;
use Illuminate\Support\Facades\Route;

Route::middleware('api')->group(function () {

    Route::middleware('auth:web')->group(function () {
        Route::post('/generate/comission', [CommissionController::class, 'generateCommissionForUser'])->middleware('role:CEO|FinancialDirector')->name('generate-commission');
        Route::post('/wallet/unlock', [CommissionController::class, 'verifyWalletUnlock'])->middleware('role:CEO|FinancialDirector')->name('verify-wallet-unlock');
        Route::get('/news', [NewsController::class, 'apiIndex'])->name('news');
        Route::get('/generate/proposal/number', [ProposalsController::class, 'generateProposalNumber'])->name('generate-proposal-number');
        Route::get('/commission-policies', [CommissionController::class, 'getCommissionPolicies'])->name('commission-policies');
        Route::get('/commission-summary/{commissionId}', [CommissionController::class, 'getCommissionSummary'])->name('commission-summary');
        
        // Mock mode routes
        Route::prefix('mock-mode')->group(function () {
            Route::post('/enable', [\App\Http\Controllers\MockModeController::class, 'enable'])->name('mock-mode.enable');
            Route::post('/disable', [\App\Http\Controllers\MockModeController::class, 'disable'])->name('mock-mode.disable');
            Route::get('/status', [\App\Http\Controllers\MockModeController::class, 'status'])->name('mock-mode.status');
        });
    });
});
