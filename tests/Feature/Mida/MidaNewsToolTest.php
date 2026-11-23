<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-101042 — Chrome no DEV 17/11 (designer+consultor): «Quais são as últimas
 * notícias?» → «não tenho acesso a notícias gerais», com a banda «Novidades»
 * (Campanha Tesla…) ao lado. list_news lê o mesmo que a banda.
 */
class MidaNewsToolTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function news(string $title, bool $published, string $at, ?string $slug): void
    {
        DB::table('news')->insert(['title' => $title, 'excerpt' => '<p>Resumo de '.$title.'</p>', 'published' => $published,
            'published_at' => $at, 'slug' => $slug, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_lists_published_news_newest_first_without_drafts_and_never_writes_a_slug(): void
    {
        $this->news('Campanha Antiga', true, '2026-01-10 10:00:00', 'campanha-antiga');
        $this->news('Campanha Tesla', true, '2026-11-01 10:00:00', 'campanha-tesla');
        $this->news('Rascunho Secreto', false, '2026-11-10 10:00:00', 'rascunho');
        $this->news('Sem Slug', true, '2026-10-01 10:00:00', null);

        $result = app(MidaToolRegistry::class)->execute('list_news', [], $this->staff('Consultant'));
        $this->assertTrue($result['ok'], $result['content']);
        $data = json_decode($result['content'], true);

        $this->assertSame(['Campanha Tesla', 'Sem Slug', 'Campanha Antiga'], array_column($data['news'], 'title'));
        $this->assertSame('/noticias/campanha-tesla', $data['news'][0]['url']);
        $this->assertSame('Resumo de Campanha Tesla', $data['news'][0]['excerpt'], 'tags stripped');
        $this->assertArrayNotHasKey('url', $data['news'][1], 'no slug → no link');
        $this->assertStringNotContainsString('Rascunho', $result['content']);
        $this->assertNull(DB::table('news')->where('title', 'Sem Slug')->value('slug'), 'a read never writes');
    }

    public function test_the_trainee_is_refused_like_the_news_controller(): void
    {
        $this->news('Campanha Tesla', true, '2026-11-01 10:00:00', 'campanha-tesla');

        $this->assertFalse(app(MidaToolRegistry::class)->execute('list_news', [], $this->staff('Trainee'))['ok']);
    }
}
