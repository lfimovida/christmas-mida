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
 * with a deliberately narrow default: ONE list of cargos, empty meaning nobody.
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

    private User $marketing;

    private User $designer;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'SuperAdmin', 'MarketingDirector', '3D Designer', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        // The environment has the agent configured; everything below is about
        // the SETTING on top of that.
        config()->set('services.mida.enabled', true);

        $this->seedSettings();

        $this->ceo = User::factory()->create();
        $this->ceo->assignRole('CEO');

        $this->marketing = User::factory()->create();
        $this->marketing->assignRole('MarketingDirector');

        $this->designer = User::factory()->create();
        $this->designer->assignRole('3D Designer');

        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');
    }

    /** The row the migration ships, recreated for the in-test schema. */
    private function seedSettings(?array $roles = null): void
    {
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], [
            'value' => json_encode($roles ?? MidaAccess::DEFAULT_ROLES),
            'type' => 'json',
        ]);
    }

    // ------------------------------------------------------------- RESOLUTION --

    public function test_the_default_list_includes_the_3d_designer(): void
    {
        // The visual-assets owner joins the existing CEO, SuperAdmin and
        // MarketingDirector audience; other roles still remain excluded.
        $this->assertSame(['CEO', 'SuperAdmin', 'MarketingDirector', '3D Designer'], MidaAccess::visibleRoles());

        $this->assertTrue(MidaAccess::allowsUser($this->ceo));
        $this->assertTrue(MidaAccess::allowsUser($this->marketing));
        $this->assertTrue(MidaAccess::allowsUser($this->designer));
        $this->assertFalse(MidaAccess::allowsUser($this->consultant));
    }

    public function test_role_migration_extends_only_the_previous_visibility_default(): void
    {
        $migration = require database_path('migrations/2026_09_25_120000_add_mida_3d_designer_role.php');

        $this->seedSettings(['CEO', 'SuperAdmin', 'MarketingDirector']);
        $migration->up();
        $migration->up();
        $this->assertSame(MidaAccess::DEFAULT_ROLES, MidaAccess::visibleRoles());

        // O mesmo default gravado noutra ordem (Definições Gerais guarda a
        // ordem das caixas) também é estendido.
        $this->seedSettings(['MarketingDirector', 'CEO', 'SuperAdmin']);
        $migration->up();
        $this->assertSame(['CEO', 'SuperAdmin', 'MarketingDirector', '3D Designer'], MidaAccess::visibleRoles());

        $this->seedSettings([]);
        $migration->up();
        $this->assertSame([], MidaAccess::visibleRoles());

        $this->seedSettings(['CEO', 'Consultant']);
        $migration->up();
        $this->assertSame(['CEO', 'Consultant'], MidaAccess::visibleRoles());
    }

    public function test_the_3d_designer_reaches_mida_but_not_general_settings(): void
    {
        $this->actingAs($this->designer)
            ->getJson('/web-api/mida/conversations')
            ->assertOk();

        $this->actingAs($this->designer)
            ->get('/pagina-inicial')
            ->assertInertia(fn ($page) => $page->where('midaEnabled', true));

        // Negado por omissão (VisualDesignerAccess): o painel e as definições, 403.
        $this->actingAs($this->designer)->get('/painel')->assertForbidden();
        $this->actingAs($this->designer)
            ->get(route('admin.general-settings.index'))
            ->assertForbidden();
    }

    public function test_the_marketing_director_reaches_the_api_and_the_widget_by_default(): void
    {
        $this->actingAs($this->marketing)
            ->getJson('/web-api/mida/conversations')
            ->assertOk();

        $this->actingAs($this->marketing)
            ->get('/painel')
            ->assertInertia(fn ($page) => $page->where('midaEnabled', true));
    }

    public function test_a_user_whose_role_is_on_the_list_sees_her(): void
    {
        $this->seedSettings(['Consultant']);

        $this->assertTrue(MidaAccess::allowsUser($this->consultant));
    }

    public function test_a_user_whose_role_is_not_on_the_list_does_not(): void
    {
        $this->seedSettings(['Consultant']);

        $this->assertFalse(MidaAccess::allowsUser($this->ceo));
    }

    public function test_every_role_on_the_list_means_everyone(): void
    {
        $this->seedSettings(Role::pluck('name')->all());

        $this->assertTrue(MidaAccess::allowsUser($this->ceo));
        $this->assertTrue(MidaAccess::allowsUser($this->consultant));
    }

    public function test_an_empty_list_hides_her_from_everyone(): void
    {
        $this->seedSettings([]);

        $this->assertSame([], MidaAccess::visibleRoles());
        $this->assertFalse(MidaAccess::allowsUser($this->ceo));
        $this->assertFalse(MidaAccess::allowsUser($this->consultant));
    }

    public function test_an_unconfigured_environment_beats_the_list(): void
    {
        config()->set('services.mida.enabled', false);
        $this->seedSettings(Role::pluck('name')->all());

        $this->assertFalse(MidaAccess::allowsUser($this->ceo));
        $this->assertFalse(MidaAccess::forUser($this->ceo));
    }

    public function test_a_missing_setting_falls_back_to_the_safe_default(): void
    {
        GeneralSetting::where('key', 'mida_visible_roles')->delete();

        $this->assertSame(['CEO', 'SuperAdmin', 'MarketingDirector', '3D Designer'], MidaAccess::visibleRoles());
        $this->assertFalse(MidaAccess::allowsUser($this->consultant));
    }

    // --------------------------------------------------------------- GOD MODE --

    public function test_god_mode_gives_mida_to_a_ceo_the_list_excludes(): void
    {
        // The list has been emptied — she is switched off for the company.
        $this->seedSettings([]);

        // A plain page load: excluded, like everyone else.
        $this->actingAs($this->ceo)->get('/painel');
        $this->assertFalse(MidaAccess::forUser($this->ceo, request()));

        // The same page with ?mode=god: in, and it sticks for the session so the
        // widget's own API calls (which carry no query string) keep working.
        $this->actingAs($this->ceo)->get('/painel?mode=god');
        $this->assertTrue(session(MidaAccess::GOD_SESSION_KEY));

        $this->actingAs($this->ceo)
            ->withSession([MidaAccess::GOD_SESSION_KEY => true])
            ->getJson('/web-api/mida/conversations')
            ->assertOk();
    }

    public function test_god_mode_is_only_for_ceo_and_superadmin(): void
    {
        // ?mode=god used to open her for ANY logged-in user, which let a
        // Consultant on production hand themselves the assistant with a query
        // string. The hatch is now for the two "god mode" roles only.
        $this->actingAs($this->consultant)->get('/painel?mode=god')->assertOk();
        $this->assertNull(session(MidaAccess::GOD_SESSION_KEY));
        $this->assertFalse(MidaAccess::forUser($this->consultant, request()));

        // A session flag that somehow exists (older build, role removed since)
        // is ignored for a user who no longer holds one of the roles.
        $this->actingAs($this->consultant)
            ->withSession([MidaAccess::GOD_SESSION_KEY => true])
            ->getJson('/web-api/mida/conversations')
            ->assertNotFound();

        $this->actingAs($this->consultant)
            ->withSession([MidaAccess::GOD_SESSION_KEY => true])
            ->get('/painel')
            ->assertInertia(fn ($page) => $page->where('midaEnabled', false));
    }

    public function test_god_mode_is_not_widened_by_the_new_default_audience(): void
    {
        // A Diretora de Marketing passou a VER a Mida por omissão, mas o escape
        // hatch continua a ser só de quem administra: com a lista vazia (Mida
        // desligada para a empresa) o `?mode=god` não lha devolve.
        $this->seedSettings([]);

        $this->actingAs($this->marketing)->get('/painel?mode=god')->assertOk();
        $this->assertNull(session(MidaAccess::GOD_SESSION_KEY));
        $this->assertFalse(MidaAccess::forUser($this->marketing, request()));

        $this->actingAs($this->marketing)
            ->withSession([MidaAccess::GOD_SESSION_KEY => true])
            ->getJson('/web-api/mida/conversations')
            ->assertNotFound();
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
        // Default list: CEO + SuperAdmin + MarketingDirector.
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

    public function test_an_empty_list_closes_the_api_for_everyone(): void
    {
        $this->seedSettings([]);

        $this->actingAs($this->ceo)
            ->getJson('/web-api/mida/conversations')
            ->assertNotFound();
    }

    public function test_the_api_answers_a_user_added_to_the_list(): void
    {
        $this->seedSettings(['CEO', 'SuperAdmin', 'Consultant']);

        $this->actingAs($this->consultant)
            ->getJson('/web-api/mida/conversations')
            ->assertOk();
    }

    // ------------------------------------------------------------- SHARED PROP --

    public function test_the_shared_prop_matches_the_gate(): void
    {
        $this->actingAs($this->consultant)
            ->get('/painel')
            ->assertInertia(fn ($page) => $page
                ->where('midaEnabled', false)
                ->where('midaAvatar', false)
                ->where('midaVoice', false)
                ->where('midaSpeech', false));

        $this->actingAs($this->ceo)
            ->get('/painel')
            ->assertInertia(fn ($page) => $page->where('midaEnabled', true));
    }
}
