<?php

use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CancellationDebtController;
use App\Http\Controllers\ComissoesController;
use App\Http\Controllers\CommissionController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentsController;
use App\Http\Controllers\HomepageController;
use App\Http\Controllers\NewsController;
use App\Http\Controllers\VouchersController;
use App\Http\Controllers\PaymentsController;
use App\Http\Controllers\PerformanceAnalysisController;
use App\Http\Controllers\PolicyController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\FinanciamentoController;
use App\Http\Controllers\RecrutamentoController;
use App\Http\Controllers\SimulateController;
use App\Http\Controllers\RealEstateController;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Auth::check() ? redirect('pagina-inicial') : redirect('inicio');
})->name('home');

Route::get('/inicio', function () {
    return Auth::check() ? redirect('pagina-inicial') : Inertia::render('Welcome');
})->name('welcome');

Route::get('/sobre', function () {
    return Inertia::render('About');
})->name('about');

Route::post('/sobre', [ContactController::class, 'store'])->name('contact.store');

Route::get('/condicoes-gerais', function () {
    return Inertia::render('TermsOfUse');
})->name('terms-of-use');

Route::get('/politica-privacidade', function () {
    return Inertia::render('PrivacyPolicy');
})->name('privacy-policy');

Route::get('/cookies', function () {
    return Inertia::render('Cookies');
})->name('cookies');

Route::get('/imobiliario', [RealEstateController::class, 'index'])->name('real-estate');
Route::get('/imobiliario/search', [RealEstateController::class, 'search'])->name('real-estate.search');
Route::get('/imobiliario/{id}', [RealEstateController::class, 'show'])->name('property-details');
Route::get('/favoritos', [RealEstateController::class, 'favorites'])->name('favorites');

// API routes for real estate leads (public, no auth required)
Route::post('/api/real-estate/leads', [\App\Http\Controllers\Api\RealEstateLeadController::class, 'store']);

Route::get('/financiamento', function () {
    return Inertia::render('Financiamento');
})->name('financiamento');

Route::post('/financiamento', [FinanciamentoController::class, 'store'])->name('financiamento.store');

Route::get('/recrutamento', function () {
    return Inertia::render('Recrutamento');
})->name('recrutamento');

Route::post('/recrutamento', [RecrutamentoController::class, 'store'])->name('recrutamento.store');

// Simulate routes (public and authenticated)
Route::group(['prefix' => 'simular'], function () {
    Route::get('/', [SimulateController::class, 'index'])->name('simulate');

    // Data-lookup routes used by both public and authenticated simulators
    Route::get('/acidentes-pessoais/profissoes', [SimulateController::class, 'getPersonalAccidentsProfessions'])->name('simulate-personal-accidents-professions');
    Route::get('/acidentes-pessoais/perguntas/{professionId}', [SimulateController::class, 'getPersonalAccidentsQuestions'])->name('simulate-personal-accidents-questions');

    Route::middleware(['auth', 'verified'])->group(function () {
        Route::get('/vida-pleno', [SimulateController::class, 'vp'])->name('simulate.vp');
        Route::get('/vida-habitacao', [SimulateController::class, 'vh'])->name('simulate.vh');
        Route::get('/saude', [SimulateController::class, 'health'])->name('simulate.health');
        Route::get('/saude-rvs', [SimulateController::class, 'healthRVS'])->name('simulate.health.rvs');
        Route::get('/acidentes-pessoais', [SimulateController::class, 'personalAccidents'])->name('simulate.personal-accidents');
        Route::post('/vida-pleno', [SimulateController::class, 'simulateVP'])->name('simulate-vp');
        Route::post('/saude', [SimulateController::class, 'simulateHealth'])->name('simulate-health');
        Route::post('/saude-rvs', [SimulateController::class, 'simulateHealthRVS'])->name('simulate-health-rvs');
        Route::post('/vida-habitacao', [SimulateController::class, 'simulateVH'])->name('simulate-vh');
        Route::post('/acidentes-pessoais', [SimulateController::class, 'simulatePersonalAccidents'])->name('simulate-personal-accidents');
    });
});

Route::get('/pagina-inicial', HomepageController::class)->middleware(['auth', 'verified'])->name('homepage');

