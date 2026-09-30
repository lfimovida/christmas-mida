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
                'status' => 'published',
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
        $this->assertSame('published', $article->fresh()->status);
        $this->assertSame(['Consultant'], $this->roleNames($article), 'o seed não reescreve os papéis escolhidos no admin');
    }
}
