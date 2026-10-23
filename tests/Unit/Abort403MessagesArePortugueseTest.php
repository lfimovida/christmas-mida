<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * LF-100226: a aplicação é em pt-PT, por isso nenhuma mensagem de recusa
 * `abort(403, '…')` / `abort_if|abort_unless(…, 403, '…')` pode estar em inglês.
 * Falha se uma reaparecer em app/.
 */
class Abort403MessagesArePortugueseTest extends TestCase
{
    private const ENGLISH_WORDS = [
        'only', 'you', 'your', 'cannot', 'can', 'the', 'to', 'this', 'that', 'permission',
        'access', 'denied', 'unauthorized', 'forbidden', 'not', 'allowed', 'already', 'has',
        'delete', 'edit', 'view', 'role', 'users', 'user', 'own', 'from', 'team', 'page',
    ];

    public function test_no_abort_403_message_in_app_is_in_english(): void
    {
        $root = dirname(__DIR__, 2).'/app';
        $offenders = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            $pattern = '/abort(?:_if|_unless)?\s*\((?:[^;]*?,\s*)?403\s*,\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s';
            if (! preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($matches[2] as [$message, $offset]) {
                $words = preg_split('/[^a-zA-Z]+/', mb_strtolower($message), -1, PREG_SPLIT_NO_EMPTY);
                $hits = array_values(array_intersect($words, self::ENGLISH_WORDS));
                if ($hits !== []) {
                    $line = substr_count(substr($code, 0, $offset), "\n") + 1;
                    $offenders[] = str_replace($root.'/', 'app/', $file->getPathname())
                        .':'.$line.' «'.$message.'» ('.implode(', ', $hits).')';
                }
            }
        }

        $this->assertSame([], $offenders, "Mensagens abort(403) em inglês:\n".implode("\n", $offenders));
    }

    public function test_the_guard_detects_english_messages(): void
    {
        $pattern = '/abort(?:_if|_unless)?\s*\((?:[^;]*?,\s*)?403\s*,\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s';
        $this->assertSame(1, preg_match($pattern, "abort(403, 'Only CEO can delete');", $m));
        $this->assertSame('Only CEO can delete', $m[2]);
        $this->assertSame(1, preg_match($pattern, "abort_if(\$x, 403, 'Only CEO');", $m));
    }
}
