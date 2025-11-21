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

Route::middleware('auth')->group(function () {
    Route::group(['prefix' => 'simulate'], function () {
        Route::get('/', [SimulateController::class, 'index'])->name('simulate');
        Route::get('/vida-pleno', [SimulateController::class, 'vp'])->name('simulate.vp');
        Route::get('/vida-habitacao', [SimulateController::class, 'vh'])->name('simulate.vh');
        Route::get('/saude', [SimulateController::class, 'health'])->name('simulate.health');
        Route::get('/acidentes-pessoais', [SimulateController::class, 'personalAccidents'])->name('simulate.personal-accidents');
        Route::get('/acidentes-pessoais/professions', [SimulateController::class, 'getPersonalAccidentsProfessions'])->name('simulate-personal-accidents-professions');
        Route::get('/acidentes-pessoais/questions/{professionId}', [SimulateController::class, 'getPersonalAccidentsQuestions'])->name('simulate-personal-accidents-questions');
        Route::post('/vida-pleno', [SimulateController::class, 'simulateVP'])->name('simulate-vp');
        Route::post('/saude', [SimulateController::class, 'simulateHealth'])->name('simulate-health');
        Route::post('/vida-habitacao', [SimulateController::class, 'simulateVH'])->name('simulate-vh');
        Route::post('/acidentes-pessoais', [SimulateController::class, 'simulatePersonalAccidents'])->name('simulate-personal-accidents');
    });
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

    Route::get('/processos', function () {
        return Inertia::render('ProcessManagement/Index');
    })->name('processes');

    Route::group(['prefix' => 'processos'], function () {
        Route::get('/prioridade/{priority}', function ($priority) {
            return Inertia::render('ProcessManagement/Priority', ['priority' => $priority]);
        })->name('process.priority');

        Route::get('/etapa/{stage}', function ($stage) {
            return Inertia::render('ProcessManagement/Stage', ['stage' => $stage]);
        })->name('process.stage');

        Route::get('/concluidos/{status}', function ($status) {
            return Inertia::render('ProcessManagement/Completed', ['status' => $status]);
        })->name('process.completed');

        Route::get('/emissor/{issuer}', function ($issuer) {
            return Inertia::render('ProcessManagement/Issuer', ['issuer' => $issuer]);
        })->name('process.issuer');

        Route::get('/detalhe/{processId}', function ($processId) {
            return Inertia::render('ProcessManagement/Detail', [
                'processId' => $processId,
                'from' => request()->query('from'),
                'filter' => request()->query('filter'),
            ]);
        })->name('process.detail');
    });

    Route::group(['prefix' => 'analise-performance'], function () {
        // Main unified route for all performance analysis - redirects based on user role
        Route::get('/', [PerformanceAnalysisController::class, 'index'])->name('performance.analysis');

        // Tab-specific routes
        Route::get('/team', [PerformanceAnalysisController::class, 'team'])->name('performance.analysis.team');
        Route::get('/personal', [PerformanceAnalysisController::class, 'personal'])->name('performance.analysis.personal');

        // Historical analysis route
        Route::get('/historical/{year}/{month}', [PerformanceAnalysisController::class, 'historicalAnalysis'])->name('performance.analysis-historical');

        Route::post('/personal/post', [ PerformanceAnalysisController::class, 'personalPerformanceAnalysisPost'])->name('performance.personal-analysis-post');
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



