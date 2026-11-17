<?php

use App\Http\Controllers\AcademyController;
use App\Http\Controllers\AcademyCandidatesController;
use App\Http\Controllers\AcademyConsultantContractController;
use App\Http\Controllers\AcademyModulesController;
use App\Http\Controllers\AcademyVideoGenerationsController;
use App\Http\Controllers\AcademyClassesController;
use App\Http\Controllers\AcademyTraineesController;
use App\Http\Controllers\AcademyTraineeModulesController;
use App\Http\Controllers\AcademyQuizzesController;
use App\Http\Controllers\AcademyQuizDraftsController;
use App\Http\Controllers\AcademyQuizAttemptsController;
use App\Http\Controllers\AcademyModuleEvaluationsController;
use App\Http\Controllers\AcademyDocumentsController;
use App\Http\Controllers\AcademyScheduleController;
use App\Http\Controllers\AcademyTraineeFormacaoController;
use Illuminate\Support\Facades\Route;

// Academy routes - Read-only access (all academy roles)
// LF-100326 — os Coordenadores Norte/Sul entram como o Coordenador (decisão do André, 24/09).
Route::middleware(['auth', 'role:AcademyDirector|CEO|SuperAdmin|OperationsDirector|NationalCoordinator|Coordinator|NorthCoordinator|SouthCoordinator|AdministrativeCoordinator'])->prefix('academia')->group(function () {
    // Dashboard
    Route::get('/', [AcademyController::class, 'index'])->name('academy.index');
    Route::get('/dashboard', [AcademyController::class, 'dashboard'])->name('academy.dashboard');

    // Modules - view only
    Route::get('/modulos', [AcademyModulesController::class, 'index'])->name('academy.modules.index');

    // Classes (Turmas) - view only
    Route::get('/turmas', [AcademyClassesController::class, 'index'])->name('academy.classes.index');
    Route::get('/turmas/{id}', [AcademyClassesController::class, 'show'])->where('id', '[0-9]+')->name('academy.classes.show');

    // Trainees (Formandos) - view only
    Route::get('/formandos', [AcademyTraineesController::class, 'index'])->name('academy.trainees.index');
    Route::get('/formandos/{id}', [AcademyTraineesController::class, 'show'])->where('id', '[0-9]+')->name('academy.trainees.show');

    // Quizzes - view only
    Route::get('/quizzes', [AcademyQuizzesController::class, 'index'])->name('academy.quizzes.index');
    Route::get('/quizzes/{id}', [AcademyQuizzesController::class, 'show'])->where('id', '[0-9]+')->name('academy.quizzes.show');

    // Quiz Attempts - view only: a direção vê-as em /academia/formador/tentativas/{id}
    // (academy.trainer.quiz-attempts.show). LF-100435 — a rota que aqui estava
    // tinha o mesmo URI da do formando (mais abaixo), que a substituía: o nome
    // academy.quiz-attempts.show não existia em runtime.

    // Documents - view/download only
    Route::get('/documentos', [AcademyDocumentsController::class, 'index'])->name('academy.documents.index');
    Route::get('/documentos/{id}/ver', [AcademyDocumentsController::class, 'view'])->name('academy.documents.view');
    Route::get('/documentos/{id}/descarregar', [AcademyDocumentsController::class, 'download'])->name('academy.documents.download');

    // Schedule - view only
    Route::get('/calendario', [AcademyScheduleController::class, 'index'])->name('academy.schedule.index');
    Route::get('/calendario/{id}', [AcademyScheduleController::class, 'show'])->where('id', '[0-9]+')->name('academy.schedule.show');
});

