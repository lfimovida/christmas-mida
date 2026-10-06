<?php

namespace Tests\Feature;

use App\Support\Features;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LF-100260 — a flag «experimental» vem SÓ de EXPERIMENTAL_FEATURES: ausente,
 * vazia (o caso da Coolify) ou `false` → desligada, no helper e na prop
 * Inertia; `true` → ligada nos dois. O helper e a prop partilhada nunca
 * divergem porque a prop é o helper.
 */
class ExperimentalFlagTest extends TestCase
{
    private const KEY = 'EXPERIMENTAL_FEATURES';

    protected function setUp(): void
    {
        parent::setUp();
        $this->forgetEnv();
    }

    protected function tearDown(): void
    {
        $this->forgetEnv();
        parent::tearDown();
    }

    /**
     * O repositório de env do Laravel lê $_SERVER antes de $_ENV antes de
     * putenv — um valor deixado numa forma ganha ao que se escreve noutra
     * (a mesma armadilha que faz o <env force> do PHPUnit perder para
     * $_SERVER). Por isso limpam-se sempre as três.
     */
    private function forgetEnv(): void
    {
        unset($_ENV[self::KEY], $_SERVER[self::KEY]);
        putenv(self::KEY);
    }

    /**
     * Define a variável nas três formas (null = por definir) e volta a avaliar
     * config/features.php — o mesmo caminho que o arranque faz, com o mesmo
     * EnvDefault — para que o helper e a prop reflitam o valor.
     */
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

    private function assertSharedFlagIs(bool $expected): void
    {
        // /login é Inertia sem autenticação: a prop `features` é partilhada
        // em todas as páginas, também nas públicas.
        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('features.experimental', $expected));
    }

    public function test_unset_variable_is_off_in_helper_and_shared_prop(): void
    {
        $this->bootWithEnv(null);

        $this->assertFalse(getenv(self::KEY), 'pré-condição: a variável não existe');
        $this->assertFalse(config('features.experimental'));
        $this->assertFalse(Features::experimental());
        $this->assertSharedFlagIs(false);
    }

    /** O caso da Coolify: `KEY: ${KEY}` com a variável por definir chega como "". */
    public function test_empty_variable_is_off(): void
    {
        $this->bootWithEnv('');

        $this->assertSame('', getenv(self::KEY), 'pré-condição: a variável existe e está vazia');
        $this->assertFalse(Features::experimental());
        $this->assertSharedFlagIs(false);
    }

    public function test_false_is_off_in_helper_and_shared_prop(): void
    {
        $this->bootWithEnv('false');

        $this->assertFalse(Features::experimental());
        $this->assertSharedFlagIs(false);
    }

    public function test_true_is_on_in_helper_and_shared_prop(): void
    {
        $this->bootWithEnv('true');

        $this->assertTrue(config('features.experimental'));
        $this->assertTrue(Features::experimental());
        $this->assertSharedFlagIs(true);
    }

    #[DataProvider('onValues')]
    public function test_accepted_truthy_spellings_turn_it_on(string $raw): void
    {
        $this->bootWithEnv($raw);

        $this->assertTrue(Features::experimental(), "«{$raw}» devia ligar a flag");
    }

    public static function onValues(): array
    {
        return [
            'true' => ['true'],
            'TRUE' => ['TRUE'],
            '(true)' => ['(true)'],
            '1' => ['1'],
            'on' => ['on'],
            'yes' => ['yes'],
        ];
    }

    /** Tudo o que não é um «sim» inequívoco é «não» — inclusive lixo. */
    #[DataProvider('offValues')]
    public function test_anything_else_keeps_it_off(string $raw): void
    {
        $this->bootWithEnv($raw);

        $this->assertFalse(Features::experimental(), "«{$raw}» não devia ligar a flag");
    }

    public static function offValues(): array
    {
        return [
            'false' => ['false'],
            '(false)' => ['(false)'],
            '0' => ['0'],
            'off' => ['off'],
            'no' => ['no'],
            'null' => ['null'],
            '(empty)' => ['(empty)'],
            'só espaços' => ['  '],
            'lixo' => ['banana'],
        ];
    }
}