// Public simulator routes (no auth required)
Route::group(['prefix' => 'publico'], function () {
    Route::get('/simular/vida-pleno', [SimulateController::class, 'vpPublic'])->name('simulate.vp.public');
    Route::get('/simular/vida-habitacao', [SimulateController::class, 'vhPublic'])->name('simulate.vh.public');
    Route::get('/simular/saude', [SimulateController::class, 'healthPublic'])->name('simulate.health.public');
    Route::get('/simular/saude-rvs', [SimulateController::class, 'healthPublicRVS'])->name('simulate.health.rvs.public');
    Route::get('/simular/acidentes-pessoais', [SimulateController::class, 'personalAccidentsPublic'])->name('simulate.personal-accidents.public');
    Route::post('/simular/vida-pleno', [SimulateController::class, 'simulateVPPublic'])->name('simulate-vp-public');
    Route::post('/simular/vida-habitacao', [SimulateController::class, 'simulateVHPublic'])->name('simulate-vh-public');
    Route::post('/simular/saude', [SimulateController::class, 'simulateHealthPublic'])->name('simulate-health-public');
    Route::post('/simular/saude-rvs', [SimulateController::class, 'simulateHealthPublicRVS'])->name('simulate-health-rvs-public');
    Route::post('/simular/acidentes-pessoais', [SimulateController::class, 'simulatePersonalAccidentsPublic'])->name('simulate-personal-accidents-public');

    // Public view to check simulations
    Route::match(['get', 'post'], '/simulacoes', [SimulateController::class, 'publicSimulations'])->name('simulations.public');
    Route::get('/simulacoes/{token}', [SimulateController::class, 'viewPublicSimulation'])->name('simulation.view.public');
    Route::post('/simulacoes/{id}/atualizar-contacto', [SimulateController::class, 'updateContactPreference'])->name('simulations.update-contact');
});

