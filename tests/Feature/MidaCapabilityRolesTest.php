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
 * MIDA_VOICE_ROLES, comma-separated Spatie role names, default
 * CEO,MarketingDirector.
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
    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'SuperAdmin', 'MarketingDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        config()->set('services.mida.enabled', true);
        // What a fresh deploy has: the env unset (Coolify passes it as ""),
        // which config/services.php already turned into the default list.
        config()->set('services.mida.avatar_roles', 'CEO,MarketingDirector');
        config()->set('services.mida.voice_roles', 'CEO,MarketingDirector');
        config()->set('services.mida.speech.key', null);

        $this->seedVisible();

        $this->ceo = $this->userWith('CEO');
        $this->superAdmin = $this->userWith('SuperAdmin');
        $this->marketing = $this->userWith('MarketingDirector');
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
    private function assertProps(User $user, bool $enabled, bool $avatar, bool $voice, bool $speech = false): void
    {
        $this->actingAs($user)
            ->get('/painel')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('midaEnabled', $enabled)
                ->where('midaAvatar', $avatar)
                ->where('midaVoice', $voice)
                ->where('midaSpeech', $speech));
    }

    // ---------------------------------------------------------------- DEFAULTS --

    public function test_the_default_capability_lists_are_ceo_and_marketing_director(): void
    {
        $this->assertSame(['CEO', 'MarketingDirector'], MidaAccess::avatarRoles());
        $this->assertSame(['CEO', 'MarketingDirector'], MidaAccess::voiceRoles());
    }

    public function test_an_empty_or_unset_env_falls_back_to_the_default_list(): void
    {
        // config/services.php maps "" (Coolify's unset) to the default string;
        // the parser also refuses to turn junk into "nobody".
        foreach (['', null, ' , ,'] as $value) {
            config()->set('services.mida.avatar_roles', $value);
            config()->set('services.mida.voice_roles', $value);

            $this->assertSame(MidaAccess::DEFAULT_CAPABILITY_ROLES, MidaAccess::avatarRoles());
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