// Academy routes - Management access (AcademyDirector, CEO, SuperAdmin only)
Route::middleware(['auth', 'role:AcademyDirector|CEO|SuperAdmin'])->prefix('academia')->group(function () {
    // Modules - management
    Route::get('/modulos/criar', [AcademyModulesController::class, 'create'])->name('academy.modules.create');
    Route::post('/modulos', [AcademyModulesController::class, 'store'])->name('academy.modules.store');
    Route::get('/modulos/{id}/editar', [AcademyModulesController::class, 'edit'])->name('academy.modules.edit');
    Route::patch('/modulos/{id}/arquivar', [AcademyModulesController::class, 'toggleArchive'])->name('academy.modules.toggle-archive');
    Route::patch('/modulos/{id}', [AcademyModulesController::class, 'update'])->name('academy.modules.update');
    // LF-100445 — a Mida gera o vídeo de um módulo a partir de um guião.
    Route::post('/modulos/{id}/videos-mida', [AcademyVideoGenerationsController::class, 'store'])->where('id', '[0-9]+')->name('academy.modules.video-generations.store');
    Route::post('/modulos/{id}/videos-mida/{generation}/repetir', [AcademyVideoGenerationsController::class, 'retry'])->where(['id' => '[0-9]+', 'generation' => '[0-9]+'])->name('academy.modules.video-generations.retry');

    // Classes (Turmas) - management (specific routes before generic {id} routes)
    Route::get('/turmas/criar', [AcademyClassesController::class, 'create'])->name('academy.classes.create');
    Route::post('/turmas', [AcademyClassesController::class, 'store'])->name('academy.classes.store');
    Route::get('/turmas/{id}/editar', [AcademyClassesController::class, 'edit'])->name('academy.classes.edit');
    Route::patch('/turmas/{id}', [AcademyClassesController::class, 'update'])->name('academy.classes.update');
    Route::post('/turmas/{id}/inscrever', [AcademyClassesController::class, 'enroll'])->name('academy.classes.enroll');
    Route::delete('/turmas/{id}/desinscrever/{enrollmentId}', [AcademyClassesController::class, 'unenroll'])->name('academy.classes.unenroll');
    // Note: The show route is now in the read-only group above to allow all academy roles to view classes

    // Quizzes - management (specific routes before generic {id} routes)
    Route::get('/quizzes/criar', [AcademyQuizzesController::class, 'create'])->name('academy.quizzes.create');
    Route::post('/quizzes', [AcademyQuizzesController::class, 'store'])->name('academy.quizzes.store');
    Route::get('/quizzes/{id}/editar', [AcademyQuizzesController::class, 'edit'])->name('academy.quizzes.edit');
    Route::patch('/quizzes/{id}', [AcademyQuizzesController::class, 'update'])->name('academy.quizzes.update');
    Route::patch('/quizzes/{id}/arquivar', [AcademyQuizzesController::class, 'toggleArchive'])->name('academy.quizzes.toggle-archive');
    Route::delete('/quizzes/{id}', [AcademyQuizzesController::class, 'destroy'])->name('academy.quizzes.destroy');
    Route::get('/quizzes/{id}/atribuir', [AcademyQuizzesController::class, 'showAssignForm'])->name('academy.quizzes.assign-form');
    Route::post('/quizzes/{id}/atribuir', [AcademyQuizzesController::class, 'assign'])->name('academy.quizzes.assign');
    // Note: The show route is now in the read-only group above to allow all academy roles to view quizzes

    // Quiz Drafts - management
    Route::get('/rascunhos', [AcademyQuizDraftsController::class, 'index'])->name('academy.drafts.index');
    Route::get('/rascunhos/criar', [AcademyQuizDraftsController::class, 'create'])->name('academy.drafts.create');
    Route::post('/rascunhos', [AcademyQuizDraftsController::class, 'store'])->name('academy.drafts.store');
    Route::get('/rascunhos/{id}/editar', [AcademyQuizDraftsController::class, 'edit'])->name('academy.drafts.edit');
    Route::patch('/rascunhos/{id}', [AcademyQuizDraftsController::class, 'update'])->name('academy.drafts.update');
    Route::delete('/rascunhos/{id}', [AcademyQuizDraftsController::class, 'destroy'])->name('academy.drafts.destroy');
    Route::post('/rascunhos/{id}/finalizar', [AcademyQuizDraftsController::class, 'complete'])->name('academy.drafts.complete');

    // Quiz Attempts - management. LF-100435 — iniciar/submeter são só do formando
    // (grupo role:Trainee mais abaixo): as rotas com o mesmo método e URI que aqui
    // estavam eram substituídas por essas, e os nomes não existiam em runtime.
    Route::post('/tentativas/{attemptId}/avaliar', [AcademyQuizAttemptsController::class, 'grade'])->name('academy.quiz-attempts.grade');

    // Module Evaluations - management
    Route::post('/avaliacoes', [AcademyModuleEvaluationsController::class, 'store'])->name('academy.evaluations.store');
    Route::post('/avaliacoes/nota-direta', [AcademyModuleEvaluationsController::class, 'createDirectGrade'])->name('academy.evaluations.direct-grade');
    Route::patch('/avaliacoes/{id}', [AcademyModuleEvaluationsController::class, 'update'])->name('academy.evaluations.update');

    // Documents - management
    Route::get('/documentos/criar', [AcademyDocumentsController::class, 'create'])->name('academy.documents.create');
    Route::post('/documentos', [AcademyDocumentsController::class, 'store'])->name('academy.documents.store');
    Route::get('/documentos/{id}/editar', [AcademyDocumentsController::class, 'edit'])->name('academy.documents.edit');
    Route::put('/documentos/{id}', [AcademyDocumentsController::class, 'update'])->name('academy.documents.update');
    Route::delete('/documentos/{id}', [AcademyDocumentsController::class, 'destroy'])->name('academy.documents.destroy');

    // Schedule - management (specific routes before generic {id} routes)
    Route::get('/calendario/criar', [AcademyScheduleController::class, 'create'])->name('academy.schedule.create');
    Route::post('/calendario', [AcademyScheduleController::class, 'store'])->name('academy.schedule.store');
    Route::patch('/calendario/{id}', [AcademyScheduleController::class, 'update'])->name('academy.schedule.update');
    Route::patch('/calendario/{id}/estado', [AcademyScheduleController::class, 'updateStatus'])->name('academy.schedule.update-status');
    Route::post('/calendario/{id}/concluir', [AcademyScheduleController::class, 'markAsComplete'])->name('academy.schedule.complete');
    Route::post('/calendario/{id}/presencas', [AcademyScheduleController::class, 'recordAttendance'])->name('academy.schedule.attendance');
    Route::delete('/calendario/{id}', [AcademyScheduleController::class, 'destroy'])->name('academy.schedule.destroy');
    // Note: The show route is now in the read-only group above to allow all academy roles to view schedule

    // Trainees - management actions
    Route::post('/formandos/{id}/concluir', [AcademyTraineesController::class, 'complete'])->name('academy.trainees.complete');

    // LF-100170 — contrato de consultor: ver ficheiros, validar assinatura (= converter em consultor), rejeitar
    Route::get('/formandos/{id}/contrato/{kind}', [AcademyConsultantContractController::class, 'managementFile'])
        ->where(['id' => '[0-9]+', 'kind' => 'minuta|assinado|identificacao'])
        ->name('academy.trainees.contract.file');
    Route::post('/formandos/{id}/contrato/validar', [AcademyConsultantContractController::class, 'validateContract'])
        ->where('id', '[0-9]+')
        ->name('academy.trainees.contract.validate');
    Route::post('/formandos/{id}/contrato/rejeitar', [AcademyConsultantContractController::class, 'rejectContract'])
        ->where('id', '[0-9]+')
        ->name('academy.trainees.contract.reject');
});

