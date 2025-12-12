<?php

use App\Http\Controllers\CommissionController;
use App\Http\Controllers\NewsController;
use App\Http\Controllers\ProposalsController;
use App\Http\Controllers\SimulateController;
use Illuminate\Support\Facades\Route;

Route::middleware('api')->group(function () {

    Route::post('/generate/comission', [CommissionController::class, 'generateCommissionForUser'])->name('generate-commission');

    Route::post('/wallet/unlock', [CommissionController::class, 'verifyWalletUnlock'])->name('verify-wallet-unlock');

    Route::middleware('auth:web')->group(function () {
        Route::get('/news', [NewsController::class, 'apiIndex'])->name('news');
        Route::get('/generate/proposal/number', [ProposalsController::class, 'generateProposalNumber'])->name('generate-proposal-number');
        Route::get('/commission-policies', [CommissionController::class, 'getCommissionPolicies'])->name('commission-policies');
        Route::get('/commission-summary/{commissionId}', [CommissionController::class, 'getCommissionSummary'])->name('commission-summary');
    });
});