Route::middleware('auth')->group(function () {
    Route::get('/perfil', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/perfil', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/perfil', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Notifications routes
    Route::get('/notificacoes', [\App\Http\Controllers\NotificationsController::class, 'index'])->name('notifications.index');
    Route::post('/notificacoes/marcar-todas', [\App\Http\Controllers\NotificationsController::class, 'markAllAsRead'])->name('notifications.mark-all-read');
    Route::post('/notificacoes/{id}/marcar-lida', [\App\Http\Controllers\NotificationsController::class, 'markAsRead'])->name('notifications.mark-read');

    // Post-Training Follow-up routes
    // Management routes (CEO, SuperAdmin, AcademyDirector only)
    Route::prefix('acompanhamento-pos-formacao')->name('post-training-followup.')->middleware(['verified', 'role:CEO|SuperAdmin|AcademyDirector'])->group(function () {
        Route::get('/', [\App\Http\Controllers\PostTrainingFollowupController::class, 'index'])->name('index');
        Route::get('/criar', [\App\Http\Controllers\PostTrainingFollowupController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\PostTrainingFollowupController::class, 'store'])->name('store');
        Route::get('/submissao/{id}', [\App\Http\Controllers\PostTrainingFollowupController::class, 'showSubmission'])->name('submission.show');
        Route::get('/{id}', [\App\Http\Controllers\PostTrainingFollowupController::class, 'show'])->name('show');
        Route::put('/{id}', [\App\Http\Controllers\PostTrainingFollowupController::class, 'update'])->name('update');
        Route::post('/enviar', [\App\Http\Controllers\PostTrainingFollowupController::class, 'sendForm'])->name('send');
        Route::get('/utilizadores/lista', [\App\Http\Controllers\PostTrainingFollowupController::class, 'getUsers'])->name('users.list');
        Route::get('/submissoes/lista', [\App\Http\Controllers\PostTrainingFollowupController::class, 'getSubmissions'])->name('submissions.list');
        Route::post('/{id}/marcar-revisado', [\App\Http\Controllers\PostTrainingFollowupController::class, 'markAsReviewed'])->name('mark-reviewed');
        Route::post('/{id}/fechar', [\App\Http\Controllers\PostTrainingFollowupController::class, 'closeQuestionSet'])->name('close');

        // Notes routes
        Route::post('/notas', [\App\Http\Controllers\PostTrainingFollowupNotesController::class, 'store'])->name('notes.store');
        Route::put('/notas/{id}', [\App\Http\Controllers\PostTrainingFollowupNotesController::class, 'update'])->name('notes.update');
        Route::delete('/notas/{id}', [\App\Http\Controllers\PostTrainingFollowupNotesController::class, 'destroy'])->name('notes.destroy');
    });

    // User routes (Consultant, Trainee, TeamDirector, JuniorDistrictDirector) - Access checked in controller
    Route::prefix('meu-acompanhamento-pos-formacao')->name('my-post-training-followup.')->group(function () {
        Route::get('/', [\App\Http\Controllers\PostTrainingFollowupUserController::class, 'index'])->name('index');
        Route::get('/{id}', [\App\Http\Controllers\PostTrainingFollowupUserController::class, 'show'])->name('show');
        Route::post('/{id}/submeter', [\App\Http\Controllers\PostTrainingFollowupUserController::class, 'submit'])->name('submit');
        Route::put('/{id}/atualizar', [\App\Http\Controllers\PostTrainingFollowupUserController::class, 'update'])->name('update');
        Route::post('/{id}/nota', [\App\Http\Controllers\PostTrainingFollowupUserController::class, 'addNote'])->name('note.add');
    });

    // API routes that need session auth (moved from api.php)
    Route::prefix('web-api')->group(function () {
        Route::get('/news', [NewsController::class, 'apiIndex'])->name('web.news');
        Route::get('/commission-policies', [CommissionController::class, 'getCommissionPolicies'])->name('web.commission-policies');
        Route::get('/commission-summary/{commissionId}', [CommissionController::class, 'getCommissionSummary'])->name('web.commission-summary');
    });

    Route::group(['prefix' => 'painel'], function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/analisar', [DashboardController::class, 'analyse'])->name('dashboard.analyse');
        Route::get('/leads', [DashboardController::class, 'leads'])->name('dashboard.leads');
        Route::get('/contratos', [DashboardController::class, 'contracts'])->name('dashboard.contracts');
        Route::get('/equipa', [DashboardController::class, 'team'])->name('dashboard.team');
        Route::get('/ddjs', [DashboardController::class, 'ddjs'])->name('dashboard.ddjs');
        Route::get('/des', [DashboardController::class, 'des'])->name('dashboard.des');
        Route::get('/cs', [DashboardController::class, 'cs'])->name('dashboard.cs');
        Route::get('/pagamentos', [DashboardController::class, 'payments'])->name('dashboard.payments');
        Route::get('/despesas', [DashboardController::class, 'expenses'])->name('dashboard.expenses');
        Route::get('/total', [DashboardController::class, 'total'])->name('dashboard.total');
        Route::get('/cobrancas', [DashboardController::class, 'charges'])->name('dashboard.charges');
        Route::get('/credito', [DashboardController::class, 'credit'])->name('dashboard.credit');
        Route::get('/carteiras', [DashboardController::class, 'wallets'])->name('dashboard.wallets');
        Route::get('/producao', [DashboardController::class, 'production'])->name('dashboard.production');
    });

    Route::group(['prefix' => 'comissoes'], function () {
        Route::get('/gerar', [CommissionController::class, 'generateCommissions'])->name('commissions.generate');
        Route::post('/gerar-post', [CommissionController::class, 'generateCommissionsPost'])->name('commissions.generate-post');
    });


    Route::get('/apolices', PolicyController::class)->name('policies');
    Route::delete('/apolices/{id}', [PolicyController::class, 'delete'])->name('policy.delete');
    Route::post('/apolices/{id}/cancel', [PolicyController::class, 'cancel'])->name('policy.cancel');
    Route::post('/apolices/{id}/reactivate', [PolicyController::class, 'reactivate'])->name('policy.reactivate');

    // Documents routes (accessible to all authenticated users)
    Route::get('/documentos', [DocumentsController::class, 'index'])->name('documents');
    Route::get('/documentos/{id}/ver', [DocumentsController::class, 'view'])->name('documents.view');
    Route::get('/documentos/{id}/descarregar', [DocumentsController::class, 'download'])->name('documents.download');

    // Vouchers routes (accessible to all authenticated users)
    Route::get('/vales', [VouchersController::class, 'index'])->name('vouchers');
    Route::get('/vales/{id}/descarregar', [VouchersController::class, 'download'])->name('vouchers.download');

    Route::get('/calendario', CalendarController::class)->name('calendar');

    Route::get('/simulacoes', [SimulateController::class, 'indexSimulations'])->name('simulations.index');
    Route::get('/simulacoes/{id}/ver', [SimulateController::class, 'viewSimulation'])->name('simulation.view');
    Route::post('/simulacoes/{id}/atribuir', [SimulateController::class, 'assignSimulation'])->name('simulations.assign');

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

        // CC Document routes for existing proposals
        Route::post('/{proposalId}/cc-documents', [\App\Http\Controllers\CCDocumentController::class, 'uploadForExistingProposal'])->name('proposals.cc-documents.upload');
        Route::delete('/cc-documents/{documentId}', [\App\Http\Controllers\CCDocumentController::class, 'delete'])->name('proposals.cc-documents.delete');

        Route::post('/{proposalId}/documents', [\App\Http\Controllers\ProcessManagementController::class, 'uploadDocument'])
            ->name('process.upload-document');


        Route::get('/{proposalId}/documents/download-all', [\App\Http\Controllers\ProcessManagementController::class, 'downloadAllDocuments'])
            ->name('process.download-all');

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

        Route::patch('/{id}/atribuir', [\App\Http\Controllers\ProcessManagementController::class, 'updateAssignment'])
            ->middleware('role:CreditManager,CEO,Coordinator,NationalCoordinator,JuniorDistrictDirector,TeamDirector')
            ->name('process.update-assignment');

        Route::get('/assignable-users', [\App\Http\Controllers\ProcessManagementController::class, 'getAssignableUsers'])
            ->middleware('role:CreditManager,CEO,Coordinator,NationalCoordinator,JuniorDistrictDirector,TeamDirector')
            ->name('process.assignable-users');

        Route::delete('/{id}', [\App\Http\Controllers\ProcessManagementController::class, 'delete'])
            ->name('process.delete');
    });

    Route::group(['prefix' => 'analise-performance'], function () {
        // Main unified route for all performance analysis - redirects based on user role
        Route::get('/', [PerformanceAnalysisController::class, 'index'])->name('performance.analysis');

        // Tab-specific routes
        Route::get('/equipa', [PerformanceAnalysisController::class, 'team'])->name('performance.analysis.team');
        Route::get('/pessoal', [PerformanceAnalysisController::class, 'personal'])->name('performance.analysis.personal');

        // Historical analysis route
        Route::get('/historico/{year}/{month}', [PerformanceAnalysisController::class, 'historicalAnalysis'])->name('performance.analysis-historical');

        Route::post('/pessoal/post', [ PerformanceAnalysisController::class, 'personalPerformanceAnalysisPost'])->name('performance.personal-analysis-post');
    });


    Route::get('/comissoes', ComissoesController::class)->name('comissoes');
    Route::get('/comissoes/ultima', [ComissoesController::class, 'last'])->name('comissoes.last');
    Route::get('/comissoes/financeira', [ComissoesController::class, 'financial'])->name('commissions.financial');
    Route::get('/comissoes/comissoes-test', [ComissoesController::class, 'ceoDebug'])->middleware(['role:CEO|FinancialDirector'])->name('commissions.test');

    // Cancellation debt management (CEO and FinancialDirector only)
    Route::middleware(['role:CEO|FinancialDirector'])->prefix('comissoes/divida-cancelados')->group(function () {
        Route::get('/importar', [CancellationDebtController::class, 'importPage'])->name('cancellation-debt.import');
        Route::post('/importar', [CancellationDebtController::class, 'importCsv'])->name('cancellation-debt.import-csv');
        Route::get('/{user}', [CancellationDebtController::class, 'summary'])->name('cancellation-debt.summary');
        Route::get('/{user}/page', [CancellationDebtController::class, 'page'])->name('cancellation-debt.page');
        Route::post('/{user}/recovery', [CancellationDebtController::class, 'recover'])->name('cancellation-debt.recover');
    });

    // Financial Escriturados Routes (Financial only)
    Route::middleware(['role:FinancialDirector'])->group(function () {
        Route::get('/financeira/escriturados', [\App\Http\Controllers\FinancialEscrituradosController::class, 'index'])->name('financial.escriturados');
        Route::post('/financeira/escriturados/bulk-update', [\App\Http\Controllers\FinancialEscrituradosController::class, 'bulkUpdateToFundingDeeded'])->name('financial.escriturados.bulk-update');
    });

    // PDEADS Eligible Consultants Report (CEO and FinancialDirector)
    Route::get('/financeira/pdeads-elegiveis', [\App\Http\Controllers\PdeadsEligibleController::class, 'index'])
        ->middleware(['role:CEO|FinancialDirector|OperationsDirector'])
        ->name('pdeads.eligible');

    // Commission Receipt Routes
    Route::prefix('api/commissions')->group(function () {
        // Use explicit parameter name to avoid model binding for mock commission IDs
        Route::post('/{commissionId}/receipt', [\App\Http\Controllers\CommissionReceiptController::class, 'upload'])->where('commissionId', '[0-9]+|mock_commission_\d+_\d+');
        Route::get('/{commissionId}/receipt/view', [\App\Http\Controllers\CommissionReceiptController::class, 'view'])->where('commissionId', '[0-9]+|mock_commission_\d+_\d+');
        Route::get('/{commissionId}/receipt/download', [\App\Http\Controllers\CommissionReceiptController::class, 'download'])->where('commissionId', '[0-9]+|mock_commission_\d+_\d+');
        Route::delete('/{commissionId}/receipt', [\App\Http\Controllers\CommissionReceiptController::class, 'delete'])->where('commissionId', '[0-9]+|mock_commission_\d+_\d+');
        Route::post('/bulk-mark-paid', [\App\Http\Controllers\CommissionReceiptController::class, 'bulkMarkPaid']);
        Route::post('/{commissionId}/mark-paid', [\App\Http\Controllers\CommissionReceiptController::class, 'markPaid'])->where('commissionId', '[0-9]+|mock_commission_\d+_\d+');
        Route::post('/{commissionId}/mark-unpaid', [\App\Http\Controllers\CommissionReceiptController::class, 'markUnpaid'])->where('commissionId', '[0-9]+|mock_commission_\d+_\d+');
        Route::get('/export-receipts', [\App\Http\Controllers\CommissionReceiptController::class, 'exportReceipts']);
    });

    // Salary Payment Routes (Financial only)
    Route::middleware(['role:FinancialDirector'])->prefix('api/salaries')->group(function () {
        Route::get('/', [\App\Http\Controllers\SalaryPaymentController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\SalaryPaymentController::class, 'store']);
        Route::post('/{salary}/receipt', [\App\Http\Controllers\SalaryPaymentController::class, 'uploadReceipt']);
        Route::get('/{salary}/receipt/view', [\App\Http\Controllers\SalaryPaymentController::class, 'viewReceipt']);
        Route::get('/{salary}/receipt/download', [\App\Http\Controllers\SalaryPaymentController::class, 'downloadReceipt']);
        Route::delete('/{salary}/receipt', [\App\Http\Controllers\SalaryPaymentController::class, 'deleteReceipt']);
        Route::put('/{salary}', [\App\Http\Controllers\SalaryPaymentController::class, 'update']);
        Route::post('/bulk-mark-paid', [\App\Http\Controllers\SalaryPaymentController::class, 'bulkMarkPaid']);
        Route::post('/{salary}/mark-paid', [\App\Http\Controllers\SalaryPaymentController::class, 'markPaid']);
        Route::post('/{salary}/mark-unpaid', [\App\Http\Controllers\SalaryPaymentController::class, 'markUnpaid']);
        Route::get('/export-receipts', [\App\Http\Controllers\SalaryPaymentController::class, 'exportReceipts']);
    });

    Route::group(['prefix' => 'pagamentos'], function () {
        Route::get('/interno', [PaymentsController::class, 'internal'])->name('payments.internal');
        Route::get('/consultor', [PaymentsController::class, 'consultant'])->name('payments.consultant');
    });

    Route::get('/em-breve', function () {
        return Inertia::render('ComingSoon', [
            'feature' => request()->query('feature')
        ]);
    })->name('coming-soon');

    // News management routes (protected by NewsManagementAccess middleware)
    Route::group(['prefix' => 'admin/noticias', 'middleware' => [\App\Http\Middleware\NewsManagementAccess::class]], function () {
        Route::get('/', [NewsController::class, 'index'])->name('news.index');
        Route::get('/criar', [NewsController::class, 'create'])->name('news.create');
        Route::post('/', [NewsController::class, 'store'])->name('news.store');
        Route::get('/{id}/editar', [NewsController::class, 'edit'])->name('news.edit');
        Route::patch('/{id}', [NewsController::class, 'update'])->name('news.update');
        Route::delete('/{id}', [NewsController::class, 'destroy'])->name('news.destroy');
        Route::patch('/{id}/alternar-publicacao', [NewsController::class, 'togglePublish'])->name('news.toggle-publish');
    });

    // Public news detail route (accessible to all authenticated users)
    Route::get('/noticias/{slug}', [NewsController::class, 'show'])->name('news.show');

    // Documents management routes (protected by DocumentsManagementAccess middleware)
    Route::group(['prefix' => 'admin/documentos', 'middleware' => [\App\Http\Middleware\DocumentsManagementAccess::class]], function () {
        Route::get('/', [DocumentsController::class, 'manage'])->name('documents.manage');
        Route::get('/criar', [DocumentsController::class, 'create'])->name('documents.create');
        Route::post('/', [DocumentsController::class, 'store'])->name('documents.store');
        Route::get('/{id}/editar', [DocumentsController::class, 'edit'])->name('documents.edit');
        Route::patch('/{id}', [DocumentsController::class, 'update'])->name('documents.update');
        Route::delete('/{id}', [DocumentsController::class, 'destroy'])->name('documents.destroy');
        Route::post('/{id}/atribuir', [DocumentsController::class, 'assignUsers'])->name('documents.assign');
    });

    // Secure CC document view/download routes (authenticated users with proposal access)
    Route::get('/documentos/cc/{id}/visualizar', [\App\Http\Controllers\CCDocumentController::class, 'view'])->name('documents.cc.view');
    Route::get('/documentos/cc/{id}/descarregar', [\App\Http\Controllers\CCDocumentController::class, 'download'])->name('documents.cc.download');

    // Vouchers management routes (protected by DocumentsManagementAccess middleware)
    Route::group(['prefix' => 'admin/vales', 'middleware' => [\App\Http\Middleware\DocumentsManagementAccess::class]], function () {
        Route::get('/', [VouchersController::class, 'manage'])->name('vouchers.manage');
        Route::get('/criar', [VouchersController::class, 'create'])->name('vouchers.create');
        Route::post('/', [VouchersController::class, 'store'])->name('vouchers.store');
        Route::get('/{id}/editar', [VouchersController::class, 'edit'])->name('vouchers.edit');
        Route::patch('/{id}', [VouchersController::class, 'update'])->name('vouchers.update');
        Route::delete('/{id}', [VouchersController::class, 'destroy'])->name('vouchers.destroy');
    });

    // Real Estate management routes (protected by HousingManagementAccess middleware)
    Route::group(['prefix' => 'admin/imoveis', 'middleware' => [\App\Http\Middleware\HousingManagementAccess::class]], function () {
        Route::get('/', [\App\Http\Controllers\Admin\HouseController::class, 'index'])->name('admin.houses.index');
        Route::get('/criar', [\App\Http\Controllers\Admin\HouseController::class, 'create'])->name('admin.houses.create');
        Route::post('/', [\App\Http\Controllers\Admin\HouseController::class, 'store'])->name('admin.houses.store');
        Route::get('/{id}/editar', [\App\Http\Controllers\Admin\HouseController::class, 'edit'])->name('admin.houses.edit');
        Route::match(['put', 'post'], '/{id}', [\App\Http\Controllers\Admin\HouseController::class, 'update'])->name('admin.houses.update');
        Route::delete('/{id}', [\App\Http\Controllers\Admin\HouseController::class, 'destroy'])->name('admin.houses.destroy');
        Route::patch('/{id}/alternar-ativo', [\App\Http\Controllers\Admin\HouseController::class, 'toggleActive'])->name('admin.houses.toggle-active');
        Route::post('/{id}/documents', [\App\Http\Controllers\Admin\HouseController::class, 'uploadDocument'])->name('admin.houses.documents.upload');
        Route::delete('/{id}/documents/{documentId}', [\App\Http\Controllers\Admin\HouseController::class, 'deleteDocument'])->name('admin.houses.documents.delete');
        Route::post('/{id}/aprovar', [\App\Http\Controllers\Admin\HouseController::class, 'approve'])->name('admin.houses.approve');
        Route::post('/{id}/rejeitar', [\App\Http\Controllers\Admin\HouseController::class, 'reject'])->name('admin.houses.reject');
    });

    // Real Estate Agent routes
    Route::middleware(['auth', 'role:RealEstateAgent'])->group(function () {
        Route::get('/agente-imobiliario/estatisticas', [\App\Http\Controllers\RealEstateAgentController::class, 'statistics'])->name('real-estate-agent.statistics');
        Route::get('/agente-imobiliario/leads', [\App\Http\Controllers\RealEstateAgentController::class, 'leads'])->name('real-estate-agent.leads');
        Route::post('/agente-imobiliario/leads', [\App\Http\Controllers\RealEstateAgentController::class, 'storeLead'])->name('real-estate-agent.leads.store');
        Route::put('/agente-imobiliario/leads/{id}', [\App\Http\Controllers\RealEstateAgentController::class, 'updateLead'])->name('real-estate-agent.leads.update');
        Route::delete('/agente-imobiliario/leads/{id}', [\App\Http\Controllers\RealEstateAgentController::class, 'deleteLead'])->name('real-estate-agent.leads.delete');
    });

    // Real Estate settings routes (protected by HousingManagementAccess middleware)
    Route::group(['prefix' => 'admin/imobiliario', 'middleware' => [\App\Http\Middleware\HousingManagementAccess::class]], function () {
        Route::get('/definicoes', [\App\Http\Controllers\Admin\RealEstateSettingsController::class, 'index'])->name('admin.real-estate.settings');
        Route::put('/definicoes', [\App\Http\Controllers\Admin\RealEstateSettingsController::class, 'update'])->name('admin.real-estate.settings.update');
        Route::post('/estatisticas', [\App\Http\Controllers\Admin\RealEstateSettingsController::class, 'storeStatistic'])->name('admin.real-estate.statistics.store');
        Route::put('/estatisticas/{id}', [\App\Http\Controllers\Admin\RealEstateSettingsController::class, 'updateStatistic'])->name('admin.real-estate.statistics.update');
        Route::delete('/estatisticas/{id}', [\App\Http\Controllers\Admin\RealEstateSettingsController::class, 'destroyStatistic'])->name('admin.real-estate.statistics.destroy');
        Route::get('/estatisticas', [\App\Http\Controllers\Admin\RealEstateAnalyticsController::class, 'index'])->name('admin.real-estate.analytics');
    });
});

