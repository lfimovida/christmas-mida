<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\User;
use App\Support\MidaAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Who gets Mida's avatar and voice.
 *
 * Seeing her is a business setting (`mida_visible_roles`, MidaVisibilityTest).
 * The 3D avatar and the voice (microphone + read-aloud) are CAPABILITIES on top
 * of that, decided per environment in Coolify: MIDA_AVATAR_ROLES and
 * MIDA_VOICE_ROLES, comma-separated Spatie role names. The avatar also defaults
 * to 3D Designer; voice remains CEO,MarketingDirector.
 *
 * The interaction that matters, spelled out: a capability never opens the
 * door. Desde 11/09 (LF-100209) o MarketingDirector está nas duas listas de
 * capacidades E no default de visibilidade, por isso é o único cargo que sai
 * da caixa com tudo — Mida, avatar e voz. O SuperAdmin vê-a por omissão mas,
 * não estando nas listas de capacidades, fica com o chat simples. E um cargo
 * que só esteja nas listas de capacidades (ex.: um Consultant posto no
 * MIDA_AVATAR_ROLES) continua a não ver nada: a capacidade nunca abre a porta.
 */
class MidaCapabilityRolesTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $superAdmin;
    private User $marketing;
    private User $designer;
    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'SuperAdmin', 'MarketingDirector', '3D Designer', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        config()->set('services.mida.enabled', true);
        // What a fresh deploy has: the env unset (Coolify passes it as ""),
        // which config/services.php already turned into the default list.
        config()->set('services.mida.avatar_roles', 'CEO,MarketingDirector,3D Designer');
        config()->set('services.mida.voice_roles', 'CEO,MarketingDirector');
        config()->set('services.mida.speech.key', null);

        $this->seedVisible();

        $this->ceo = $this->userWith('CEO');
        $this->superAdmin = $this->userWith('SuperAdmin');
        $this->marketing = $this->userWith('MarketingDirector');
        $this->designer = $this->userWith('3D Designer');
        $this->consultant = $this->userWith('Consultant');
    }

    private function userWith(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** The row the migration ships (CEO + SuperAdmin + MarketingDirector), or a chosen list. */
    private function seedVisible(?array $roles = null): void
    {
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], [
            'value' => json_encode($roles ?? MidaAccess::DEFAULT_ROLES),
            'type' => 'json',
        ]);
    }

    /** The three shared props for one user, as the widget receives them. */
    private function assertProps(User $user, bool $enabled, bool $avatar, bool $voice, bool $speech = false, string $url = '/painel'): void
    {
        $this->actingAs($user)
            ->get($url)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('midaEnabled', $enabled)
                ->where('midaAvatar', $avatar)
                ->where('midaVoice', $voice)
                ->where('midaSpeech', $speech));
    }

    // ---------------------------------------------------------------- DEFAULTS --

    public function test_the_default_avatar_and_voice_lists_are_independent(): void
    {
        $this->assertSame(['CEO', 'MarketingDirector', '3D Designer'], MidaAccess::avatarRoles());
        $this->assertSame(['CEO', 'MarketingDirector'], MidaAccess::voiceRoles());
    }

    public function test_an_empty_or_unset_env_falls_back_to_the_default_list(): void
    {
        // config/services.php maps "" (Coolify's unset) to the default string;
        // the parser also refuses to turn junk into "nobody".
        foreach (['', null, ' , ,'] as $value) {
            config()->set('services.mida.avatar_roles', $value);
            config()->set('services.mida.voice_roles', $value);

            $this->assertSame(MidaAccess::DEFAULT_AVATAR_ROLES, MidaAccess::avatarRoles());
            $this->assertSame(MidaAccess::DEFAULT_CAPABILITY_ROLES, MidaAccess::voiceRoles());
        }
    }

    public function test_the_list_is_parsed_with_spaces_and_trailing_commas_tolerated(): void
    {
        $this->assertSame(['CEO', 'SuperAdmin'], MidaAccess::roleList(' CEO , SuperAdmin, '));
    }

    public function test_none_means_nobody(): void
    {
        config()->set('services.mida.avatar_roles', 'none');
        config()->set('services.mida.voice_roles', 'NONE');

        $this->assertSame([], MidaAccess::avatarRoles());
        $this->assertSame([], MidaAccess::voiceRoles());
        $this->assertProps($this->ceo, enabled: true, avatar: false, voice: false);
    }

    // ------------------------------------------------------------ PER ROLE --

    public function test_ceo_sees_the_widget_with_avatar_and_voice(): void
    {
        $this->assertTrue(MidaAccess::avatarForUser($this->ceo));
        $this->assertTrue(MidaAccess::voiceForUser($this->ceo));
        $this->assertProps($this->ceo, enabled: true, avatar: true, voice: true);
    }

    public function test_superadmin_sees_the_widget_but_plain_chat_only(): void
    {
        $this->assertProps($this->superAdmin, enabled: true, avatar: false, voice: false);
    }

    public function test_marketing_director_gets_everything_by_default(): void
    {
        // Nas duas listas de capacidades E no default de visibilidade (11/09):
        // vê a Mida com avatar e voz sem ninguém mexer em Definições Gerais.
        $this->assertTrue(MidaAccess::allowsUser($this->marketing));
        $this->assertTrue(MidaAccess::avatarForUser($this->marketing));
        $this->assertTrue(MidaAccess::voiceForUser($this->marketing));
        $this->assertProps($this->marketing, enabled: true, avatar: true, voice: true);
    }

    public function test_3d_designer_sees_mida_with_avatar_but_without_voice(): void
    {
        $this->assertTrue(MidaAccess::allowsUser($this->designer));
        $this->assertTrue(MidaAccess::avatarForUser($this->designer));
        $this->assertFalse(MidaAccess::voiceForUser($this->designer));
        // O painel é-lhe recusado (VisualDesignerAccess): lê-se na página inicial.
        $this->assertProps($this->designer, enabled: true, avatar: true, voice: false, url: '/pagina-inicial');
    }

    public function test_a_role_taken_off_the_visible_list_loses_the_capabilities_too(): void
    {
        // A capacidade não sobrevive à visibilidade: tirada da lista, a Diretora
        // de Marketing volta a não ter nada, e os props dizem-no (todos falsos).
        $this->seedVisible(['CEO', 'SuperAdmin']);

        $this->assertFalse(MidaAccess::allowsUser($this->marketing));
        $this->assertFalse(MidaAccess::avatarForUser($this->marketing));
        $this->assertFalse(MidaAccess::voiceForUser($this->marketing));
        $this->assertProps($this->marketing, enabled: false, avatar: false, voice: false);
    }

    public function test_consultant_sees_nothing(): void
    {
        $this->assertProps($this->consultant, enabled: false, avatar: false, voice: false);
    }

    public function test_a_capability_list_alone_never_opens_the_door(): void
    {
        config()->set('services.mida.avatar_roles', 'Consultant');
        config()->set('services.mida.voice_roles', 'Consultant');

        $this->assertProps($this->consultant, enabled: false, avatar: false, voice: false);

        $this->actingAs($this->consultant)
            ->postJson('/web-api/mida/speech/token')
            ->assertNotFound();
    }

    public function test_the_env_lists_are_honoured_when_set(): void
    {
        config()->set('services.mida.avatar_roles', 'SuperAdmin');
        config()->set('services.mida.voice_roles', 'SuperAdmin,CEO');

        $this->assertProps($this->superAdmin, enabled: true, avatar: true, voice: true);
        $this->assertProps($this->ceo, enabled: true, avatar: false, voice: true);
    }

    public function test_the_two_lists_are_independent(): void
    {
        config()->set('services.mida.avatar_roles', 'none');

        $this->assertProps($this->ceo, enabled: true, avatar: false, voice: true);
    }

    // --------------------------------------------------------- AZURE SPEECH --

    public function test_the_azure_tier_flag_follows_the_voice_capability(): void
    {
        config()->set('services.mida.speech.key', 'k');

        // Key present + voice role → neural tier. Key present, no voice role → nothing.
        $this->assertProps($this->ceo, enabled: true, avatar: true, voice: true, speech: true);
        $this->assertProps($this->superAdmin, enabled: true, avatar: false, voice: false, speech: false);
    }

    // ------------------------------------------------------------- LF-100276 --
    // A identidade de quem está autenticado, como prop partilhado. Encontrado
    // por Francisco em testes: trocar de utilizador sem recarregar deixava o
    // histórico visível da conversa da Mida da pessoa anterior à vista, porque
    // o widget não é remontado e nada lhe dizia que a PESSOA tinha mudado.

    public function test_the_shared_props_carry_who_is_logged_in(): void
    {
        $this->actingAs($this->ceo)
            ->get('/painel')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('authUserId', $this->ceo->id));

        // E é mesmo a PESSOA, não o cargo: dois CEOs são dois ids diferentes.
        $outroCeo = $this->userWith('CEO');
        $this->assertNotSame($this->ceo->id, $outroCeo->id);

        $this->actingAs($outroCeo)
            ->get('/painel')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('authUserId', $outroCeo->id));
    }

    public function test_a_guest_has_no_identity(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('authUserId', null));
    }

    /**
     * Porque é que isto é um prop só para si e não se lê do `auth.user.id`.
     *
     * O `auth` é partilhado, mas algumas páginas SUBSTITUEM-NO com uma forma
     * própria — o InsuranceProposalEmissionController manda `Auth::user()`
     * direto, sem o nível `user`. Quem lesse a identidade de `auth.user.id`
     * via-a desaparecer ao navegar para uma dessas páginas e concluía «mudou de
     * utilizador», apagando a conversa a meio — uma navegação a fazer o que só
     * uma troca de pessoa pode fazer.
     *
     * Este teste guarda a propriedade de que o `authUserId` depende: é o
     * middleware que o põe, ao nível de cima, e nenhuma página o substitui.
     */
    public function test_the_identity_prop_is_not_the_overridable_auth_prop(): void
    {
        // Ao nível de cima, não dentro do `auth`.
        $this->actingAs($this->ceo)
            ->get('/painel')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('authUserId', $this->ceo->id));

        // E nenhuma página manda um prop com este nome — ao contrário do `auth`,
        // que várias mandam.
        $offenders = [];
        $overrideAuth = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Http/Controllers'))) as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            if (str_contains($code, "'authUserId'")) {
                $offenders[] = $file->getFilename();
            }
            if (str_contains($code, "'auth' =>")) {
                $overrideAuth++;
            }
        }

        $this->assertSame([], $offenders, 'o authUserId é do middleware; uma página a substituí-lo mentiria sobre quem está autenticado');
        $this->assertGreaterThan(0, $overrideAuth, 'se nenhuma página substituísse o `auth`, a razão de este prop existir tinha de ser reescrita');
    }

    /**
     * O 404 privado NÃO traz os props partilhados — e o cliente tem de contar
     * com isso.
     *
     * O `Errors/Private404` é renderizado a partir do tratador de excepções, em
     * `bootstrap/app.php`, que está FORA do `HandleInertiaRequests`: chega com o
     * `auth` passado à mão e mais nada. Como o URL muda, o Inertia dispara
     * `navigate` na mesma — e é por isso que o store do lado do cliente ignora
     * páginas sem a chave `authUserId` (ver `resources/js/lib/livePageProps.js`).
     * Sem isso, ir parar a um 404 apagava a conversa da Mida e cortava-lhe a voz
     * a meio: uma navegação a fazer o que só uma troca de pessoa pode fazer.
     *
     * MEDIÇÃO LIMPA, de propósito: o `Inertia::share()` acumula no singleton ao
     * longo do MESMO método de teste, por isso um pedido normal antes deste
     * deixava lá os props partilhados e o 404 parecia trazê-los. Este é o
     * primeiro render Inertia do método. (Mesma família da armadilha da config
     * que o `freshProcess()` do CreditSimulatorSettingsTest documenta.)
     */
    public function test_the_private_404_carries_no_shared_props(): void
    {
        $response = $this->actingAs($this->ceo)->get('/uma-rota-que-de-certeza-nao-existe');
        $response->assertStatus(404);

        $body = $response->getContent();
        $this->assertTrue(
            (bool) preg_match('/data-page="([^"]*)"/', $body, $matches),
            'a resposta tem de transportar uma página Inertia'
        );
        $page = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);

        $this->assertSame('Errors/Private404', $page['component']);
        // A chave que o cliente usa para saber se pode acreditar nesta página.
        $this->assertArrayNotHasKey('authUserId', $page['props']);
        $this->assertArrayNotHasKey('midaEnabled', $page['props']);
    }

    public function test_the_speech_token_endpoint_is_gated_by_the_voice_role(): void
    {
        config()->set('services.mida.speech.key', 'k');
        config()->set('services.mida.speech.region', 'swedencentral');
        Http::fake(['https://swedencentral.api.cognitive.microsoft.com/*' => Http::response('tok', 200)]);

        // Sees her, no voice: refused before the key is even looked at.
        $this->actingAs($this->superAdmin)
            ->postJson('/web-api/mida/speech/token')
            ->assertNotFound();

        $this->actingAs($this->ceo)
            ->postJson('/web-api/mida/speech/token')
            ->assertOk()
            ->assertJsonPath('token', 'tok');
    }
}