// Candidates routes — recruitment tier (Package U, LF-100082/83/189).
// CEO/SuperAdmin/AcademyDirector + the whole director tier can recruit; per-action
// authorization (create/edit/upload/note/advance-stage vs. read-only, and the
// pre-formando scope) is enforced by AcademyCandidatePolicy inside the controller.
// JuniorDistrictDirector (DDJ) is added here — it had zero candidate access before.
Route::middleware(['auth', 'role:AcademyDirector|CEO|SuperAdmin|OperationsDirector|NationalCoordinator|Coordinator|NorthCoordinator|SouthCoordinator|AdministrativeCoordinator|TeamDirector|JuniorDistrictDirector'])->prefix('academia')->group(function () {
    // Candidates - general access
    Route::get('/candidatos', [AcademyCandidatesController::class, 'index'])->name('academy.candidates.index');
    Route::get('/candidatos/criar', [AcademyCandidatesController::class, 'create'])->name('academy.candidates.create');
    Route::post('/candidatos', [AcademyCandidatesController::class, 'store'])->name('academy.candidates.store');
    Route::get('/candidatos/{id}', [AcademyCandidatesController::class, 'show'])->where('id', '[0-9]+')->name('academy.candidates.show');
    Route::patch('/candidatos/{id}', [AcademyCandidatesController::class, 'update'])->name('academy.candidates.update');
    Route::post('/candidatos/{id}/documentos', [AcademyCandidatesController::class, 'uploadDocument'])->name('academy.candidates.upload-document');
    Route::post('/candidatos/{id}/notas', [AcademyCandidatesController::class, 'addNote'])->name('academy.candidates.add-note');
    Route::post('/candidatos/{id}/etapa', [AcademyCandidatesController::class, 'advanceStage'])->name('academy.candidates.advance-stage');
});

