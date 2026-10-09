<?php

use App\Http\Controllers\CommissionController;
use App\Http\Controllers\NewsController;
use App\Http\Controllers\ProposalsController;
use App\Http\Controllers\SimulateController;
use Illuminate\Support\Facades\Route;

Route::middleware('api')->group(function () {

    // LF-100512 — o worker das reuniões da Mida chama a plataforma de volta.
    // Sem sessão: o MidaMeetCallbackController exige o callback_token DA
    // reunião (Bearer), e o limite é por reunião e por IP.
    Route::prefix('mida-meet/{uuid}')->whereUuid('uuid')->middleware('throttle:mida-meet-callback')->group(function () {
        Route::post('/events', [\App\Http\Controllers\MidaMeetCallbackController::class, 'events'])->name('mida-meet.callback.events');
        Route::post('/state', [\App\Http\Controllers\MidaMeetCallbackController::class, 'state'])->name('mida-meet.callback.state');
        Route::post('/minutes', [\App\Http\Controllers\MidaMeetCallbackController::class, 'minutes'])->name('mida-meet.callback.minutes');
    });

    Route::middleware('auth:web')->group(function () {
        Route::post('/generate/comission', [CommissionController::class, 'generateCommissionForUser'])->middleware('role:CEO|FinancialDirector')->name('generate-commission');
        Route::post('/wallet/unlock', [CommissionController::class, 'verifyWalletUnlock'])->middleware('role:CEO|FinancialDirector')->name('verify-wallet-unlock');
        Route::get('/news', [NewsController::class, 'apiIndex'])->name('news');
        Route::get('/commission-policies', [CommissionController::class, 'getCommissionPolicies'])->name('commission-policies');
        Route::get('/commission-summary/{commissionId}', [CommissionController::class, 'getCommissionSummary'])->name('commission-summary');
        
        // Mock mode routes
        Route::prefix('mock-mode')->group(function () {
            // LF-100159 — ligar o modo simulado é uma decisão de cargo, mas a
            // verificação vive em MockModeService::enableMockMode()
            // (isFormandoUser), não no controlador nem na rota. Declarada aqui
            // para aparecer no `route:list`; desligar é sobre a própria sessão.
            Route::post('/enable', [\App\Http\Controllers\MockModeController::class, 'enable'])->middleware('authz:enableMockMode')->name('mock-mode.enable');
            Route::post('/disable', [\App\Http\Controllers\MockModeController::class, 'disable'])->name('mock-mode.disable');
            Route::get('/status', [\App\Http\Controllers\MockModeController::class, 'status'])->name('mock-mode.status');
        });
    });
});
