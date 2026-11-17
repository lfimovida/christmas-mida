<?php

namespace Tests\Feature;

use App\Models\ManualArticle;
use Database\Seeders\ManualArticlesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * LF-1487 — o ManualArticlesSeeder só CRIA artigos: numa BD que já tem o artigo
 * «Conteúdo da Homepage» o título só muda por esta migração de dados, e só se
 * ainda for o título antigo (um título editado por um admin não se reescreve).
 */
class ManualHomepageTitleRenameMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const SLUG = 'conteudo-da-homepage';

    private function runMigration(): void
    {
        $file = glob(database_path('migrations/*_rename_manual_article_homepage_content_title.php'));
        $this->assertCount(1, $file);
        (require $file[0])->up();
    }

    private function title(): string
    {
        return DB::table('manual_articles')->where('seed_slug', self::SLUG)->value('title');
    }

    public function test_the_old_seeded_title_is_renamed_on_an_existing_database(): void
    {
        $this->seed(ManualArticlesSeeder::class);
        DB::table('manual_articles')->where('seed_slug', self::SLUG)
            ->update(['title' => 'Conteúdo da Homepage']);

        $this->runMigration();

        $this->assertSame('Conteúdo da página inicial', $this->title());
    }

    public function test_a_title_edited_by_an_admin_is_never_overwritten(): void
    {
        $this->seed(ManualArticlesSeeder::class);
        DB::table('manual_articles')->where('seed_slug', self::SLUG)
            ->update(['title' => 'Como editar a entrada do site']);

        $this->runMigration();

        $this->assertSame('Como editar a entrada do site', $this->title());
    }

    public function test_an_unrelated_article_with_the_old_title_is_left_alone(): void
    {
        $this->seed(ManualArticlesSeeder::class);
        $other = ManualArticle::query()->where('seed_slug', '!=', self::SLUG)->firstOrFail();
        DB::table('manual_articles')->where('id', $other->id)->update(['title' => 'Conteúdo da Homepage']);

        $this->runMigration();

        $this->assertSame('Conteúdo da Homepage', DB::table('manual_articles')->where('id', $other->id)->value('title'));
    }
}