// Candidates routes (admin only - management actions)
Route::middleware(['auth', 'role:AcademyDirector|CEO|SuperAdmin'])->prefix('academia')->group(function () {
    // Candidates - admin management actions
    Route::get('/candidatos/por-email', [AcademyCandidatesController::class, 'findByEmail'])->name('academy.candidates.find-by-email');
    Route::post('/candidatos/{id}/registar', [AcademyCandidatesController::class, 'register'])->name('academy.candidates.register');
    Route::post('/candidatos/{id}/recusar', [AcademyCandidatesController::class, 'reject'])->name('academy.candidates.reject');
    Route::post('/candidatos/{id}/enviar-email', [AcademyCandidatesController::class, 'sendEmail'])->name('academy.candidates.send-email');
    Route::delete('/candidatos/{id}', [AcademyCandidatesController::class, 'destroy'])->name('academy.candidates.destroy');
});

// Trainer routes (same views as AcademyDirector but limited to their own data)
// AcademyDirector can also access quiz attempt viewing (grading restricted to Trainers in controller)
Route::middleware(['auth', 'role:Trainer|AcademyDirector|CEO|SuperAdmin'])->prefix('academia/formador')->group(function () {
    // Dashboard - same as AcademyDirector but filtered
    Route::get('/', [AcademyController::class, 'trainerDashboard'])->name('academy.trainer.dashboard');
    
    // Classes - only their own classes (specific routes before generic {id} routes)
    Route::get('/turmas', [AcademyClassesController::class, 'trainerIndex'])->name('academy.trainer.classes.index');
    Route::get('/turmas/criar', [AcademyClassesController::class, 'trainerCreate'])->name('academy.trainer.classes.create');
    Route::post('/turmas', [AcademyClassesController::class, 'trainerStore'])->name('academy.trainer.classes.store');
    Route::get('/turmas/{id}/editar', [AcademyClassesController::class, 'edit'])->name('academy.trainer.classes.edit');
    Route::patch('/turmas/{id}', [AcademyClassesController::class, 'update'])->name('academy.trainer.classes.update');
    Route::post('/turmas/{id}/inscrever', [AcademyClassesController::class, 'trainerEnroll'])->name('academy.trainer.classes.enroll');
    Route::delete('/turmas/{id}/desinscrever/{enrollmentId}', [AcademyClassesController::class, 'trainerUnenroll'])->name('academy.trainer.classes.unenroll');
    // Generic {id} route must come after all specific routes
    Route::get('/turmas/{id}', [AcademyClassesController::class, 'show'])->name('academy.trainer.classes.show');
    
    // Trainees in their classes
    Route::get('/formandos', [AcademyTraineesController::class, 'trainerIndex'])->name('academy.trainer.trainees.index');
    Route::get('/formandos/{id}', [AcademyTraineesController::class, 'show'])->name('academy.trainer.trainees.show');
    
    // Quizzes - create and manage their own (specific routes before generic {id} routes)
    Route::get('/quizzes', [AcademyQuizzesController::class, 'index'])->name('academy.trainer.quizzes.index');
    Route::get('/quizzes/criar', [AcademyQuizzesController::class, 'create'])->name('academy.trainer.quizzes.create');
    Route::post('/quizzes', [AcademyQuizzesController::class, 'store'])->name('academy.trainer.quizzes.store');
    Route::get('/quizzes/{id}/editar', [AcademyQuizzesController::class, 'edit'])->name('academy.trainer.quizzes.edit');
    Route::patch('/quizzes/{id}', [AcademyQuizzesController::class, 'update'])->name('academy.trainer.quizzes.update');
    Route::patch('/quizzes/{id}/arquivar', [AcademyQuizzesController::class, 'toggleArchive'])->name('academy.trainer.quizzes.toggle-archive');
    Route::delete('/quizzes/{id}', [AcademyQuizzesController::class, 'destroy'])->name('academy.trainer.quizzes.destroy');
    Route::get('/quizzes/{id}/atribuir', [AcademyQuizzesController::class, 'showAssignForm'])->name('academy.trainer.quizzes.assign-form');
    Route::post('/quizzes/{id}/atribuir', [AcademyQuizzesController::class, 'assign'])->name('academy.trainer.quizzes.assign');
    // Generic {id} route must come after all specific routes
    Route::get('/quizzes/{id}', [AcademyQuizzesController::class, 'show'])->name('academy.trainer.quizzes.show');

    // Quiz Drafts
    Route::get('/rascunhos', [AcademyQuizDraftsController::class, 'index'])->name('academy.trainer.drafts.index');
    Route::get('/rascunhos/criar', [AcademyQuizDraftsController::class, 'create'])->name('academy.trainer.drafts.create');
    Route::post('/rascunhos', [AcademyQuizDraftsController::class, 'store'])->name('academy.trainer.drafts.store');
    Route::get('/rascunhos/{id}/editar', [AcademyQuizDraftsController::class, 'edit'])->name('academy.trainer.drafts.edit');
    Route::patch('/rascunhos/{id}', [AcademyQuizDraftsController::class, 'update'])->name('academy.trainer.drafts.update');
    Route::delete('/rascunhos/{id}', [AcademyQuizDraftsController::class, 'destroy'])->name('academy.trainer.drafts.destroy');
    Route::post('/rascunhos/{id}/finalizar', [AcademyQuizDraftsController::class, 'complete'])->name('academy.trainer.drafts.complete');

    // Quiz Attempts - grade only (view route is defined separately to allow FinancialDirector access)
    Route::post('/tentativas/{attemptId}/avaliar', [AcademyQuizAttemptsController::class, 'grade'])->name('academy.trainer.quiz-attempts.grade');
    
    // Schedule - view and create for their classes (specific routes before generic {id} routes)
    Route::get('/calendario', [AcademyScheduleController::class, 'trainerIndex'])->name('academy.trainer.schedule.index');
    Route::get('/calendario/criar', [AcademyScheduleController::class, 'trainerCreate'])->name('academy.trainer.schedule.create');
    Route::post('/calendario', [AcademyScheduleController::class, 'store'])->name('academy.trainer.schedule.store');
    Route::patch('/calendario/{id}', [AcademyScheduleController::class, 'update'])->name('academy.trainer.schedule.update');
    Route::patch('/calendario/{id}/estado', [AcademyScheduleController::class, 'updateStatus'])->name('academy.trainer.schedule.update-status');
    Route::post('/calendario/{id}/concluir', [AcademyScheduleController::class, 'markAsComplete'])->name('academy.trainer.schedule.complete');
    Route::post('/calendario/{id}/presencas', [AcademyScheduleController::class, 'recordAttendance'])->name('academy.trainer.schedule.attendance');
    Route::delete('/calendario/{id}', [AcademyScheduleController::class, 'destroy'])->name('academy.trainer.schedule.destroy');
    // Generic {id} route must come after all specific routes
    Route::get('/calendario/{id}', [AcademyScheduleController::class, 'show'])->name('academy.trainer.schedule.show');
    
    // Modules - view only
    Route::get('/modulos', [AcademyModulesController::class, 'index'])->name('academy.trainer.modules.index');
    
    // Documents - view and upload for their classes
    Route::get('/documentos', [AcademyDocumentsController::class, 'trainerIndex'])->name('academy.trainer.documents.index');
    Route::get('/documentos/criar', [AcademyDocumentsController::class, 'trainerCreate'])->name('academy.trainer.documents.create');
    Route::post('/documentos', [AcademyDocumentsController::class, 'store'])->name('academy.trainer.documents.store');
    Route::get('/documentos/{id}/editar', [AcademyDocumentsController::class, 'edit'])->name('academy.trainer.documents.edit');
    Route::put('/documentos/{id}', [AcademyDocumentsController::class, 'update'])->name('academy.trainer.documents.update');
    Route::delete('/documentos/{id}', [AcademyDocumentsController::class, 'destroy'])->name('academy.trainer.documents.destroy');
});

