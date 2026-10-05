<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * LF-100161 — env() só em config/.
 *
 * Com `php artisan config:cache` o Laravel não carrega o ambiente e um env() fora
 * de config/ devolve null (o default, se houver) — sem erro. Também é aí que o
 * vazio do Coolify fica fora do alcance do ComposeEnvDefaultsTest. Lê-se config().
 *
 * bootstrap/app.php fica de fora: corre enquanto o próprio arranque é montado,
 * antes de a configuração existir.
 */
class NoEnvOutsideConfigTest extends TestCase
{
    private const DIRECTORIES = ['app', 'routes', 'database', 'resources/views'];

    public function test_env_is_only_called_from_config(): void
    {
        $base = dirname(__DIR__, 2);
        $offenders = [];

        foreach (self::DIRECTORIES as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$base}/{$directory}"));

            foreach ($files as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $relative = substr($file->getPathname(), strlen($base) + 1);
                foreach (self::envCallLines(file_get_contents($file->getPathname())) as $line) {
                    $offenders[] = "{$relative}:{$line}";
                }
            }
        }

        $this->assertSame([], $offenders, "env() fora de config/ — mover para config/ e ler com config():\n".implode("\n", $offenders));
    }

    /** Linhas com uma chamada à função global env() (não métodos, não comentários). */
    private static function envCallLines(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));

        $lines = [];
        foreach ($tokens as $i => $token) {
            if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                || strtolower(ltrim($token[1], '\\')) !== 'env' || ($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }

            $previous = $tokens[$i - 1] ?? null;
            if (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) {
                continue;
            }

            $lines[] = $token[2];
        }

        // Blade: `{{ env('X') }}` e afins ficam fora dos tokens PHP.
        if (str_contains($source, '{{') || str_contains($source, '@')) {
            foreach (preg_split('/\R/', $source) as $n => $text) {
                if (preg_match('/(?<![\w>:$\\\\])env\s*\(/', $text) && ! in_array($n + 1, $lines, true)
                    && ! preg_match('/^\s*(\/\/|\*|#)/', $text)) {
                    $lines[] = $n + 1;
                }
            }
        }

        return array_values(array_unique($lines));
    }
}
