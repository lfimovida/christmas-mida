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
        $untouchedRoles = $this->roleNames($untouched);
        $this->assertGreaterThan(1, count($untouchedRoles));
        $untouched->roles()->sync([$consultant->id]);

        $this->deploySeed();

        $this->assertSame($untouchedFile, $untouched->fresh()->body, 'o seed repõe o que ninguém editou');
        $this->assertSame($untouchedRoles, $this->roleNames($untouched), 'o seed repõe os papéis de quem ninguém editou');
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

    public function test_an_article_recreated_in_admin_with_a_seed_slug_survives_the_next_deploy_seed(): void
    {
        $this->withoutVite();
        $this->seed(RolesSeeder::class);
        $this->deploySeed();

        // A equipa apagou o artigo e voltou a criá-lo no admin com o mesmo slug.
        ManualArticle::where('slug', 'documentos')->firstOrFail()->delete();
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $this->actingAs($ceo)
            ->post(route('admin.manual.store'), [
                'title' => 'Documentos',
                'slug' => 'documentos',
                'category' => 'Geral',
                'body' => 'Versão da equipa.',
                'is_general' => true,
                'include_in_mida' => true,
                'status' => 'draft',
            ])
            ->assertSessionHasNoErrors();
        $article = ManualArticle::where('slug', 'documentos')->firstOrFail();
        $this->assertSame('Versão da equipa.', $article->body);

        $this->deploySeed();

        $this->assertSame('Versão da equipa.', $article->fresh()->body);
        $this->assertSame('draft', $article->fresh()->status);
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
        // Só o estado mudou (despublicado no admin), o corpo é o do seed.
        $statusOnly = ManualArticle::where('slug', 'simular')->firstOrFail();
        $this->assertTrue($withMd('rever-propostas') && $withMd('dashboard') && $withMd('documentos') && $withMd('simular'));
        $this->assertSame('published', $statusOnly->status, 'simular tem imagem: o seed publica-o');

        ManualArticle::whereKey($edited->id)->update(['updated_by' => $editor->id, 'body' => 'Editado depois do último arranque.']);
        // «dashboard» com o texto que o arranque ANTERIOR escreveu (antes da
        // LF-1390) e um editor antigo: é seed, não edição — não se tranca, e
        // o texto novo chega.
        $oldDashboard = file_get_contents(base_path('tests/Fixtures/manual/dashboard-antes-lf1390.md'));
        $this->assertNotSame(file_get_contents(database_path('seeders/manual/dashboard.md')), $oldDashboard);
        ManualArticle::whereKey($sameAsSeed->id)->update(['updated_by' => $editor->id, 'body' => $oldDashboard]);
        ManualArticle::whereKey($noMd->id)->update(['updated_by' => $editor->id]);
        ManualArticle::whereKey($noEditor->id)->update(['body' => 'Mexido sem editor.']);
        ManualArticle::whereKey($statusOnly->id)->update(['updated_by' => $editor->id, 'status' => 'draft']);

        // Só o preenchimento, sem o DDL do up(): um ALTER TABLE faria commit da
        // transação do RefreshDatabase e deixava estas linhas na BD de testes.
        ManualArticle::query()->update(['admin_edited_at' => null]);
        $migration = require database_path('migrations/2026_09_30_080000_add_admin_edited_at_to_manual_articles.php');
        $migration->backfill();

        $this->assertNotNull($edited->fresh()->admin_edited_at, 'editado e diferente do seed: tranca');
        $this->assertNotNull($noMd->fresh()->admin_edited_at, 'sem .md e com editor: tranca');
        $this->assertNull($sameAsSeed->fresh()->admin_edited_at, 'igual a uma versão do seed: a edição já se tinha perdido');
        $this->deploySeed();
        $this->assertSame(file_get_contents(database_path('seeders/manual/dashboard.md')), $sameAsSeed->fresh()->body, 'o texto novo do .md chega');
        $this->assertNull($noEditor->fresh()->admin_edited_at, 'sem editor: não é do admin');
        $this->assertNotNull($statusOnly->fresh()->admin_edited_at, 'só o estado mudou no admin: tranca');
    }
}
