<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\Mida\MidaSystemPrompt;
use App\Support\MidaHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1737 item 3 — «História da Mida»: um texto da empresa (até 2000
 * caracteres) e uma fotografia, editados em Admin pelo CEO e pelo SuperAdmin.
 * Construído agora, preenchido depois do jantar. Com texto, entra no prompt de
 * toda a gente que usa a Mida, ao lado da origem, e só é contado quando lhe
 * perguntam. A fotografia fica num disco privado e só sai por uma rota que
 * verifica quem pede.
 */
class MidaHistorySettingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        foreach (['CEO', 'SuperAdmin', 'Consultant', 'MarketingDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        config(['services.mida.enabled' => true]);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /** A recusa da app: 403, ou (num GET de página) de volta à homepage com o erro. */
    private function assertRefused(\Illuminate\Testing\TestResponse $response): void
    {
        if ($response->status() === 403) {
            $this->assertTrue(true);

            return;
        }
        $this->assertTrue($response->isRedirect(route('homepage')), 'Esperava uma recusa, recebi '.$response->status().'.');
        $response->assertSessionHas('error');
    }

    private function prompt(User $user): string
    {
        return MidaSystemPrompt::build($user, []);
    }

    // ------------------------------------------------------------ who edits --

    public function test_ceo_and_superadmin_open_and_save_the_setting(): void
    {
        foreach (['CEO', 'SuperAdmin'] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->get('/admin/mida/historia')->assertOk()
                ->assertInertia(fn ($page) => $page->component('Admin/Mida/Historia')->has('text')->has('hasPhoto'));
            $this->actingAs($user)->post('/admin/mida/historia', ['text' => "Texto do {$role}"])->assertRedirect();
            $this->assertSame("Texto do {$role}", MidaHistory::text());
        }
    }

    public function test_other_roles_can_neither_open_nor_save_it(): void
    {
        foreach (['Consultant', 'MarketingDirector'] as $role) {
            $user = $this->user($role);
            $this->assertRefused($this->actingAs($user)->get('/admin/mida/historia'));
            $this->assertRefused($this->actingAs($user)->post('/admin/mida/historia', ['text' => 'intruso']));
        }
        $this->assertSame('', MidaHistory::text());
    }

    // ------------------------------------------------------------ validation --

    public function test_the_text_is_capped_at_2000_characters(): void
    {
        $ceo = $this->user('CEO');

        $this->actingAs($ceo)->post('/admin/mida/historia', ['text' => str_repeat('é', 2001)])->assertSessionHasErrors('text');
        $this->assertSame('', MidaHistory::text());

        $this->actingAs($ceo)->post('/admin/mida/historia', ['text' => str_repeat('é', 2000)])->assertSessionHasNoErrors();
        $this->assertSame(2000, mb_strlen(MidaHistory::text()));
    }

    public function test_the_photo_must_be_a_small_raster_image(): void
    {
        $ceo = $this->user('CEO');

        foreach ([
            UploadedFile::fake()->create('equipa.pdf', 100, 'application/pdf'),
            UploadedFile::fake()->create('equipa.svg', 10, 'image/svg+xml'),
            UploadedFile::fake()->image('equipa.png')->size(6000),
        ] as $file) {
            $this->actingAs($ceo)->post('/admin/mida/historia', ['text' => 'x', 'photo' => $file])->assertSessionHasErrors('photo');
        }
        $this->assertFalse(MidaHistory::hasPhoto());
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->actingAs($ceo)->post('/admin/mida/historia', ['text' => 'x', 'photo' => UploadedFile::fake()->image('equipa.jpg', 800, 600)])
            ->assertSessionHasNoErrors();
        $this->assertTrue(MidaHistory::hasPhoto());
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_a_new_photo_replaces_the_old_file_and_remove_deletes_it(): void
    {
        $ceo = $this->user('CEO');
        $this->actingAs($ceo)->post('/admin/mida/historia', ['text' => 'x', 'photo' => UploadedFile::fake()->image('a.jpg')]);
        $first = MidaHistory::photoPath();
        $this->actingAs($ceo)->post('/admin/mida/historia', ['text' => 'x', 'photo' => UploadedFile::fake()->image('b.png')]);

        $this->assertNotSame($first, MidaHistory::photoPath());
        $this->assertSame([MidaHistory::photoPath()], Storage::disk('local')->allFiles());

        // Só o texto: a fotografia fica.
        $this->actingAs($ceo)->post('/admin/mida/historia', ['text' => 'y']);
        $this->assertTrue(MidaHistory::hasPhoto());

        $this->actingAs($ceo)->post('/admin/mida/historia', ['text' => 'y', 'remove_photo' => '1']);
        $this->assertFalse(MidaHistory::hasPhoto());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    // ---------------------------------------------------------------- prompt --

    public function test_the_prompt_carries_the_history_only_when_there_is_text(): void
    {
        $consultant = $this->user('Consultant');

        $this->assertStringNotContainsString(MidaHistory::PROMPT_MARKER, $this->prompt($consultant));

        GeneralSetting::updateOrCreate(['key' => MidaHistory::TEXT_KEY], ['value' => '   ', 'type' => 'string']);
        $this->assertStringNotContainsString(MidaHistory::PROMPT_MARKER, $this->prompt($consultant));

        GeneralSetting::updateOrCreate(['key' => MidaHistory::TEXT_KEY], ['value' => 'No jantar de Natal de 2026 conheci a equipa no Pinhão.', 'type' => 'string']);
        $prompt = $this->prompt($consultant);
        $this->assertStringContainsString(MidaHistory::PROMPT_MARKER, $prompt);
        $this->assertStringContainsString('conheci a equipa no Pinhão', $prompt);
        $this->assertStringContainsString('nunca espontaneamente', $prompt);
        // Sem fotografia, não promete nenhuma.
        $this->assertStringNotContainsString('/mida/historia/foto', $prompt);
    }

    public function test_with_a_photo_the_prompt_gives_its_link(): void
    {
        $ceo = $this->user('CEO');
        $this->actingAs($ceo)->post('/admin/mida/historia', ['text' => 'O dia do jantar.', 'photo' => UploadedFile::fake()->image('a.jpg')]);

        $this->assertStringContainsString(route('mida.history.photo'), $this->prompt($this->user('Consultant')));
    }

    // ----------------------------------------------------------------- photo --

    public function test_the_photo_is_served_to_mida_users_and_refused_to_others(): void
    {
        $ceo = $this->user('CEO');
        $this->actingAs($ceo)->get('/mida/historia/foto')->assertNotFound();
        $this->actingAs($ceo)->post('/admin/mida/historia', ['text' => 'x', 'photo' => UploadedFile::fake()->image('a.jpg')]);

        $response = $this->actingAs($ceo)->get('/mida/historia/foto')->assertOk();
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        // A Consultant does not see Mida with the default list.
        $this->actingAs($this->user('Consultant'))->get('/mida/historia/foto')->assertNotFound();

        config(['services.mida.enabled' => false]);
        $this->actingAs($ceo)->get('/mida/historia/foto')->assertNotFound();

        auth()->logout();
        $this->get('/mida/historia/foto')->assertRedirect();
    }
}
