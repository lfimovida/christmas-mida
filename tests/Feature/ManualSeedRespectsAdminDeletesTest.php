<?php

namespace Tests\Feature;

use App\Models\ManualArticle;
use App\Models\ManualArticleTombstone;
use App\Models\User;
use Database\Seeders\ManualArticlesContentSeeder;
use Database\Seeders\ManualArticlesSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100441. O ManualArticlesSeeder corre em cada arranque (docker/entrypoint.sh)
 * e fazia firstOrCreate pelo slug. Um artigo da matriz apagado em /admin/manual
 * voltava a ser criado; um renomeado deixava uma cópia no slug antigo. Com
 * imagem commitada, o ContentSeeder ainda publicava o recriado.
 */
class ManualSeedRespectsAdminDeletesTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesSeeder::class);
        $this->deploySeed();
        $this->ceo = User::factory()->create();
        $this->ceo->assignRole('CEO');
    }

    private function deploySeed(): void
    {
        $this->seed(ManualArticlesSeeder::class);
        $this->seed(ManualArticlesContentSeeder::class);
    }

    public function test_an_article_deleted_in_admin_is_not_recreated_on_the_next_deploy_seed(): void
    {
        // Âncora positiva: o seed cria-o e publica-o (dashboard tem imagem).
        $article = ManualArticle::where('slug', 'dashboard')->firstOrFail();
        $this->assertSame('published', $article->status);
        $this->assertSame('dashboard', $article->seed_slug);
        $total = ManualArticle::count();

        $this->actingAs($this->ceo)
            ->delete(route('admin.manual.destroy', ['id' => $article->id]))
            ->assertRedirect(route('admin.manual.index'));
        $this->assertTrue(ManualArticleTombstone::where('seed_slug', 'dashboard')->exists());

        // Um artigo não apagado e estragado é reposto: o seed correu mesmo.
        ManualArticle::where('slug', 'documentos')->update(['body' => 'estragado']);

        $this->deploySeed();

        $this->assertNotSame('estragado', ManualArticle::where('slug', 'documentos')->value('body'));
        $this->assertFalse(ManualArticle::where('slug', 'dashboard')->exists(), 'o apagado não volta');
        $this->assertFalse(ManualArticle::where('seed_slug', 'dashboard')->exists());
        $this->assertSame($total - 1, ManualArticle::count());
    }

    public function test_an_article_renamed_in_admin_leaves_no_copy_under_the_old_slug(): void
    {
        $article = ManualArticle::where('slug', 'dashboard')->firstOrFail();
        $total = ManualArticle::count();

        $this->actingAs($this->ceo)
            ->put(route('admin.manual.update', ['id' => $article->id]), [
                'title' => 'Painel',
                'slug' => 'painel',
                'category' => $article->category,
                'body' => $article->body,
                'is_general' => false,
                'include_in_mida' => true,
                'status' => 'published',
                'order' => $article->order,
                'role_ids' => [],
            ])
            ->assertSessionHasNoErrors();
        // Âncora: o rename aconteceu e o artigo é o mesmo (mesmo seed_slug).
        $this->assertSame('painel', $article->fresh()->slug);
        $this->assertSame('dashboard', $article->fresh()->seed_slug);

        // O seeder engole erros por artigo (Log::warning) — tem de correr
        // limpo, e não ficar sem cópia só porque o índice único a recusou.
        \Illuminate\Support\Facades\Log::spy();

        $this->deploySeed();

        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning');
        $this->assertFalse(ManualArticle::where('slug', 'dashboard')->exists(), 'sem cópia no slug antigo');
        $this->assertSame($total, ManualArticle::count());
        $this->assertSame('painel', $article->fresh()->slug);
    }

    /**
     * Renomeado e depois apagado: a lápide é do seed_slug, não do slug atual.
     * Com o slug atual («painel») o «dashboard» voltava no arranque seguinte.
     */
    public function test_an_article_renamed_then_deleted_in_admin_is_not_recreated(): void
    {
        $article = ManualArticle::where('slug', 'dashboard')->firstOrFail();
        $total = ManualArticle::count();

        $this->actingAs($this->ceo)
            ->put(route('admin.manual.update', ['id' => $article->id]), [
                'title' => 'Painel', 'slug' => 'painel', 'category' => $article->category, 'body' => $article->body,
                'is_general' => false, 'include_in_mida' => true, 'status' => 'published', 'order' => $article->order, 'role_ids' => [],
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame('painel', $article->fresh()->slug);

        $this->actingAs($this->ceo)
            ->delete(route('admin.manual.destroy', ['id' => $article->id]))
            ->assertRedirect(route('admin.manual.index'));

        $this->deploySeed();

        $this->assertFalse(ManualArticle::where('slug', 'dashboard')->exists(), 'o renomeado e apagado não volta');
        $this->assertSame($total - 1, ManualArticle::count());
    }

    /**
     * Histórico de antes deste deploy: artigo da matriz apagado (sem lápide) e
     * recriado no admin com o mesmo slug. O seeder deixa-o em paz, sem bater
     * no índice único a cada arranque (Log::warning).
     */
    public function test_a_seed_slug_taken_by_an_admin_article_is_left_alone_quietly(): void
    {
        ManualArticle::where('slug', 'dashboard')->firstOrFail()->delete();
        $this->actingAs($this->ceo)
            ->post(route('admin.manual.store'), [
                'title' => 'O nosso dashboard', 'slug' => 'dashboard', 'category' => 'Geral', 'body' => 'Texto da equipa.',
                'is_general' => true, 'include_in_mida' => true, 'status' => 'draft',
            ])
            ->assertSessionHasNoErrors();
        // Âncora: é o artigo do admin que lá está.
        $this->assertNull(ManualArticle::where('slug', 'dashboard')->value('seed_slug'));

        \Illuminate\Support\Facades\Log::spy();
        $this->deploySeed();
        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning');

        $this->assertSame(1, ManualArticle::where('slug', 'dashboard')->count());
        $this->assertSame('Texto da equipa.', ManualArticle::where('slug', 'dashboard')->value('body'));
    }

    public function test_the_backfill_marks_only_the_articles_the_seed_created(): void
    {
        $seeded = ManualArticle::where('slug', 'documentos')->firstOrFail();
        $this->actingAs($this->ceo)
            ->post(route('admin.manual.store'), [
                'title' => 'Criado no admin',
                'slug' => 'criado-no-admin',
                'category' => 'Geral',
                'body' => 'Texto.',
                'is_general' => true,
                'include_in_mida' => true,
                'status' => 'draft',
            ])
            ->assertSessionHasNoErrors();
        $admin = ManualArticle::where('slug', 'criado-no-admin')->firstOrFail();
        $this->assertNull($admin->seed_slug);

        // Como estava antes da migração: sem seed_slug em lado nenhum.
        ManualArticle::query()->update(['seed_slug' => null]);
        $migration = require database_path('migrations/2026_09_30_130000_add_seed_slug_and_tombstones_to_manual_articles.php');
        $migration->backfill();

        $this->assertSame('documentos', $seeded->fresh()->seed_slug);
        $this->assertNull($admin->fresh()->seed_slug, 'o criado no admin não é da matriz');
    }
}