// Quiz attempt view for trainers and academy management
Route::middleware(['auth', 'role:Trainer|AcademyDirector|CEO|SuperAdmin'])
    ->get('/academia/formador/tentativas/{attemptId}', [AcademyQuizAttemptsController::class, 'show'])
    ->name('academy.trainer.quiz-attempts.show');

// Module video streaming (Range-enabled) — available to every academy role that can view modules
// LF-100190 — AcademyModulesController::authorizeVideoScope() lê esta lista
// (menos o Trainee, que tem o seu percurso): acrescentar aqui um papel é dar-lhe
// os vídeos. Norte/Sul entram como o Coordenador, como em /academia/modulos
// (LF-100326) — antes abriam a página dos módulos e o leitor ia para casa.
Route::middleware(['auth', 'role:AcademyDirector|CEO|SuperAdmin|OperationsDirector|NationalCoordinator|Coordinator|NorthCoordinator|SouthCoordinator|AdministrativeCoordinator|Trainer|Trainee'])
    ->get('/academia/modulos/videos/{id}', [AcademyModulesController::class, 'streamVideo'])
    ->where('id', '[0-9]+')
    ->name('academy.modules.videos.stream');

// Q&A dos vídeos — respostas dos formadores / Diretor da Academia (Área do Formando, LF-100057)
Route::middleware(['auth', 'role:Trainer|AcademyDirector|CEO|SuperAdmin'])->prefix('academia')->group(function () {
    Route::get('/formador/perguntas', [AcademyTraineeFormacaoController::class, 'questionsIndex'])->name('academy.trainer.questions');
    Route::post('/formador/perguntas/{questionId}/responder', [AcademyTraineeFormacaoController::class, 'storeReply'])->where('questionId', '[0-9]+')->name('academy.trainer.questions.reply');
});