// API routes for real estate leads (public, no auth required)
Route::post('/api/real-estate/leads', [\App\Http\Controllers\Api\RealEstateLeadController::class, 'store']);

Route::middleware('auth')->group(function () {

    // Email settings routes (CEO only)
    Route::group(['prefix' => 'admin/definicoes-email', 'middleware' => [\App\Http\Middleware\EmailSettingsAccess::class]], function () {
        Route::get('/', [\App\Http\Controllers\Admin\EmailSettingsController::class, 'index'])->name('admin.email-settings.index');
        Route::put('/{id}', [\App\Http\Controllers\Admin\EmailSettingsController::class, 'update'])->name('admin.email-settings.update');
        Route::post('/bulk-update', [\App\Http\Controllers\Admin\EmailSettingsController::class, 'bulkUpdate'])->name('admin.email-settings.bulk-update');
        Route::post('/{id}/testar', [\App\Http\Controllers\Admin\EmailSettingsController::class, 'sendTest'])->name('admin.email-settings.test');
        Route::post('/{id}/testar-customizado', [\App\Http\Controllers\Admin\EmailSettingsController::class, 'sendTestCustom'])->name('admin.email-settings.test-custom');
    });

    // General settings routes (CEO only)
    Route::group(['prefix' => 'admin/definicoes-gerais'], function () {
        Route::get('/', [\App\Http\Controllers\Admin\GeneralSettingsController::class, 'index'])->name('admin.general-settings.index');
        Route::put('/', [\App\Http\Controllers\Admin\GeneralSettingsController::class, 'update'])->name('admin.general-settings.update');
        Route::post('/', [\App\Http\Controllers\Admin\GeneralSettingsController::class, 'update'])->name('admin.general-settings.update');
    });

    // Commission settings routes (CEO and FinancialDirector - access checked in controller)
    Route::group(['prefix' => 'admin/definicoes-comissoes'], function () {
        Route::get('/', [\App\Http\Controllers\Admin\CommissionSettingsController::class, 'index'])->name('admin.commission-settings.index');
        Route::post('/', [\App\Http\Controllers\Admin\CommissionSettingsController::class, 'update'])->name('admin.commission-settings.update');
        Route::get('/historico', [\App\Http\Controllers\Admin\CommissionSettingsController::class, 'history'])->name('admin.commission-settings.history');
    });

    // Homepage content routes (CEO and MarketingDirector)
    Route::group(['prefix' => 'admin/conteudo-homepage'], function () {
        Route::get('/', [\App\Http\Controllers\Admin\HomepageContentController::class, 'index'])->name('admin.homepage-content.index');
        Route::put('/', [\App\Http\Controllers\Admin\HomepageContentController::class, 'update'])->name('admin.homepage-content.update');
        Route::post('/', [\App\Http\Controllers\Admin\HomepageContentController::class, 'update'])->name('admin.homepage-content.update');
    });
});

