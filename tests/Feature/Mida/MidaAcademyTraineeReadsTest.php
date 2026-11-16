<?php

namespace Tests\Feature\Mida;

use App\Models\AcademyCandidate;
use App\Models\AcademyConsultantContract;
use App\Models\AcademyModule;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAssignment;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademyQuizQuestion;
use App\Models\AcademyQuizQuestionOption;
use App\Models\AcademyTrainee;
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
        foreach (['Trainee', 'Consultant', 'CEO'] as $role) {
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

    private function runTool(string $tool, User $user): array
    {
        $this->actingAs($user);
        $result = app(MidaToolRegistry::class)->execute($tool, [], $user);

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

        [$ok, $data, $raw] = $this->runTool('get_my_consultant_contract', $converted);
        $this->assertTrue($ok, $raw);
        $this->assertSame('validado', $data['estado']);
        $this->assertTrue($data['só_leitura']);
        $this->assertArrayNotHasKey('passo_seguinte', $data);

        [$ok] = $this->runTool('get_my_consultant_contract', $plain);
        $this->assertFalse($ok, 'a consultant who was never converted has no contract page');
    }
}
