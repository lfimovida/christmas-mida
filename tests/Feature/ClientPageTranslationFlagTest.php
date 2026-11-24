<?php

namespace Tests\Feature;

use App\Support\Features;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LF-1814 — o seletor de língua das páginas do cliente só aparece com
 * CLIENT_PAGE_TRANSLATION. Ausente, vazia (o caso da Coolify) ou com línguas
 * que não existem → lista vazia no helper e na prop Inertia
 * `features.clientPageLanguages`: a página fica em português, sem seletor.
 * Mesmo padrão do PlatformV2ShellFlagTest (as formas da variável).
 */
class ClientPageTranslationFlagTest extends TestCase
{
    private const KEY = 'CLIENT_PAGE_TRANSLATION';

    protected function setUp(): void
    {
        parent::setUp();
        $this->forgetEnv();
    }

    protected function tearDown(): void
    {
        $this->forgetEnv();
        config()->set('features', require config_path('features.php'));
        parent::tearDown();
    }

    private function forgetEnv(): void
    {
        unset($_ENV[self::KEY], $_SERVER[self::KEY]);
        putenv(self::KEY);
    }

    private function bootWithEnv(?string $raw): void
    {
        $this->forgetEnv();
        if ($raw !== null) {
            $_ENV[self::KEY] = $raw;
            $_SERVER[self::KEY] = $raw;
            putenv(self::KEY.'='.$raw);
        }
        config()->set('features', require config_path('features.php'));
    }

    public static function values(): array
    {
        return [
            'por definir' => [null, []],
            'vazia (Coolify)' => ['', []],
            'língua que não existe' => ['fr', []],
            'lixo' => ['true', []],
            'en' => ['en', ['en']],
            'EN com espaços e repetida' => [' EN , en ', ['en']],
            'pt não conta (é o original)' => ['pt,en', ['en']],
        ];
    }

    #[DataProvider('values')]
    public function test_the_list_follows_the_variable_in_helper_and_shared_prop(?string $raw, array $expected): void
    {
        $this->bootWithEnv($raw);

        $this->assertSame($expected, Features::clientPageLanguages());
        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('features.clientPageLanguages', $expected));
    }

    public function test_the_flag_does_not_touch_the_other_flags(): void
    {
        $this->bootWithEnv('en');

        $this->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('features.experimental', Features::experimental())
                ->where('features.platformV2Shell', Features::platformV2Shell()));
    }
}