require __DIR__ . '/auth.php';
require __DIR__ . '/emit_proposals.php';
require __DIR__ . '/proposals.php';
require __DIR__ . '/staff.php';
require __DIR__ . '/academy.php';

// Temporary debugging route to check CC documents for a proposal
// Remove this after debugging
Route::middleware(['auth'])->get('/debug/proposal/{id}/cc-documents', function ($id) {
    $proposal = \App\Models\Proposal::findOrFail($id);
    $proposal->loadProposalDetails();
    
    $insuranceProposal = $proposal->proposalDetails;
    $debugInfo = [
        'proposal_id' => $proposal->id,
        'insurance_proposal_id' => $insuranceProposal?->id,
        'insured_people' => [],
        'policyholder' => null,
        'all_documents' => [],
        'cc_documents_found' => [],
    ];
    
    if ($insuranceProposal) {
        $insuranceProposal->load(['insuredPeople', 'policyHolder']);
        
        // Get insured people info
        if ($insuranceProposal->insuredPeople) {
            foreach ($insuranceProposal->insuredPeople as $insuredPerson) {
                $debugInfo['insured_people'][] = [
                    'id' => $insuredPerson->id,
                    'name' => $insuredPerson->name,
                    'taxpayer_number' => $insuredPerson->taxpayer_number,
                ];
            }
        }
        
        // Get policyholder info
        if ($insuranceProposal->policyHolder) {
            $debugInfo['policyholder'] = [
                'id' => $insuranceProposal->policyHolder->id,
                'name' => $insuranceProposal->policyHolder->name,
                'taxpayer_number' => $insuranceProposal->policyHolder->taxpayer_number,
            ];
        }
        
        // Get all documents for this proposal
        $allDocs = \App\Models\Document::where('proposal_id', $proposal->id)->get();
        $debugInfo['all_documents'] = $allDocs->map(function ($doc) {
            return [
                'id' => $doc->id,
                'name' => $doc->name,
                'proposal_id' => $doc->proposal_id,
                'policyholder_id' => $doc->policyholder_id,
                'insured_person_id' => $doc->insured_person_id,
                'document_type' => $doc->document_type,
                'identity_document_type' => $doc->identity_document_type,
                'is_sensitive' => $doc->is_sensitive,
                'document_side' => $doc->document_side,
                'cc_side' => $doc->cc_side,
            ];
        })->toArray();
        
        // Check what the controller query would find
        if ($insuranceProposal->insuredPeople) {
            foreach ($insuranceProposal->insuredPeople as $insuredPerson) {
                // First, check ALL documents for this insured person (without filters)
                $allDocsForPerson = \App\Models\Document::where('proposal_id', $proposal->id)
                    ->where('insured_person_id', $insuredPerson->id)
                    ->get();
                
                // Then check what the controller query would find
                $insuredCCs = \App\Models\Document::where('proposal_id', $proposal->id)
                    ->where('insured_person_id', $insuredPerson->id)
                    ->where(function($q) {
                        $q->where('document_type', 'cc')
                          ->orWhere(function($subQ) {
                              $subQ->whereNotNull('identity_document_type')
                                   ->whereIn('identity_document_type', ['cc', 'passport', 'titulo_residencia', 'other']);
                          });
                    })
                    ->where('is_sensitive', true)
                    ->get();
                
                $personDebug = [
                    'insured_person_id' => $insuredPerson->id,
                    'insured_person_name' => $insuredPerson->name,
                    'all_documents_for_person' => $allDocsForPerson->map(function ($doc) {
                        return [
                            'id' => $doc->id,
                            'name' => $doc->name,
                            'document_type' => $doc->document_type,
                            'identity_document_type' => $doc->identity_document_type,
                            'is_sensitive' => $doc->is_sensitive,
                            'document_side' => $doc->document_side,
                            'cc_side' => $doc->cc_side,
                        ];
                    })->toArray(),
                    'matching_documents' => $insuredCCs->map(function ($doc) {
                        return [
                            'id' => $doc->id,
                            'name' => $doc->name,
                            'document_type' => $doc->document_type,
                            'identity_document_type' => $doc->identity_document_type,
                            'is_sensitive' => $doc->is_sensitive,
                            'document_side' => $doc->document_side,
                            'cc_side' => $doc->cc_side,
                        ];
                    })->toArray(),
                ];
                
                if ($insuredCCs->isEmpty()) {
                    // Check why documents don't match
                    $reasons = [];
                    if ($allDocsForPerson->isEmpty()) {
                        $reasons[] = 'No documents exist for this insured person';
                    } else {
                        $hasWrongSensitive = $allDocsForPerson->where('is_sensitive', '!=', true)->isNotEmpty();
                        $hasWrongType = $allDocsForPerson->filter(function($doc) {
                            return $doc->document_type !== 'cc' && 
                                   !in_array($doc->identity_document_type, ['cc', 'passport', 'titulo_residencia', 'other']);
                        })->isNotEmpty();
                        
                        if ($hasWrongSensitive) {
                            $reasons[] = 'Some documents have is_sensitive = false or NULL';
                        }
                        if ($hasWrongType) {
                            $reasons[] = 'Some documents don\'t match document_type or identity_document_type criteria';
                        }
                    }
                    $personDebug['reasons'] = $reasons;
                }
                
                $debugInfo['cc_documents_found'][] = $personDebug;
            }
        }
    }
    
    return response()->json($debugInfo, 200, [], JSON_PRETTY_PRINT);
})->name('debug.proposal.cc-documents');




// TEMP: dev login bypass — remove before merge
Route::get('/dev-login/{id}', function ($id) {
    if (app()->environment('local')) {
        auth()->loginUsingId($id);
        return redirect()->intended('/pagina-inicial');
    }
    abort(404);
})->name('dev.login');
