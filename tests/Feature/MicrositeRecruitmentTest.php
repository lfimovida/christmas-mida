<?php

namespace Tests\Feature;

use App\Http\Controllers\MicrositeRecruitmentController;
use App\Http\Controllers\RecrutamentoController;
use App\Models\AcademyCandidate;
use App\Models\Document;
use App\Models\User;
use App\Notifications\MicrositeRecruitmentSubmittedNotification;
use App\Notifications\RecruitmentFormSubmittedNotification;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1138 — «Junta-te à minha equipa» no microsite dos diretores.
 *
 * Só o microsite de quem recruta (AcademyCandidatePolicy::DIRECTOR_TIER) tem a
 * secção e aceita candidaturas; a candidatura é o formulário público de
 * recrutamento (mesmos campos, CV cifrado, limites, honeypot) e fica no funil
 * em nome do diretor dono da página, que é avisado por email. Os outros
 * diretores não a veem (IDOR).
 */
class MicrositeRecruitmentTest extends TestCase
{
    use RefreshDatabase;

    private const PDF_BYTES = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();

        // A candidatura valida o email com `dns`, como /recrutamento.
        if (! checkdnsrr('gmail.com', 'MX')) {
            $this->markTestSkipped('the application form validates email with `dns`, and DNS is not resolving here.');
        }

