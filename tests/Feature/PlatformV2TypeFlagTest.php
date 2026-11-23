<?php

namespace Tests\Feature;

use App\Support\Features;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LF-1681 — a letra Geist da Plataforma 2.0 só entra com
 * PLATFORM_V2_TYPE_ENABLED ligada. Ausente, vazia (o caso da Coolify), `false`
 * ou lixo → desligada no helper, na prop Inertia `features.platformV2Type` e
 * no HTML do servidor: o <html> não leva data-type="v2", que é o único
 * seletor que liga a Geist em app.css. Mesmo padrão do PlatformV2ShellFlagTest.
 */
class PlatformV2TypeFlagTest extends TestCase
{
    private const KEY = 'PLATFORM_V2_TYPE_ENABLED';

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
            'por definir' => [null, false],
            'vazia (Coolify)' => ['', false],
            'false' => ['false', false],
            'lixo' => ['talvez', false],
            'true' => ['true', true],
            '1' => ['1', true],
        ];
    }

    #[DataProvider('values')]
    public function test_the_flag_follows_the_variable_in_helper_and_shared_prop(?string $raw, bool $expected): void
    {
        $this->bootWithEnv($raw);

        $this->assertSame($expected, Features::platformV2Type());
        $response = $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('features.platformV2Type', $expected));

        $html = $response->getContent();
        $this->assertMatchesRegularExpression('/<html lang="pt-PT"[^>]*>/', $html);
        $this->assertSame($expected, str_contains($html, '<html lang="pt-PT" data-type="v2">'));
        if (! $expected) {
            $this->assertStringContainsString('<html lang="pt-PT">', $html);
        }
    }

    public function test_the_flag_does_not_touch_the_other_2_0_flags(): void
    {
        $this->bootWithEnv('true');

        $this->assertTrue(Features::platformV2Type());
        $this->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('features.experimental', Features::experimental())
                ->where('features.platformV2Shell', Features::platformV2Shell()));
    }
}
