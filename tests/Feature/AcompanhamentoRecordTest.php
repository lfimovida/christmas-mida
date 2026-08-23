<?php

namespace Tests\Feature;

use App\Models\PostTrainingFormSubmission;
use App\Models\PostTrainingQuestionSetVersion;
use App\Models\User;
use Database\Seeders\AcompanhamentoQuestionSetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-262 — Formulário de Acompanhamento de 30 dias reworked to the Adobe XD.
 *
 * The Diretor(a) de Academia records the call: step 1 gates on "Atendeu?"
 * (SIM -> full questionnaire, screen 05; NÃO -> closed record, screen 09).
 */
class AcompanhamentoRecordTest extends TestCase
{
    use RefreshDatabase;

    private User $director;
    private User $consultant;
    private PostTrainingQuestionSetVersion $version;

    protected function setUp(): void
    {
        parent::setUp();

        // Root-template renders (plain GET) don't need real built assets here.
        $this->withoutVite();

        foreach (['AcademyDirector', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'CEO', 'SuperAdmin'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->director = User::factory()->create();
        $this->director->assignRole('AcademyDirector');

        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');

        (new AcompanhamentoQuestionSetSeeder())->run();
        $this->version = PostTrainingQuestionSetVersion::where('is_active', true)->firstOrFail();
    }

    public function test_record_create_page_renders_for_academy_director(): void
    {
        $this->actingAs($this->director)
            ->get(route('post-training-followup.record.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('PostTrainingFollowup/RecordForm')
                ->has('questionSet.active_version.questions', count(AcompanhamentoQuestionSetSeeder::QUESTIONS))
                ->has('users')
            );
    }

    public function test_director_records_acompanhamento_when_atendeu_sim(): void
    {
        $answers = $this->version->questions->map(fn ($q) => [
            'question_id' => $q->id,
            'answer_text' => 'Resposta para ' . $q->id,
        ])->all();

        $response = $this->actingAs($this->director)
            ->post(route('post-training-followup.record.store'), [
                'user_id' => $this->consultant->id,
                'question_set_version_id' => $this->version->id,
                'atendeu' => 1,
                'observacoes' => 'Correu bem.',
                'consultor_nome' => $this->consultant->name,
                'answers' => $answers,
            ]);

        $response->assertRedirect(route('post-training-followup.index', ['tab' => 'submissions']));
        $response->assertSessionHasNoErrors();

        $submission = PostTrainingFormSubmission::first();
        $this->assertNotNull($submission);
        $this->assertTrue((bool) $submission->atendeu);
        $this->assertEquals($this->director->id, $submission->filled_by);
        $this->assertEquals($this->consultant->id, $submission->user_id);
        $this->assertEquals('reviewed', $submission->status);
        $this->assertEquals('Correu bem.', $submission->observacoes);
        $this->assertCount(count($answers), $submission->answers);
    }

    public function test_director_records_acompanhamento_when_atendeu_nao_without_answers(): void
    {
        $response = $this->actingAs($this->director)
            ->post(route('post-training-followup.record.store'), [
                'user_id' => $this->consultant->id,
                'question_set_version_id' => $this->version->id,
                'atendeu' => 0,
                'observacoes' => 'Não atendeu a chamada.',
            ]);

        $response->assertRedirect(route('post-training-followup.index', ['tab' => 'submissions']));
        $response->assertSessionHasNoErrors();

        $submission = PostTrainingFormSubmission::first();
        $this->assertNotNull($submission);
        $this->assertFalse((bool) $submission->atendeu);
        $this->assertCount(0, $submission->answers);
    }

    public function test_atendeu_sim_requires_the_questionnaire(): void
    {
        $response = $this->actingAs($this->director)
            ->from(route('post-training-followup.record.create'))
            ->post(route('post-training-followup.record.store'), [
                'user_id' => $this->consultant->id,
                'question_set_version_id' => $this->version->id,
                'atendeu' => 1,
                'observacoes' => 'Atendeu mas sem respostas.',
                'answers' => [],
            ]);

        $response->assertSessionHasErrors('answers');
        $this->assertEquals(0, PostTrainingFormSubmission::count());
    }

    public function test_non_admin_cannot_record_acompanhamento(): void
    {
        $teamDirector = User::factory()->create();
        $teamDirector->assignRole('TeamDirector');

        // TeamDirector passes the route middleware (viewer) but is blocked by
        // the controller's admin-only guard.
        $this->actingAs($teamDirector)
            ->post(route('post-training-followup.record.store'), [
                'user_id' => $this->consultant->id,
                'question_set_version_id' => $this->version->id,
                'atendeu' => 0,
                'observacoes' => 'x',
            ])
            ->assertForbidden();

        $this->assertEquals(0, PostTrainingFormSubmission::count());
    }
}
