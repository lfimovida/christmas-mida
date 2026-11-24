<?php

namespace Tests\Feature;

use App\Support\Features;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LF-1683 — a banda escura da Plataforma 2.0 só aparece com
 * PLATFORM_V2_SHELL_ENABLED ligada. Ausente, vazia (o caso da Coolify) ou
 * `false` → desligada no helper e na prop Inertia `features.platformV2Shell`
 * (o AuthenticatedLayout lê-a): o cabeçalho de hoje para todos.
 * Mesmo padrão do ExperimentalFlagTest (as três formas da variável).
 */
class PlatformV2ShellFlagTest extends TestCase
{
    private const KEY = 'PLATFORM_V2_SHELL_ENABLED';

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

        $this->assertSame($expected, Features::platformV2Shell());
        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('features.platformV2Shell', $expected));
    }

    public function test_the_flag_does_not_touch_the_experimental_flag(): void
    {
        $this->bootWithEnv('true');

        $this->assertTrue(Features::platformV2Shell());
        $this->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page->where('features.experimental', Features::experimental()));
    }
}
