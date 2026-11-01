<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyTrainee;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use App\Support\MidaAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1511 — o formando fala com a Mida durante a formação (módulos e vídeos).
 *
 * Antes: o separador «Mida» de /academia/formacao seguia `midaEnabled`, e o
 * papel Trainee — o único que abre esse ecrã — não está na audiência por
 * omissão de «Quem vê a Mida»; o formando lia «A Mida não está disponível».
 *
 * Agora: a Área do Formando abre-lhe o painel e a API da conversa
 * (MidaAccess::academyForUser / chatForUser), sem lhe dar o widget, o resumo
 * do dia, o avatar nem a voz, e sem ressuscitar uma Mida desligada. O que ela
 * lhe mostra segue o papel (sem processos).
 */
class MidaAcademyTraineeAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        foreach (['CEO', 'SuperAdmin', 'MarketingDirector', '3D Designer', 'Consultant', 'Trainee'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        config()->set('services.mida.enabled', true);
        $this->seedVisible(MidaAccess::DEFAULT_ROLES);
    }

    private function seedVisible(array $roles): void
    {
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], [
            'value' => json_encode($roles),
            'type' => 'json',
        ]);
    }

    private function trainee(bool $withRecord = true): User
    {
        $user = User::factory()->create();
        $user->assignRole('Trainee');

        if ($withRecord) {
            $candidate = AcademyCandidate::create([
                'nome_completo' => $user->name,
                'email' => $user->email,
                'contacto' => '910000000',
                'status' => 'registered',
            ]);
            AcademyTrainee::create([
                'candidate_id' => $candidate->id,
                'user_id' => $user->id,
                'status' => 'registered',
                'registration_date' => now()->toDateString(),
            ]);
        }

        return $user;
    }

    public function test_the_default_audience_does_not_include_the_trainee(): void
    {
        // A premissa medida: sem esta porta ninguém vê a Mida neste ecrã.
        $this->assertNotContains('Trainee', MidaAccess::DEFAULT_ROLES);
        $this->assertFalse(MidaAccess::forUser($this->trainee()));
    }

    public function test_the_training_screen_opens_the_mida_tab_to_the_trainee(): void
    {
        $this->actingAs($this->trainee())
            ->get(route('academy.trainee.formacao'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Academy/Trainee/Formacao')
                ->where('midaAcademy', true)
                // O widget, o avatar e a voz continuam fechados: é um ecrã, não a plataforma.
                ->where('midaEnabled', false)
                ->where('midaAvatar', false)
                ->where('midaVoice', false));
    }

    public function test_the_trainee_can_talk_to_her_through_the_conversation_api(): void
    {
        $trainee = $this->trainee();

        $this->actingAs($trainee)->getJson('/web-api/mida/conversations')->assertOk();
        $this->actingAs($trainee)->postJson('/web-api/mida/conversations')->assertSuccessful();
    }

    public function test_the_daily_digest_and_the_voice_stay_closed_to_the_trainee(): void
    {
        $trainee = $this->trainee();

        $this->actingAs($trainee)->getJson('/web-api/mida/digest')->assertNotFound();
        $this->actingAs($trainee)->postJson('/web-api/mida/speech/token')->assertNotFound();
    }

    public function test_a_trainee_role_without_a_trainee_record_gets_nothing(): void
    {
        // O ecrã responde «Não é formando» a quem não tem ficha: a Mida também.
        $user = $this->trainee(withRecord: false);

        $this->assertFalse(MidaAccess::academyForUser($user));
        $this->actingAs($user)->getJson('/web-api/mida/conversations')->assertNotFound();
    }

    public function test_other_roles_are_not_opened_by_the_academy_door(): void
    {
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $this->assertFalse(MidaAccess::academyForUser($consultant));
        $this->actingAs($consultant)->getJson('/web-api/mida/conversations')->assertNotFound();
    }

    public function test_an_empty_list_switches_her_off_for_the_trainee_too(): void
    {
        $this->seedVisible([]);
        $trainee = $this->trainee();

        $this->assertFalse(MidaAccess::academyForUser($trainee));
        $this->actingAs($trainee)->getJson('/web-api/mida/conversations')->assertNotFound();
        $this->actingAs($trainee)
            ->get(route('academy.trainee.formacao'))
            ->assertInertia(fn ($page) => $page->where('midaAcademy', false));
    }

    public function test_an_unconfigured_environment_beats_the_academy_door(): void
    {
        config()->set('services.mida.enabled', false);
        $trainee = $this->trainee();

        $this->assertFalse(MidaAccess::academyForUser($trainee));
        $this->actingAs($trainee)->getJson('/web-api/mida/conversations')->assertNotFound();
    }

    public function test_what_she_shows_the_trainee_is_what_the_platform_offers_the_trainee(): void
    {
        $names = collect(app(MidaToolRegistry::class)->definitionsForUser($this->trainee()))
            ->map(fn (array $def) => $def['function']['name'] ?? $def['name'] ?? '')
            ->all();

        // O formando não abre /processos nem as listas de leads e apólices.
        foreach (['list_processes', 'get_process', 'create_process', 'add_process_note', 'list_leads', 'list_policies'] as $tool) {
            $this->assertNotContains($tool, $names, "um formando não pode ter a ferramenta {$tool}");
        }
        // E tem o que a Área do Formando lhe dá: o seu progresso e o manual.
        $this->assertContains('get_academy_progress', $names);
        $this->assertContains('search_user_manual', $names);
    }
}
