<?php

namespace Tests\Feature;

use App\Models\ManualArticle;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\ManualArticlesContentSeeder;
use Database\Seeders\ManualArticlesSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100437 — o docker/entrypoint.sh corre o ManualArticlesSeeder e o
 * ManualArticlesContentSeeder em CADA arranque. Antes, o primeiro voltava a
 * sincronizar os papéis de todos os artigos e o segundo reescrevia o corpo de
 * todos os que têm .md: o que a L&F editava em /admin/manual desaparecia em
 * silêncio no deploy seguinte.
 *
 * O teste faz o que a produção faz: seed, edição pela rota real do admin,
 * seed outra vez.
 */
class ManualSeedKeepsAdminEditsTest extends TestCase
{
    use RefreshDatabase;

    private function deploySeed(): void
    {
        $this->seed(ManualArticlesSeeder::class);
        $this->seed(ManualArticlesContentSeeder::class);
    }

    private function roleNames(ManualArticle $article): array
    {
        return $article->fresh()->roles->pluck('name')->sort()->values()->all();
    }

    public function test_an_article_edited_in_admin_survives_the_next_deploy_seed(): void
    {
        $this->withoutVite();
        $this->seed(RolesSeeder::class);
        $this->deploySeed();

        $slug = 'rever-propostas';
        $file = file_get_contents(database_path("seeders/manual/{$slug}.md"));
        $article = ManualArticle::where('slug', $slug)->firstOrFail();

        // Âncora positiva: o seed escreve o .md e os papéis da matriz.
        $this->assertSame($file, $article->body);
        $this->assertContains('CEO', $this->roleNames($article));
        $this->assertGreaterThan(1, count($this->roleNames($article)));

        // A L&F edita o artigo em /admin/manual: texto e papéis.
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $consultant = Role::where('name', 'Consultant')->firstOrFail();
        $edited = "## Rever Propostas\n\nTexto escrito pela equipa L&F em produção.";

        $this->actingAs($ceo)
            ->put(route('admin.manual.update', ['id' => $article->id]), [
                'title' => $article->title,
                'slug' => $article->slug,
                'category' => $article->category,
                'summary' => $article->summary,
                'body' => $edited,
                'is_general' => false,
                'include_in_mida' => true,
                // O seed poria «published» (há imagem commitada): «draft» é o
                // valor em que uma reescrita se vê.
                'status' => 'draft',
                'order' => $article->order,
                'role_ids' => [$consultant->id],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.manual.index'));
        $this->assertSame($edited, $article->fresh()->body);

        // Um artigo que ninguém editou continua a ser reposto pelo seed —
        // prova de que o seed corre mesmo, e não que deixou de fazer tudo.
        $untouched = ManualArticle::where('slug', 'dashboard')->firstOrFail();
        $untouchedFile = file_get_contents(database_path('seeders/manual/dashboard.md'));
        ManualArticle::whereKey($untouched->id)->update(['body' => 'desatualizado']);

        $this->deploySeed();

        $this->assertSame($untouchedFile, $untouched->fresh()->body, 'o seed repõe o que ninguém editou');
        $this->assertSame($edited, $article->fresh()->body, 'o seed não reescreve o texto editado no admin');
        $this->assertSame('draft', $article->fresh()->status, 'o seed não republica o que o admin pôs em rascunho');
        $this->assertSame(['Consultant'], $this->roleNames($article), 'o seed não reescreve os papéis escolhidos no admin');

        // Apagar quem editou (DELETE /perfil apaga mesmo) não destranca o
        // artigo: o updated_by é nullOnDelete, a marca não.
        $ceo->delete();
        $this->assertNull($article->fresh()->updated_by);
        $this->deploySeed();
        $this->assertSame($edited, $article->fresh()->body, 'o artigo continua da L&F depois de o editor ser apagado');
        $this->assertSame(['Consultant'], $this->roleNames($article));
    }

    public function test_publishing_or_unpublishing_in_admin_survives_the_next_deploy_seed(): void
    {
        $this->seed(RolesSeeder::class);
        $this->deploySeed();

        // «dashboard» tem imagem: o seed publica-o. Âncora positiva.
        $article = ManualArticle::where('slug', 'dashboard')->firstOrFail();
        $this->assertSame('published', $article->status);

        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $this->actingAs($ceo)
            ->patch(route('admin.manual.toggle-status', ['id' => $article->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame('draft', $article->fresh()->status);

        $this->deploySeed();

        $this->assertSame('draft', $article->fresh()->status, 'o seed não volta a publicar o que o admin retirou');
    }

    /**
     * O preenchimento da migração: só tranca o que tem editor E ainda guarda
     * uma edição (ou não tem .md). Um artigo com editor mas igual ao seed já
     * tinha perdido a edição no último arranque — continua com o seed, e é por
     * aí que a correção de papéis da LF-100416 chega a produção.
     */
    public function test_the_migration_backfill_locks_only_articles_that_still_carry_an_admin_edit(): void
    {
        $this->seed(RolesSeeder::class);
        $this->deploySeed();
        $editor = User::factory()->create();

        $withMd = fn (string $slug) => is_file(database_path("seeders/manual/{$slug}.md"));
        // Um artigo criado no admin, sem .md (todos os da matriz têm um).
        $noMd = ManualArticle::create(['slug' => 'criado-no-admin', 'title' => 'Criado no admin', 'category' => 'Geral', 'body' => 'Texto da equipa.', 'status' => 'published']);
        $this->assertFalse($withMd($noMd->slug));

        $edited = ManualArticle::where('slug', 'rever-propostas')->firstOrFail();
        $sameAsSeed = ManualArticle::where('slug', 'dashboard')->firstOrFail();
        $noEditor = ManualArticle::where('slug', 'documentos')->firstOrFail();
        $this->assertTrue($withMd('rever-propostas') && $withMd('dashboard') && $withMd('documentos'));

        ManualArticle::whereKey($edited->id)->update(['updated_by' => $editor->id, 'body' => 'Editado depois do último arranque.']);
        ManualArticle::whereKey($sameAsSeed->id)->update(['updated_by' => $editor->id]);
        ManualArticle::whereKey($noMd->id)->update(['updated_by' => $editor->id]);
        ManualArticle::whereKey($noEditor->id)->update(['body' => 'Mexido sem editor.']);

        $migration = require database_path('migrations/2026_09_30_080000_add_admin_edited_at_to_manual_articles.php');
        $migration->down();
        $migration->up();

        $this->assertNotNull($edited->fresh()->admin_edited_at, 'editado e diferente do seed: tranca');
        $this->assertNotNull($noMd->fresh()->admin_edited_at, 'sem .md e com editor: tranca');
        $this->assertNull($sameAsSeed->fresh()->admin_edited_at, 'igual ao seed: a edição já se tinha perdido');
        $this->assertNull($noEditor->fresh()->admin_edited_at, 'sem editor: não é do admin');
    }
}
