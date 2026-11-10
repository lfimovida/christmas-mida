<?php

namespace Tests\Feature;

use App\Models\BankContact;
use App\Models\News;
use App\Models\RealEstateStatistic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100643. A regra `image` sozinha aceita SVG, e estes ficheiros vão para o
 * disco PÚBLICO (mesma origem, servidos como image/svg+xml): um SVG com
 * <script> é XSS guardado. As sete regras têm de listar só tipos raster.
 */
class PublicDiskUploadsRejectSvgTest extends TestCase
{
    use RefreshDatabase;

    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('public');
        foreach (['CEO', 'RealEstateAgent'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> nome => [role, campo, rota] */
    public static function endpoints(): array
    {
        return [
            'estatística (criar)' => ['RealEstateAgent', 'image', 'stat.store'],
            'estatística (editar)' => ['RealEstateAgent', 'image', 'stat.update'],
            'banco (criar)' => ['CEO', 'logo', 'bank.store'],
            'banco (editar)' => ['CEO', 'logo', 'bank.update'],
            'notícia (criar)' => ['CEO', 'image', 'news.store'],
            'notícia (editar)' => ['CEO', 'image', 'news.update'],
            'manual (imagem)' => ['CEO', 'image', 'manual.image'],
        ];
    }

    private function send(string $role, string $field, string $key, UploadedFile $file)
    {
        $actor = $this->makeUser($role);
        $payload = [$field => $file];

        switch ($key) {
            case 'stat.store':
                return $this->actingAs($actor)->post(route('admin.real-estate.statistics.store'), $payload + ['text' => 'x', 'order' => 1]);
            case 'stat.update':
                $stat = RealEstateStatistic::create(['text' => 'x', 'order' => 1, 'is_active' => true]);

                return $this->actingAs($actor)->put(route('admin.real-estate.statistics.update', $stat->id), $payload + ['text' => 'x', 'order' => 1]);
            case 'bank.store':
                return $this->actingAs($actor)->post(route('bancos-mutuantes.store'), $payload + ['bank_name' => 'Banco Teste']);
            case 'bank.update':
                $bank = BankContact::create(['bank_name' => 'Banco Teste']);

                return $this->actingAs($actor)->post(route('bancos-mutuantes.update', $bank->id), $payload + ['_method' => 'patch', 'bank_name' => 'Banco Teste']);
            case 'news.store':
                return $this->actingAs($actor)->post(route('news.store'), $payload + ['title' => 'T', 'content' => 'C']);
            case 'news.update':
                $news = News::create(['title' => 'T', 'content' => 'C', 'excerpt' => 'E', 'published' => false, 'is_public' => false, 'slug' => 't']);

                return $this->actingAs($actor)->post(route('news.update', $news->id), $payload + ['_method' => 'patch', 'title' => 'T', 'content' => 'C']);
            case 'manual.image':
                return $this->actingAs($actor)->post(route('admin.manual.images.upload'), $payload);
        }
    }

    #[DataProvider('endpoints')]
    public function test_an_svg_is_refused(string $role, string $field, string $key): void
    {
        $svg = UploadedFile::fake()->createWithContent('x.svg', self::SVG);

        $this->send($role, $field, $key, $svg)->assertSessionHasErrors($field);

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    #[DataProvider('endpoints')]
    public function test_a_png_still_passes_validation(string $role, string $field, string $key): void
    {
        $this->send($role, $field, $key, UploadedFile::fake()->image('x.png', 20, 20))
            ->assertSessionDoesntHaveErrors($field);
    }
}
