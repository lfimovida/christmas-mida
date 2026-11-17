<?php

namespace Tests\Feature\Mida;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyConsultantContract;
use App\Models\AcademyModule;
use App\Models\AcademyModuleVideo;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAssignment;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademyQuizQuestion;
use App\Models\AcademyQuizQuestionOption;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\AcademyVideoQuestion;
use App\Models\Document;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-101025 — Mida reads the trainee's own Academy pages: «Os Meus Documentos»
 * (the list the page action renders, never another candidate's dossier nor a
 * path on disk), «Os Meus Testes» (open and taken, never the questions or the
 * right answers) and «O meu contrato» (state and next step).
 */
class MidaAcademyTraineeReadsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private AcademyTrainee $trainee;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['Trainee', 'Consultant', 'CEO', 'Trainer', 'AcademyDirector', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        [$this->user, $this->trainee] = $this->makeTrainee('Joaquim Formando');
    }

    /** @return array{0: User, 1: AcademyTrainee} */
    private function makeTrainee(string $name, string $role = 'Trainee', string $status = 'in_training'): array
    {
        $user = User::factory()->create(['name' => $name, 'email_verified_at' => now()]);
        $user->assignRole($role);
        $candidate = AcademyCandidate::create(['nome_completo' => $name, 'email' => $user->email, 'contacto' => '910000000', 'cargo_pretendido' => 'Consultor']);
        $trainee = AcademyTrainee::create(['candidate_id' => $candidate->id, 'user_id' => $user->id,
            'registration_date' => now()->toDateString(), 'status' => $status]);

        return [$user, $trainee];
    }

    private function runTool(string $tool, User $user, array $args = []): array
    {
        $this->actingAs($user);
        $result = app(MidaToolRegistry::class)->execute($tool, $args, $user);

        return [$result['ok'], json_decode($result['content'], true), $result['content']];
    }

    private function document(string $name, ?int $candidateId, ?string $role, string $url = ''): Document
    {
        return Document::create(['name' => $name, 'path' => 'academy/'.uniqid().'.pdf', 'size' => 10, 'url' => $url,
            'academy_specific' => true, 'assigned_role' => $role, 'candidate_id' => $candidateId, 'category' => 'Manuais']);
    }

    public function test_documents_are_the_pages_list_without_paths_or_other_dossiers(): void
    {
        $library = $this->document('Manual do Formando', null, 'Trainee');
        $this->document('Guia externo', null, 'Trainee', 'https://example.test/guia');
        [, $other] = $this->makeTrainee('Maria Candidata');
        $this->document('CC da Maria', $other->candidate_id, null);

        [$ok, $data, $raw] = $this->runTool('list_my_academy_documents', $this->user);

        $this->assertTrue($ok, $raw);
        $names = collect($data['documentos'])->pluck('documento')->sort()->values()->all();
        $this->assertSame(['Guia externo', 'Manual do Formando'], $names);
        $this->assertStringNotContainsString('CC da Maria', $raw);
        $this->assertStringNotContainsString('academy/', $raw, 'no path on disk');
        $manual = collect($data['documentos'])->firstWhere('documento', 'Manual do Formando');
        $this->assertSame(route('academy.trainee.documents.view', ['id' => $library->id]), $manual['abrir']);
        $this->assertSame('https://example.test/guia', collect($data['documentos'])->firstWhere('documento', 'Guia externo')['abrir']);
    }

    public function test_quizzes_list_open_and_taken_but_never_questions_or_answers(): void
    {
        $module = AcademyModule::create(['nome' => 'Módulo 1', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);
        $open = AcademyQuiz::create(['module_id' => $module->id, 'titulo' => 'Teste aberto', 'pontuacao_maxima' => 20, 'is_active' => true]);
        $done = AcademyQuiz::create(['module_id' => $module->id, 'titulo' => 'Teste feito', 'pontuacao_maxima' => 10, 'is_active' => true]);
        $question = AcademyQuizQuestion::create(['quiz_id' => $open->id, 'pergunta' => 'Pergunta secreta?', 'tipo' => 'multiple_choice', 'ordem' => 0, 'pontuacao' => 20]);
        AcademyQuizQuestionOption::create(['question_id' => $question->id, 'opcao' => 'Resposta certa', 'is_correct' => true, 'ordem' => 0]);
        AcademyQuizAssignment::create(['quiz_id' => $open->id, 'trainee_id' => $this->trainee->id, 'available_until' => now()->addWeek()->toDateString()]);
        AcademyQuizAttempt::create(['quiz_id' => $done->id, 'trainee_id' => $this->trainee->id, 'started_at' => now()->subHour(),
            'completed_at' => now(), 'score' => 8.5, 'status' => 'graded']);
        [, $other] = $this->makeTrainee('Outro Formando');
        $hidden = AcademyQuiz::create(['module_id' => $module->id, 'titulo' => 'Teste de outro', 'pontuacao_maxima' => 10, 'is_active' => true]);
        AcademyQuizAssignment::create(['quiz_id' => $hidden->id, 'trainee_id' => $other->id]);

        [$ok, $data, $raw] = $this->runTool('list_my_quizzes', $this->user);

        $this->assertTrue($ok, $raw);
        $this->assertSame(['Teste aberto'], collect($data['disponíveis'])->pluck('teste')->all());
        $this->assertSame('Módulo 1', $data['disponíveis'][0]['módulo']);
        $this->assertSame('Teste feito', $data['realizados'][0]['teste']);
        $this->assertSame(8.5, $data['realizados'][0]['nota']);
        $this->assertSame('corrigido', $data['realizados'][0]['estado']);
        $this->assertStringNotContainsString('Pergunta secreta', $raw);
        $this->assertStringNotContainsString('Resposta certa', $raw);
        $this->assertStringNotContainsString('Teste de outro', $raw);
    }

    public function test_the_trainee_pages_are_refused_to_other_profiles(): void
    {
        $ceo = User::factory()->create(['email_verified_at' => now()]);
        $ceo->assignRole('CEO');
        foreach (['list_my_academy_documents', 'list_my_quizzes', 'get_my_consultant_contract'] as $tool) {
            [$ok] = $this->runTool($tool, $ceo);
            $this->assertFalse($ok, $tool);
        }
    }

    public function test_contract_state_and_next_step_for_the_trainee(): void
    {
        [$ok, $data, $raw] = $this->runTool('get_my_consultant_contract', $this->user);
        $this->assertTrue($ok, $raw);
        $this->assertSame('ainda sem contrato', $data['estado']);

        AcademyConsultantContract::create(['trainee_id' => $this->trainee->id, 'status' => AcademyConsultantContract::STATUS_REJECTED,
            'contract_path' => 'contracts/x.pdf', 'generated_at' => now()->subDays(3), 'submitted_at' => now()->subDays(2),
            'rejected_at' => now()->subDay(), 'rejection_reason' => 'Falta a assinatura na página 2.']);

        [$ok, $data, $raw] = $this->runTool('get_my_consultant_contract', $this->user);
        $this->assertTrue($ok, $raw);
        $this->assertSame('devolvido para corrigir', $data['estado']);
        $this->assertSame('Falta a assinatura na página 2.', $data['motivo_da_devolução']);
        $this->assertStringContainsString('voltar a entregar', $data['passo_seguinte']);
        $this->assertStringNotContainsString('contracts/', $raw, 'no path on disk');
    }

    public function test_a_converted_consultant_reads_the_contract_only_read_only(): void
    {
        [$converted, $was] = $this->makeTrainee('Ana Convertida', 'Consultant', 'completed');
        AcademyConsultantContract::create(['trainee_id' => $was->id, 'status' => AcademyConsultantContract::STATUS_VALIDATED,
            'signed_contract_path' => 'contracts/signed.pdf', 'submitted_at' => now()->subDays(5), 'validated_at' => now()->subDays(4)]);
        [$plain] = $this->makeTrainee('Rui Consultor', 'Consultant', 'in_training');
        // The contract's model events rewrite users.academy_contract_id (the menu's rule): reload.
        $converted->refresh();
        $this->assertTrue(\App\Support\ConsultantContractAccess::allows($converted), 'fixture: the menu offers the contract page');

        [$ok, $data, $raw] = $this->runTool('get_my_consultant_contract', $converted);
        $this->assertTrue($ok, $raw);
        $this->assertSame('validado', $data['estado']);
        $this->assertTrue($data['só_leitura']);
        $this->assertArrayNotHasKey('passo_seguinte', $data);

        [$ok] = $this->runTool('get_my_consultant_contract', $plain);
        $this->assertFalse($ok, 'a consultant who was never converted has no contract page');
    }

    public function test_the_trainer_dashboard_gives_the_pages_counts_and_active_classes(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole('Trainer');
        $trainer = AcademyTrainer::updateOrCreate(['user_id' => $user->id], ['is_active' => true]);
        $class = AcademyClass::create(['nome' => 'Turma Novembro', 'tipo' => 'consultor', 'formador_id' => $trainer->id, 'status' => 'in_progress', 'start_date' => now()->subWeek()->toDateString()]);
        AcademyClassEnrollment::create(['class_id' => $class->id, 'trainee_id' => $this->trainee->id, 'enrollment_date' => now(),
            'attendance_count' => 0, 'absences_count' => 0, 'status' => 'enrolled']);
        AcademyClass::create(['nome' => 'Turma de outro', 'tipo' => 'consultor',
            'formador_id' => AcademyTrainer::updateOrCreate(['user_id' => User::factory()->create()->id], ['is_active' => true])->id, 'status' => 'in_progress']);

        [$ok, $data, $raw] = $this->runTool('get_trainer_dashboard', $user);

        $this->assertTrue($ok, $raw);
        $this->assertSame(1, $data['turmas']);
        $this->assertSame(1, $data['turmas_a_decorrer']);
        $this->assertSame(1, $data['formandos']);
        $this->assertSame('Turma Novembro', $data['turmas_ativas'][0]['turma']);
        $this->assertSame(1, $data['turmas_ativas'][0]['inscritos']);
        $this->assertStringNotContainsString('Turma de outro', $raw);

        [$ok] = $this->runTool('get_trainer_dashboard', $this->user);
        $this->assertFalse($ok, 'a trainee has no trainer page');
    }

    public function test_video_questions_list_unanswered_first_as_the_page(): void
    {
        $user = User::factory()->create(['name' => 'Formador Rui', 'email_verified_at' => now()]);
        $user->assignRole('Trainer');
        $module = AcademyModule::create(['nome' => 'Módulo 1', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);
        $video = AcademyModuleVideo::create(['module_id' => $module->id, 'titulo' => 'Vídeo IRS', 'ordem' => 1, 'path' => 'synthetic/v.mp4', 'original_name' => 'v.mp4']);
        $answered = AcademyVideoQuestion::create(['video_id' => $video->id, 'user_id' => $this->user->id, 'body' => 'Pergunta respondida?']);
        AcademyVideoQuestion::create(['video_id' => $video->id, 'user_id' => $user->id, 'parent_id' => $answered->id, 'body' => 'Sim, assim.']);
        AcademyVideoQuestion::create(['video_id' => $video->id, 'user_id' => $this->user->id, 'body' => 'Pergunta em aberto?']);

        [$ok, $data, $raw] = $this->runTool('list_video_questions', $user);
        $this->assertTrue($ok, $raw);
        $this->assertSame(1, $data['sem_resposta']);
        $this->assertSame(2, $data['total']);
        $this->assertSame('Pergunta em aberto?', $data['perguntas'][0]['pergunta'], 'unanswered first');
        $this->assertSame('Joaquim Formando', $data['perguntas'][0]['formando']);
        $this->assertSame('Vídeo IRS', $data['perguntas'][0]['vídeo']);
        $this->assertSame('Sim, assim.', $data['perguntas'][1]['respostas'][0]['resposta']);
        $this->assertStringContainsString('Formador', $data['perguntas'][1]['respostas'][0]['por']);

        [$ok, $data] = $this->runTool('list_video_questions', $user, ['unanswered_only' => true]);
        $this->assertTrue($ok);
        $this->assertSame(['Pergunta em aberto?'], collect($data['perguntas'])->pluck('pergunta')->all());

        [$ok] = $this->runTool('list_video_questions', $this->user);
        $this->assertFalse($ok, 'a trainee does not read the trainers page');
    }

    public function test_the_management_pages_overview_classes_and_trainees(): void
    {
        $director = User::factory()->create(['email_verified_at' => now()]);
        $director->assignRole('AcademyDirector');
        $trainerUser = User::factory()->create(['name' => 'Formadora Ana']);
        $trainerUser->assignRole('Trainer');
        $trainer = AcademyTrainer::updateOrCreate(['user_id' => $trainerUser->id], ['is_active' => true]);
        AcademyClass::create(['nome' => 'Turma Novembro', 'tipo' => 'consultor', 'formador_id' => $trainer->id, 'status' => 'in_progress', 'start_date' => now()->subWeek()->toDateString()]);
        AcademyClass::create(['nome' => 'Turma Antiga', 'tipo' => 'consultor', 'formador_id' => $trainer->id, 'status' => 'completed', 'start_date' => now()->subYear()->toDateString()]);
        [, $done] = $this->makeTrainee('Rita Concluída', 'Trainee', 'completed');

        [$ok, $data, $raw] = $this->runTool('get_academy_overview', $director);
        $this->assertTrue($ok, $raw);
        $this->assertSame(2, $data['formandos']['total']);
        $this->assertSame(1, $data['formandos']['concluídos']);
        $this->assertSame(1, $data['turmas']['a_decorrer']);
        $this->assertSame(['Turma Novembro'], collect($data['turmas_ativas'])->pluck('turma')->all());
        $this->assertSame('Formadora Ana', $data['turmas_ativas'][0]['formador']);

        [$ok, $data, $raw] = $this->runTool('list_academy_classes', $director, ['status' => 'completed']);
        $this->assertTrue($ok, $raw);
        $this->assertSame(['Turma Antiga'], collect($data['turmas'])->pluck('turma')->all(), 'the page filter applies');
        [$ok, $data] = $this->runTool('list_academy_classes', $director, ['status' => 'inventado']);
        $this->assertFalse($ok);

        [$ok, $data, $raw] = $this->runTool('list_academy_trainees', $director, ['status' => 'completed']);
        $this->assertTrue($ok, $raw);
        $this->assertSame(['Rita Concluída'], collect($data['formandos'])->pluck('formando')->all());
        $this->assertStringNotContainsString('@', $raw, 'name, state and date only: no email');
        [$ok, $data] = $this->runTool('list_academy_trainees', $director, ['search' => 'Joaquim']);
        $this->assertSame(['Joaquim Formando'], collect($data['formandos'])->pluck('formando')->all());

        $outsider = User::factory()->create(['email_verified_at' => now()]);
        $outsider->assignRole('CreditManager');
        foreach (['get_academy_overview', 'list_academy_classes', 'list_academy_trainees'] as $tool) {
            [$ok] = $this->runTool($tool, $outsider);
            $this->assertFalse($ok, "CreditManager {$tool}");
        }
    }
}
