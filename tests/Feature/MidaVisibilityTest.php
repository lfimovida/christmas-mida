<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\User;
use App\Support\MidaAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Who sees Mida.
 *
 * Until this setting existed she was mounted for EVERY logged-in user wherever
 * MIDA_ENABLED=true — the old `?mode=god` gate having been removed with the
 * avatar release. Shipping that to production would have put a floating AI
 * widget in front of the whole company, so visibility became a business setting
 * with a deliberately narrow default.
 *
 * Two things are tested together on purpose, because in the previous shape they
 * were NOT the same thing: the `midaEnabled` page prop (does the widget mount?)
 * and the web-api/mida/* gate (can she be called at all?). A user who cannot see
 * her must not be able to reach the API by hand — the widget being absent is a
 * UI decision, not a permission.
 */
class MidaVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'SuperAdmin', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        // The environment has the agent configured; everything below is about
        // the SETTING on top of that.
        config()->set('services.mida.enabled', true);

        $this->seedSettings();

        $this->ceo = User::factory()->create();
        $this->ceo->assignRole('CEO');

        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');
    }

    /** The two rows the migration ships, recreated for the in-test schema. */
    private function seedSettings(string $mode = MidaAccess::DEFAULT_MODE, ?array $roles = null): void
    {
        GeneralSetting::updateOrCreate(['key' => 'mida_visibility'], [
            'value' => $mode,
            'type' => 'string',
        ]);

        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], [
            'value' => json_encode($roles ?? MidaAccess::DEFAULT_ROLES),
            'type' => 'json',
        ]);
    }

    // ------------------------------------------------------------- RESOLUTION --

    public function test_default_is_roles_limited_to_ceo_and_superadmin(): void
    {
        $this->assertSame(MidaAccess::MODE_ROLES, MidaAccess::visibility());
        $this->assertSame(['CEO', 'SuperAdmin'], MidaAccess::visibleRoles());

        $this->assertTrue(MidaAccess::allowsUser($this->ceo));
        $this->assertFalse(MidaAccess::allowsUser($this->consultant));
    }

    public function test_mode_all_shows_her_to_every_logged_in_user(): void
    {
        $this->seedSettings(MidaAccess::MODE_ALL);

        $this->assertTrue(MidaAccess::allowsUser($this->ceo));
        $this->assertTrue(MidaAccess::allowsUser($this->consultant));
    }

    public function test_mode_none_shows_her_to_nobody(): void
    {
        $this->seedSettings(MidaAccess::MODE_NONE);

        $this->assertFalse(MidaAccess::allowsUser($this->ceo));
        $this->assertFalse(MidaAccess::allowsUser($this->consultant));
    }

    public function test_mode_roles_follows_the_selected_roles(): void
    {
        $this->seedSettings(MidaAccess::MODE_ROLES, ['Consultant']);

        $this->assertTrue(MidaAccess::allowsUser($this->consultant));
        $this->assertFalse(MidaAccess::allowsUser($this->ceo));
    }

    public function test_an_unconfigured_environment_beats_the_setting(): void
    {
        config()->set('services.mida.enabled', false);
        $this->seedSettings(MidaAccess::MODE_ALL);

        $this->assertFalse(MidaAccess::allowsUser($this->ceo));
        $this->assertFalse(MidaAccess::forUser($this->ceo));
    }

    public function test_a_broken_setting_falls_back_to_the_safe_default(): void
    {
        $this->seedSettings('todos-mesmo');

        $this->assertSame(MidaAccess::MODE_ROLES, MidaAccess::visibility());
        $this->assertFalse(MidaAccess::allowsUser($this->consultant));
    }

    // --------------------------------------------------------------- GOD MODE --

    public function test_god_mode_gives_mida_to_a_user_the_setting_excludes(): void
    {
        $this->seedSettings(MidaAccess::MODE_NONE);

        // A plain page load: excluded.
        $this->actingAs($this->consultant)->get('/painel');
        $this->assertFalse(MidaAccess::forUser($this->consultant, request()));

        // The same page with ?mode=god: in, and it sticks for the session so the
        // widget's own API calls (which carry no query string) keep working.
        $this->actingAs($this->consultant)->get('/painel?mode=god');
        $this->assertTrue(session(MidaAccess::GOD_SESSION_KEY));

        $this->actingAs($this->consultant)
            ->withSession([MidaAccess::GOD_SESSION_KEY => true])
            ->getJson('/web-api/mida/conversations')
            ->assertOk();
    }

    public function test_god_mode_cannot_resurrect_an_unconfigured_environment(): void
    {
        config()->set('services.mida.enabled', false);

        $this->actingAs($this->consultant)
            ->withSession([MidaAccess::GOD_SESSION_KEY => true])
            ->getJson('/web-api/mida/conversations')
            ->assertNotFound();
    }

    // --------------------------------------------------------------- API GATE --

    public function test_the_api_refuses_a_user_who_cannot_see_her(): void
    {
        // Default setting: CEO + SuperAdmin only.
        $this->actingAs($this->consultant)
            ->getJson('/web-api/mida/conversations')
            ->assertNotFound();

        $this->actingAs($this->consultant)
            ->postJson('/web-api/mida/conversations')
            ->assertNotFound();

        $this->actingAs($this->consultant)
            ->getJson('/web-api/mida/digest')
            ->assertNotFound();
    }

    public function test_the_api_answers_a_user_the_setting_allows(): void
    {
        $this->actingAs($this->ceo)
            ->getJson('/web-api/mida/conversations')
            ->assertOk();

        $this->actingAs($this->ceo)
            ->getJson('/web-api/mida/digest')
            ->assertOk()
            ->assertJsonStructure(['items']);
    }

    public function test_mode_none_closes_the_api_for_everyone(): void
    {
        $this->seedSettings(MidaAccess::MODE_NONE);

        $this->actingAs($this->ceo)
            ->getJson('/web-api/mida/conversations')
            ->assertNotFound();
    }

    // ------------------------------------------------------------- SHARED PROP --

    public function test_the_shared_prop_matches_the_gate(): void
    {
        $this->actingAs($this->consultant)
            ->get('/painel')
            ->assertInertia(fn ($page) => $page->where('midaEnabled', false)->where('midaSpeech', false));

        $this->actingAs($this->ceo)
            ->get('/painel')
            ->assertInertia(fn ($page) => $page->where('midaEnabled', true));
    }
}
