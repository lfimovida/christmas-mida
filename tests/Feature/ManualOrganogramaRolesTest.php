<?php

namespace Tests\Feature;

use App\Models\ManualArticle;
use App\Models\User;
use App\Support\OrganogramaAccess;
use Database\Seeders\ManualArticlesSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-100195 — o artigo «Organograma» do manual é servido exatamente a quem
 * /organograma deixa entrar (OrganogramaAccess::roles()). /manual e a pesquisa
 * da Mida (MidaManualService::search) filtram os artigos pelos papéis do
 * artigo: uma lista própria no seeder mandava papéis recusados para um 404 —
 * o defeito do LF-100416 (ManualReviewProposalsRolesTest).
 *
 * Os papéis chegam a produção pelo ManualArticlesSeeder, que o entrypoint
 * corre em cada arranque e que volta a sincronizar os papéis de todos os
 * artigos — por isso é no seeder que a lista tem de estar certa.
 */
class ManualOrganogramaRolesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->seed(ManualArticlesSeeder::class);
        // O seeder cria os artigos em rascunho: publica-se este para o filtro por papel correr.
        ManualArticle::where('slug', 'organograma')->update(['status' => 'published']);
    }

    private function slugsInManualFor(string $role): array
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        $slugs = [];
        $this->actingAs($user)->get(route('manual.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$slugs) {
                $slugs = array_column($page->toArray()['props']['articles'], 'slug');
            });

        return $slugs;
    }

    public function test_the_article_roles_are_exactly_the_read_list(): void
    {
        $roles = ManualArticle::where('slug', 'organograma')->firstOrFail()->roles->pluck('name')->all();

        $this->assertEqualsCanonicalizing(OrganogramaAccess::roles(), $roles,
            'O artigo «Organograma» e a rota /organograma servem papéis diferentes.');
    }

    public function test_a_role_the_route_refuses_does_not_get_the_article_and_a_reader_does(): void
    {
        // Âncora: um papel que lê (e não é privilegiado no manual) vê o artigo.
        $this->assertContains('organograma', $this->slugsInManualFor('Consultant'));

        $this->assertNotContains('organograma', $this->slugsInManualFor('CreditManager'));
    }
}