        foreach ([
            'CEO', 'SuperAdmin', 'AcademyDirector', 'TeamDirector', 'JuniorDistrictDirector',
            'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator',
            'OperationsDirector', 'AdministrativeCoordinator', 'Consultant', 'Trainee', 'Inactive',
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->seed(EmailNotificationTypesSeeder::class);

        Storage::fake('private');
        Storage::fake('public');

        config([
            'academy.recruitment_form_per_ip_per_hour' => 1000,
            'academy.recruitment_form_per_email_per_day' => 1000,
        ]);
    }

    private function makeAgent(string $role, string $name = 'Rita Diretora'): User
    {
        $agent = User::factory()->create(['name' => $name]);
        $agent->assignRole($role);
        $agent->microsite_slug = User::generateUniqueMicrositeSlug($agent->name, $agent->id);
        $agent->save();

        return $agent->fresh();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'nomeCompleto' => 'Ana Candidata',
            'email' => 'ana.candidata@gmail.com',
            'contacto' => '+351912345678',
            'localidade' => 'Viseu',
            'curriculo' => UploadedFile::fake()->createWithContent('CV Ana.pdf', self::PDF_BYTES),
            'rgpd' => true,
        ], $overrides);
    }

    private function apply(User $agent, array $overrides = [])
    {
        return $this->post(route('microsite.recruitment.store', $agent->microsite_slug), $this->payload($overrides));
    }

    // ---- A secção na página -------------------------------------------------

    public static function recruitingRoles(): array
    {
        return [
            'DE' => ['TeamDirector'],
            'DDJ' => ['JuniorDistrictDirector'],
            'Coordenador' => ['Coordinator'],
            'Coordenador Nacional' => ['NationalCoordinator'],
            'Coordenador Norte' => ['NorthCoordinator'],
            'Coordenador Sul' => ['SouthCoordinator'],
        ];
    }

    #[DataProvider('recruitingRoles')]
    public function test_a_directors_microsite_shows_the_recruitment_section(string $role): void
    {
        $director = $this->makeAgent($role);

        $this->get(route('microsite.show', $director->microsite_slug))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Public/Microsite')
                ->where('recruitment.cvMaxMb', intdiv(RecrutamentoController::CV_MAX_KB, 1024))
                ->has('recruitment.cvRetentionDays'));
    }

    public static function nonRecruitingRoles(): array
    {
        return [
            'Consultor' => ['Consultant'],
            'CEO' => ['CEO'],
        ];
    }

    #[DataProvider('nonRecruitingRoles')]
    public function test_a_non_director_microsite_has_no_recruitment_section_and_refuses_applications(string $role): void
    {
        Notification::fake();
        $agent = $this->makeAgent($role, 'Carlos Consultor');

        $this->get(route('microsite.show', $agent->microsite_slug))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('recruitment', null));

        $this->apply($agent)->assertNotFound();

        $this->assertSame(0, AcademyCandidate::count());
        $this->assertSame(0, Document::count());
        Notification::assertNothingSent();
    }

    public function test_unknown_or_inactive_slug_refuses_applications(): void
    {
        $this->post(route('microsite.recruitment.store', 'ninguem'), $this->payload())->assertNotFound();

        $director = $this->makeAgent('TeamDirector');
        $director->syncRoles(['Inactive']);
        $this->apply($director)->assertNotFound();

        $this->assertSame(0, AcademyCandidate::count());
    }

    // ---- A candidatura ------------------------------------------------------

    public function test_application_enters_the_funnel_owned_by_the_director_with_its_cv(): void
    {
        Notification::fake();
        $director = $this->makeAgent('TeamDirector');

        $this->apply($director)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('microsite.show', $director->microsite_slug))
            ->assertSessionHas(MicrositeRecruitmentController::SUCCESS_SESSION_KEY);

        $candidate = AcademyCandidate::sole();
        $this->assertSame($director->id, (int) $candidate->owner_id);
        $this->assertSame($director->id, (int) $candidate->referrer_id);
        $this->assertSame('pending', $candidate->status);
        $this->assertSame('novo', $candidate->recruitment_stage);
        $this->assertSame('Consultor', $candidate->cargo_pretendido);
        $this->assertSame('Viseu', $candidate->localidade);

        $cv = Document::where('candidate_id', $candidate->id)
            ->where('document_type', RecrutamentoController::CV_DOCUMENT_TYPE)
            ->sole();
        $this->assertTrue((bool) $cv->encrypted);
        $this->assertFalse((bool) $cv->is_public);
        Storage::disk('private')->assertExists($cv->path);

        // O diretor é avisado; a Academia continua a receber o aviso de sempre.
        Notification::assertSentTo($director, MicrositeRecruitmentSubmittedNotification::class);
        Notification::assertNotSentTo($director, RecruitmentFormSubmittedNotification::class);
    }

    public function test_the_director_email_renders_with_the_candidate_link_and_never_the_cv(): void
    {
        $director = $this->makeAgent('TeamDirector');
        $candidate = AcademyCandidate::create([
            'nome_completo' => 'Ana Candidata',
            'email' => 'ana.candidata@gmail.com',
            'contacto' => '+351912345678',
            'status' => 'pending',
            'owner_id' => $director->id,
        ]);

        $html = (string) (new MicrositeRecruitmentSubmittedNotification([
            'nomeCompleto' => 'Ana Candidata',
            'email' => 'ana.candidata@gmail.com',
            'localidade' => 'Viseu',
            'curriculo_recebido' => true,
            'director_name' => $director->name,
            'candidate_url' => route('academy.candidates.show', $candidate->id),
        ], $candidate))->toMail($director)->render();

        $this->assertStringContainsString('Ana Candidata', $html);
        $this->assertStringContainsString(route('academy.candidates.show', $candidate->id), $html);
        $this->assertStringContainsString('disponível na ficha do candidato', $html);
    }

    public function test_the_success_message_is_shown_on_the_microsite(): void
    {
        $director = $this->makeAgent('TeamDirector');

        $this->apply($director);

        $this->get(route('microsite.show', $director->microsite_slug))
            ->assertInertia(fn ($page) => $page->where(
                'recruitment.success',
                'Obrigado! A sua candidatura foi enviada. Entrarei em contacto consigo brevemente.'
            ));
    }

    public function test_academy_director_is_still_notified_and_never_twice(): void
    {
        Notification::fake();
        $academy = User::factory()->create();
        $academy->assignRole('AcademyDirector');
        $director = $this->makeAgent('TeamDirector');

        $this->apply($director)->assertSessionHasNoErrors();

        Notification::assertSentTo($academy, RecruitmentFormSubmittedNotification::class);
        Notification::assertNotSentTo($academy, MicrositeRecruitmentSubmittedNotification::class);
    }

    public function test_the_director_notification_obeys_the_email_settings_switch(): void
    {
        Notification::fake();
        \App\Models\EmailNotificationType::where('key', 'microsite_recruitment_submitted')
            ->first()->setting->update(['is_enabled' => false]);
        $director = $this->makeAgent('TeamDirector');

        $this->apply($director)->assertSessionHasNoErrors();

        $this->assertSame(1, AcademyCandidate::count());
        Notification::assertNotSentTo($director, MicrositeRecruitmentSubmittedNotification::class);
    }

    public function test_the_owner_comes_from_the_slug_never_from_the_request(): void
    {
        $director = $this->makeAgent('TeamDirector');
        $other = $this->makeAgent('TeamDirector', 'Outro Diretor');

        $this->apply($director, [
            'owner_id' => $other->id,
            'referrer_id' => $other->id,
            'status' => 'registered',
            'cargo_pretendido' => 'Diretor de Equipa',
        ])->assertSessionHasNoErrors();

        $candidate = AcademyCandidate::sole();
        $this->assertSame($director->id, (int) $candidate->owner_id);
        $this->assertSame($director->id, (int) $candidate->referrer_id);
        $this->assertSame('pending', $candidate->status);
        $this->assertSame('Consultor', $candidate->cargo_pretendido);
    }

    public function test_rgpd_consent_is_checked_on_the_server(): void
    {
        $director = $this->makeAgent('TeamDirector');

        $this->apply($director, ['rgpd' => false])->assertSessionHasErrors('rgpd');
        $this->apply($director, ['rgpd' => null])->assertSessionHasErrors('rgpd');

        $this->assertSame(0, AcademyCandidate::count());
        $this->assertSame(0, Document::count());
    }

    public function test_fields_are_those_of_the_public_form(): void
    {
        $director = $this->makeAgent('TeamDirector');

        $this->apply($director, [
            'localidade' => '',
            'curriculo' => null,
            'contacto' => '123',
            'email' => 'nao-e-um-email',
        ])->assertSessionHasErrors(['localidade', 'curriculo', 'contacto', 'email']);

        $this->apply($director, [
            'curriculo' => UploadedFile::fake()->createWithContent('cv.pdf', '<html><script>alert(1)</script></html>'),
        ])->assertSessionHasErrors('curriculo');

        $this->assertSame(0, AcademyCandidate::count());
    }

    public function test_honeypot_answers_like_a_success_and_stores_nothing(): void
    {
        Notification::fake();
        $director = $this->makeAgent('TeamDirector');

        $this->apply($director, ['website' => 'http://spam.example'])
            ->assertRedirect(route('microsite.show', $director->microsite_slug))
            ->assertSessionHasNoErrors();

        $this->apply($director, ['website' => ['x']])
            ->assertRedirect(route('microsite.show', $director->microsite_slug));

        $this->assertSame(0, AcademyCandidate::count());
        $this->assertSame(0, Document::count());
        Notification::assertNothingSent();
    }

    public function test_the_per_ip_limit_of_the_public_form_applies(): void
    {
        config(['academy.recruitment_form_per_ip_per_hour' => 1]);
        $director = $this->makeAgent('TeamDirector');

        $this->apply($director)->assertSessionHasNoErrors();
        $this->apply($director, ['email' => 'outra.pessoa@gmail.com'])->assertSessionHasErrors('email');

        $this->assertSame(1, AcademyCandidate::count());
    }

    public function test_the_per_email_limit_is_shared_with_the_public_form(): void
    {
        config(['academy.recruitment_form_per_email_per_day' => 1]);
        $director = $this->makeAgent('TeamDirector');

        $this->post(route('recrutamento.store'), $this->payload())->assertSessionHasNoErrors();
        $this->apply($director)->assertSessionHasErrors('email');

        $this->assertSame(1, AcademyCandidate::count());
        $this->assertNull(AcademyCandidate::sole()->owner_id);
    }

    public function test_the_public_recruitment_form_keeps_landing_with_the_academy(): void
    {
        $this->post(route('recrutamento.store'), $this->payload(['rgpd' => null]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('recrutamento'));

        $candidate = AcademyCandidate::sole();
        $this->assertNull($candidate->owner_id);
        $this->assertNull($candidate->referrer_id);
    }

    // ---- IDOR: cada diretor vê as candidaturas do SEU microsite --------------

    public function test_another_director_cannot_see_the_application(): void
    {
        $director = $this->makeAgent('TeamDirector');
        $other = $this->makeAgent('TeamDirector', 'Outro Diretor');

        $this->apply($director)->assertSessionHasNoErrors();
        $candidate = AcademyCandidate::sole();
        $cv = Document::where('candidate_id', $candidate->id)->sole();

        $this->actingAs($director)
            ->get(route('academy.candidates.show', $candidate->id))
            ->assertOk();

        $this->actingAs($other)
            ->get(route('academy.candidates.show', $candidate->id))
            ->assertForbidden();

        $this->actingAs($other)
            ->get(route('academy.candidates.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('candidates.data', []));

        $this->assertFalse($other->can('viewDocuments', $candidate));
        $this->assertFalse($other->can('update', $candidate));
        $this->assertTrue($director->can('viewDocuments', $candidate));

        $this->actingAs($other)
            ->get(route('documents.download', $cv->id))
            ->assertForbidden();
    }

    public function test_the_directors_own_listing_shows_the_application(): void
    {
        $director = $this->makeAgent('TeamDirector');
        $this->apply($director)->assertSessionHasNoErrors();

        $this->actingAs($director)
            ->get(route('academy.candidates.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('candidates.data', 1)
                ->where('candidates.data.0.id', AcademyCandidate::sole()->id));
    }
}
