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

Route::get('/condicoes-gerais', function () {
    return Inertia::render('TermsOfUse');
})->name('terms-of-use');

Route::get('/politica-privacidade', function () {
    return Inertia::render('PrivacyPolicy');
})->name('privacy-policy');

Route::get('/cookies', function () {
    return Inertia::render('Cookies');
})->name('cookies');

Route::get('/imobiliario', function () {
    return Inertia::render('RealEstate');
})->name('real-estate');

Route::get('/imobiliario/{propertyId}', function ($propertyId) {
    return Inertia::render('PropertyDetails', ['propertyId' => $propertyId]);
})->name('property-details');

Route::get('/financiamento', function () {
    return Inertia::render('Financiamento');
})->name('financiamento');

Route::get('/recrutamento', function () {
    return Inertia::render('Recrutamento');
})->name('recrutamento');

// Simulate routes (public and authenticated)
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

Route::get('/homepage', HomepageController::class)->middleware(['auth', 'verified'])->name('homepage');

// Public simulator routes (no auth required)
Route::group(['prefix' => 'public'], function () {
    Route::get('/simulate/vida-pleno', [SimulateController::class, 'vpPublic'])->name('simulate.vp.public');
    Route::get('/simulate/vida-habitacao', [SimulateController::class, 'vhPublic'])->name('simulate.vh.public');
    Route::get('/simulate/saude', [SimulateController::class, 'healthPublic'])->name('simulate.health.public');
    Route::get('/simulate/acidentes-pessoais', [SimulateController::class, 'personalAccidentsPublic'])->name('simulate.personal-accidents.public');
    Route::post('/simulate/vida-pleno', [SimulateController::class, 'simulateVPPublic'])->name('simulate-vp-public');
    Route::post('/simulate/vida-habitacao', [SimulateController::class, 'simulateVHPublic'])->name('simulate-vh-public');
    Route::post('/simulate/saude', [SimulateController::class, 'simulateHealthPublic'])->name('simulate-health-public');
    Route::post('/simulate/acidentes-pessoais', [SimulateController::class, 'simulatePersonalAccidentsPublic'])->name('simulate-personal-accidents-public');
    
    // Public view to check simulations
    Route::match(['get', 'post'], '/simulations', [SimulateController::class, 'publicSimulations'])->name('simulations.public');
    Route::get('/simulations/{token}', [SimulateController::class, 'viewPublicSimulation'])->name('simulation.view.public');
    Route::post('/simulations/{id}/update-contact', [SimulateController::class, 'updateContactPreference'])->name('simulations.update-contact');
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
        Route::get('/credit', [DashboardController::class, 'credit'])->name('dashboard.credit');
    });

    Route::group(['prefix' => 'commissions'], function () {
        Route::get('/generate', [CommissionController::class, 'generateCommissions'])->name('commissions.generate');
        Route::post('/generate-post', [CommissionController::class, 'generateCommissionsPost'])->name('commissions.generate-post');
    });


    Route::get('/apolices', PolicyController::class)->name('policies');

    Route::get('/documentos', DocumentsController::class)->name('documents');

    Route::get('/calendario', CalendarController::class)->name('calendar');

    Route::get('/processos', [\App\Http\Controllers\ProcessManagementController::class, 'index'])->name('processes');

    Route::group(['prefix' => 'processos'], function () {
        Route::get('/criar', [\App\Http\Controllers\ProcessManagementController::class, 'create'])->name('process.create');
        Route::post('/criar', [\App\Http\Controllers\ProcessManagementController::class, 'store'])->name('process.store');

        Route::get('/prioridade/{priority}', [\App\Http\Controllers\ProcessManagementController::class, 'showByPriority'])
            ->name('process.priority');

        Route::get('/etapa/{stage}', [\App\Http\Controllers\ProcessManagementController::class, 'showByStage'])
            ->name('process.stage');

        Route::get('/concluidos/{status}', [\App\Http\Controllers\ProcessManagementController::class, 'showCompleted'])
            ->name('process.completed');

        Route::get('/emissor/{issuer}', [\App\Http\Controllers\ProcessManagementController::class, 'showByIssuer'])
            ->name('process.issuer');

        Route::get('/detalhe/{processId}', [\App\Http\Controllers\ProcessManagementController::class, 'showDetail'])
            ->name('process.detail');

        // API endpoints for drag-and-drop
        Route::patch('/{id}/priority', [\App\Http\Controllers\ProcessManagementController::class, 'updatePriority'])
            ->name('process.update-priority');

        Route::patch('/{id}/stage', [\App\Http\Controllers\ProcessManagementController::class, 'updateStage'])
            ->name('process.update-stage');

        Route::patch('/{id}/stage-detail', [\App\Http\Controllers\ProcessManagementController::class, 'updateStageFromDetail'])
            ->name('process.update-stage-detail');

        // Detail page updates
        Route::patch('/{proposalId}/holder/{holderId}', [\App\Http\Controllers\ProcessManagementController::class, 'updateAccountHolder'])
            ->name('process.update-holder');

        Route::post('/{proposalId}/documents', [\App\Http\Controllers\ProcessManagementController::class, 'uploadDocument'])
            ->name('process.upload-document');

        Route::delete('/documents/{documentId}', [\App\Http\Controllers\ProcessManagementController::class, 'deleteDocument'])
            ->name('process.delete-document');

        Route::post('/{id}/notes', [\App\Http\Controllers\ProcessManagementController::class, 'addProcessNote'])
            ->name('process.add-note');

        Route::patch('/{id}/funding-details', [\App\Http\Controllers\ProcessManagementController::class, 'updateFundingDetails'])
            ->name('process.update-funding-details');

        Route::patch('/{id}/simulation-map', [\App\Http\Controllers\ProcessManagementController::class, 'updateSimulationMap'])
            ->name('process.update-simulation-map');

        Route::patch('/{id}/pending-side', [\App\Http\Controllers\ProcessManagementController::class, 'updatePendingSide'])
            ->name('process.update-pending-side');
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

    Route::get('/coming-soon', function () {
        return Inertia::render('ComingSoon', [
            'feature' => request()->query('feature')
        ]);
    })->name('coming-soon');
});

require __DIR__ . '/auth.php';
require __DIR__ . '/emit_proposals.php';
require __DIR__ . '/proposals.php';
require __DIR__ . '/staff.php';



