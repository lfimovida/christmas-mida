<?php

namespace Tests\Unit;

use App\Support\EnvDefault;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * LF-100120 — "" conta como não definida; tudo o resto sai como do env().
 */
class EnvDefaultTest extends TestCase
{
    private const KEY = 'LF_ENVDEFAULT_TEST_VALUE';

    protected function tearDown(): void
    {
        putenv(self::KEY);
        parent::tearDown();
    }

    public function test_unset_variable_gives_the_default(): void
    {
        putenv(self::KEY);

        $this->assertSame('/bin/gs', EnvDefault::get(self::KEY, '/bin/gs'));
        $this->assertNull(EnvDefault::get(self::KEY));
    }

    /** O caso do Coolify: `KEY: ${KEY}` com a variável por definir chega como "". */
    public function test_empty_variable_gives_the_default(): void
    {
        putenv(self::KEY.'=');

        $this->assertSame('', getenv(self::KEY), 'pré-condição: a variável existe e está vazia');
        $this->assertSame('/bin/gs', EnvDefault::get(self::KEY, '/bin/gs'));
        $this->assertSame(480, EnvDefault::get(self::KEY, 480));
        $this->assertTrue(EnvDefault::get(self::KEY, true));
    }

    public function test_closure_default_is_only_evaluated_when_needed(): void
    {
        putenv(self::KEY.'=');
        $this->assertSame('lazy', EnvDefault::get(self::KEY, fn () => 'lazy'));

        putenv(self::KEY.'=set');
        $this->assertSame('set', EnvDefault::get(self::KEY, function () {
            $this->fail('O default não devia ser avaliado com a variável definida.');
        }));
    }

    /**
     * Valores definidos de propósito saem exatamente como do env() — incluindo os
     * falsy, que um `?:` trocaria pelo default.
     */
    #[DataProvider('explicitValues')]
    public function test_explicit_values_are_returned_like_env(string $raw, mixed $expected): void
    {
        putenv(self::KEY.'='.$raw);

        $this->assertSame($expected, EnvDefault::get(self::KEY, 'default'));
        $this->assertSame(env(self::KEY, 'default'), EnvDefault::get(self::KEY, 'default'));
    }

    public static function explicitValues(): array
    {
        return [
            'texto' => ['/usr/bin/gs', '/usr/bin/gs'],
            'false' => ['false', false],
            '(false)' => ['(false)', false],
            'true' => ['true', true],
            '"0"' => ['0', '0'],
            'null' => ['null', null],
            '(empty) = vazio explícito' => ['(empty)', ''],
            'só espaços' => ['  ', '  '],
            'entre aspas' => ['"[TESTE] "', '[TESTE] '],
        ];
    }
}
