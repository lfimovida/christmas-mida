<?php

use App\Http\Controllers\CalendarController;
use App\Http\Controllers\ComissoesController;
use App\Http\Controllers\CommissionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentsController;
use App\Http\Controllers\HomepageController;
use App\Http\Controllers\PaymentsController;
use App\Http\Controllers\PerformanceAnalysisController;
use App\Http\Controllers\PolicyController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SimulateController;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Auth::check() ? redirect('homepage') : redirect('welcome');
})->name('home');

Route::get('/welcome', function () {
    return Auth::check() ? redirect('homepage') : Inertia::render('Welcome');
})->name('welcome');

Route::get('/about', function () {
    return Inertia::render('About');
})->name('about');


Route::get('/homepage', HomepageController::class)->middleware(['auth', 'verified'])->name('homepage');

Route::group(['prefix' => 'simulate'], function () {
    Route::get('/', [SimulateController::class, 'index'])->name('simulate');
    Route::get('/vida-pleno', [SimulateController::class, 'vp'])->name('simulate.vp');
    Route::get('/vida-habitacao', [SimulateController::class, 'vh'])->name('simulate.vh');
    Route::get('/saude', [SimulateController::class, 'health'])->name('simulate.health');
    Route::post('/vida-pleno', [SimulateController::class, 'simulateVP'])->name('simulate-vp');
    Route::post('/saude', [SimulateController::class, 'simulateHealth'])->name('simulate-health');

});


Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::group(['prefix' => 'dashboard'], function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/analyse', [DashboardController::class, 'analyse'])->name('dashboard.analyse');
        Route::get('/leads', [DashboardController::class, 'leads'])->name('dashboard.leads');
        Route::get('/contracts', [DashboardController::class, 'contracts'])->name('dashboard.contracts');
        Route::get('/team', [DashboardController::class, 'team'])->name('dashboard.team');
        Route::get('/ddjs', [DashboardController::class, 'ddjs'])->name('dashboard.ddjs');
        Route::get('/des', [DashboardController::class, 'des'])->name('dashboard.des');
        Route::get('/cs', [DashboardController::class, 'cs'])->name('dashboard.cs');
        Route::get('/payments', [DashboardController::class, 'payments'])->name('dashboard.payments');
        Route::get('/expenses', [DashboardController::class, 'expenses'])->name('dashboard.expenses');
        Route::get('/total', [DashboardController::class, 'total'])->name('dashboard.total');
        Route::get('/charges', [DashboardController::class, 'charges'])->name('dashboard.charges');
    });

    Route::group(['prefix' => 'commissions'], function () {
        Route::get('/generate', [CommissionController::class, 'generateCommissions'])->name('commissions.generate');
        Route::post('/generate-post', [CommissionController::class, 'generateCommissionsPost'])->name('commissions.generate-post');
    });


    Route::get('/apolices', PolicyController::class)->name('policies');

    Route::get('/documentos', DocumentsController::class)->name('documents');

    Route::get('/calendario', CalendarController::class)->name('calendar');


    Route::group(['prefix' => 'analise-performance'], function () {
        Route::get('/', [PerformanceAnalysisController::class, 'index'])->name('performance.analysis-personal');

        // JuniorDistrictDirector and unified views
        Route::get('/consultores', [PerformanceAnalysisController::class, 'teamPerformanceAnalysis'])->name('performance.analysis-consultants');
        Route::get('/diretores', [PerformanceAnalysisController::class, 'teamPerformanceAnalysis'])->name('performance.analysis-directors');

        // Management page routes for Coordinator, OperationsDirector, and CEO
        Route::get('/diretor-operacoes', [PerformanceAnalysisController::class, 'managementPage'])->name('performance.analysis-operations-director');
        Route::get('/coordenadores', [PerformanceAnalysisController::class, 'managementPage'])->name('performance.analysis-coordinators');
        Route::get('/diretores-distrito', [PerformanceAnalysisController::class, 'managementPage'])->name('performance.analysis-district-directors');

        Route::get('/historico/{year}/{month}', [PerformanceAnalysisController::class, 'historicalAnalysis'])->name('performance.analysis-historical');

        Route::post('/pessoal/post', [ PerformanceAnalysisController::class, 'personalPerformanceAnalysisPost'])->name('performance.personal-analysis-post');

        Route::post('/team/post', [ PerformanceAnalysisController::class, 'teamPerformanceAnalysisPost'])->name('performance.team-analysis-post');
    });


    Route::get('/comissoes', ComissoesController::class)->name('comissoes');
    Route::get('/comissoes/last', [ComissoesController::class, 'last'])->name('comissoes.last');

    Route::group(['prefix' => 'payments'], function () {
        Route::get('/internal', [PaymentsController::class, 'internal'])->name('payments.internal');
        Route::get('/consultant', [PaymentsController::class, 'consultant'])->name('payments.consultant');
    });
});

require __DIR__ . '/auth.php';
require __DIR__ . '/emit_proposals.php';
require __DIR__ . '/proposals.php';
require __DIR__ . '/staff.php';



