<?php

namespace Tests\Feature;

use App\Models\News;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100020 — Trainees must not have access to internal news.
 *
 * The internal-news carousel and detail pages are staff-only. A Trainee is
 * hidden from the UI (AuthenticatedLayout) and, to be airtight, is also blocked
 * server-side: the news API (`web.news` / api `news`) and the public detail
 * route (`news.show`) return 403 for anyone holding the Trainee role, while
 * ordinary staff keep full access.
 */
class NewsAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The news detail page is an Inertia view; skip Vite asset resolution
        // so the test does not depend on a built manifest.
        $this->withoutVite();

        foreach (['Trainee', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function makePublishedNews(): News
    {
        return News::create([
            'title'        => 'Notícia Interna de Teste',
            'content'      => 'Conteúdo interno reservado ao staff.',
            'excerpt'      => 'Resumo.',
            'published'    => true,
            'is_public'    => false,
            'published_at' => now(),
            'slug'         => 'noticia-interna-de-teste',
        ]);
    }

    public function test_trainee_cannot_fetch_news_from_api(): void
    {
        $this->makePublishedNews();
        $trainee = $this->makeUser('Trainee');

        $this->actingAs($trainee)
            ->getJson(route('web.news'))
            ->assertForbidden();
    }

    public function test_trainee_cannot_open_news_detail(): void
    {
        $news = $this->makePublishedNews();
        $trainee = $this->makeUser('Trainee');

        $this->actingAs($trainee)
            ->get(route('news.show', ['slug' => $news->slug]))
            ->assertForbidden();
    }

    public function test_staff_can_fetch_news_from_api(): void
    {
        $this->makePublishedNews();
        $staff = $this->makeUser('Consultant');

        $this->actingAs($staff)
            ->getJson(route('web.news'))
            ->assertOk()
            ->assertJsonCount(1);
    }

    public function test_staff_can_open_news_detail(): void
    {
        $news = $this->makePublishedNews();
        $staff = $this->makeUser('Consultant');

        $this->actingAs($staff)
            ->get(route('news.show', ['slug' => $news->slug]))
            ->assertOk();
    }
}