// LF-100170 / LF-1161 — o meu contrato de consultor (página + ficheiros). Sem
// middleware de papel: o formando vê-o como sempre e quem foi formando e já foi
// convertido continua a vê-lo, só em leitura — é aí que lê que a cópia do BI/CC
// foi eliminada. Quem nunca foi formando volta à homepage, como com role:Trainee.
// A regra está em AcademyConsultantContractController::contractAccess().
Route::middleware(['auth'])->prefix('academia')->group(function () {
    Route::get('/contrato', [AcademyConsultantContractController::class, 'show'])->name('academy.trainee.contract');
    Route::get('/contrato/ficheiro/{kind}', [AcademyConsultantContractController::class, 'file'])
        ->where('kind', 'minuta|assinado|identificacao')
        ->name('academy.trainee.contract.file');
});

// Trainee routes (Trainee role)
Route::middleware(['auth', 'role:Trainee'])->prefix('academia')->group(function () {
    Route::get('/meu-calendario', [AcademyScheduleController::class, 'traineeSchedule'])->name('academy.trainee.schedule');
    Route::get('/meus-documentos', [AcademyDocumentsController::class, 'traineeDocuments'])->name('academy.trainee.documents');
    // Ver/descarregar documentos como formando (as rotas gerais estão atrás de
    // middleware de papéis de gestão; o controlo de acesso por documento é
    // feito no controller)
    Route::get('/meus-documentos/{id}/ver', [AcademyDocumentsController::class, 'view'])->where('id', '[0-9]+')->name('academy.trainee.documents.view');
    Route::get('/meus-documentos/{id}/descarregar', [AcademyDocumentsController::class, 'download'])->where('id', '[0-9]+')->name('academy.trainee.documents.download');
    Route::get('/meu-progresso', [AcademyTraineesController::class, 'myProgress'])->name('academy.trainee.progress');
    Route::get('/meus-quizzes', [AcademyQuizzesController::class, 'traineeQuizzes'])->name('academy.trainee.quizzes');

    // LF-100170 — o meu contrato de consultor: devolução assinada + BI/CC. Ver
    // a página e os ficheiros está no grupo abaixo (LF-1161); entregar é só do formando.
    Route::post('/contrato/submeter', [AcademyConsultantContractController::class, 'submit'])->name('academy.trainee.contract.submit');
    // LF-1509 — confirmar/completar os dados da minuta antes de a descarregar.
    Route::post('/contrato/confirmar-dados', [AcademyConsultantContractController::class, 'confirmData'])->name('academy.trainee.contract.confirm');

    // Área do Formando — "A Minha Formação" (XD): player sem avanço + sidebar
    // "Conteúdo da Formação | Mida" + separadores Vista Geral / Perguntas e
    // Respostas / Observações / Feedbacks. Página única da formação (a antiga
    // "Os Meus Módulos" foi absorvida por esta).
    Route::get('/formacao/{videoId?}', [AcademyTraineeModulesController::class, 'show'])->where('videoId', '[0-9]+')->name('academy.trainee.formacao');
    // Redireciona o URL antigo (bookmarks) e mantém o nome de rota vivo.
    Route::get('/meus-modulos', fn () => redirect()->route('academy.trainee.formacao'))->name('academy.trainee.modules');
    // Heartbeat de progresso do player (no-skip validado no servidor — LF-271).
    // throttle (defesa em profundidade): o player faz ~1 beat/4s; 40/min dá folga
    // ao uso honesto e limita o "walk" forjado de reportes (BLOCKER 2).
    Route::post('/meus-modulos/videos/{videoId}/progresso', [AcademyTraineeModulesController::class, 'progress'])->where('videoId', '[0-9]+')->middleware('throttle:academy-video-progress')->name('academy.trainee.modules.video-progress');
    Route::post('/meus-modulos/videos/{videoId}/concluir', [AcademyTraineeModulesController::class, 'complete'])->where('videoId', '[0-9]+')->name('academy.trainee.modules.video-complete');

    // Q&A / Observações / Feedback por vídeo (Área do Formando, LF-100057)
    Route::post('/formacao/videos/{videoId}/perguntas', [AcademyTraineeFormacaoController::class, 'storeQuestion'])->where('videoId', '[0-9]+')->name('academy.trainee.formacao.question');
    Route::post('/formacao/videos/{videoId}/observacao', [AcademyTraineeFormacaoController::class, 'saveNote'])->where('videoId', '[0-9]+')->name('academy.trainee.formacao.note');
    Route::post('/formacao/videos/{videoId}/feedback', [AcademyTraineeFormacaoController::class, 'saveFeedback'])->where('videoId', '[0-9]+')->name('academy.trainee.formacao.feedback');
    
    // Quiz Attempts
    Route::post('/quizzes/{quizId}/iniciar', [AcademyQuizAttemptsController::class, 'start'])->name('academy.trainee.quizzes.start');
    // GET page to actually answer an in-progress attempt. start() redirects here so the
    // browser URL is GET-able (refreshing the answering page no longer 405s on the POST route).
    Route::get('/tentativas/{attemptId}/responder', [AcademyQuizAttemptsController::class, 'take'])->name('academy.trainee.quiz-attempts.take');
    Route::post('/tentativas/{attemptId}/submeter', [AcademyQuizAttemptsController::class, 'submit'])->name('academy.trainee.quiz-attempts.submit');
    Route::get('/tentativas/{attemptId}', [AcademyQuizAttemptsController::class, 'show'])->name('academy.trainee.quiz-attempts.show');
});
