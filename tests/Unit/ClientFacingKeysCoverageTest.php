<?php

namespace Tests\Unit;

use App\Models\EmailNotificationType;
use PHPUnit\Framework\TestCase;

/**
 * LF-100152 — EmailNotificationType::CLIENT_FACING_KEYS é a lista dos tipos
 * que o código chama com um endereço externo no 4.º argumento de
 * EmailNotificationService::send(). A página bloqueia e o runtime protege
 * SÓ os tipos desta lista; um send() novo com $dynamicEmail cuja chave não
 * esteja aqui fica outra vez exposto ao envio só-para-staff em silêncio — e
 * nada mais avisaria. Este teste deriva a lista do código e exige que sejam
 * iguais, nos dois sentidos.
 *
 * Não precisa de base de dados: lê os ficheiros de app/.
 */
class ClientFacingKeysCoverageTest extends TestCase
{
    public function test_client_facing_keys_match_every_send_call_with_a_dynamic_email(): void
    {
        $fromCode = $this->keysSentWithDynamicEmail();
        $declared = EmailNotificationType::CLIENT_FACING_KEYS;

        sort($fromCode);
        $declaredSorted = $declared;
        sort($declaredSorted);

        $this->assertSame(
            [],
            array_values(array_diff($fromCode, $declared)),
            'Há chamadas EmailNotificationService::send() com $dynamicEmail cujo tipo NÃO está em CLIENT_FACING_KEYS — '
            . 'a página e o runtime não protegem esses tipos (LF-100152). Acrescente-os à lista.'
        );

        $this->assertSame(
            [],
            array_values(array_diff($declared, $fromCode)),
            'Há tipos em CLIENT_FACING_KEYS que nenhum send() chama com $dynamicEmail — '
            . 'a página bloqueava o campo form_email num tipo que o código não serve com o cliente.'
        );

        $this->assertSame($declaredSorted, $fromCode);
        $this->assertSame(count($declared), count(array_unique($declared)), 'Sem chaves repetidas.');
    }

    /**
     * Percorre app/ e devolve as chaves (literais) de cada chamada
     * EmailNotificationService::send(...) cujo 4.º argumento existe e não é
     * literalmente null. Faz o emparelhamento de parênteses à mão para
     * apanhar chamadas multi-linha; ignora linhas comentadas.
     *
     * @return string[]
     */
    private function keysSentWithDynamicEmail(): array
    {
        $keys = [];
        $root = dirname(__DIR__, 2) . '/app';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $src = file_get_contents($file->getPathname());
            $needle = 'EmailNotificationService::send(';
            $off = 0;
            while (($p = strpos($src, $needle, $off)) !== false) {
                $lineStart = (int) strrpos(substr($src, 0, $p), "\n");
                $lineText = substr($src, $lineStart + 1, $p - $lineStart - 1);
                $args = $this->arguments($src, $p + strlen($needle), $end);
                $off = $end;

                if (str_contains($lineText, '//') || str_contains($lineText, '*')) {
                    continue; // comentário ou docblock
                }
                if (!isset($args[3]) || strtolower($args[3]) === 'null') {
                    continue;
                }
                $key = $this->literalKey($args[0], $src);
                if ($key === null) {
                    $this->fail("Chave de notificação não literal em {$file->getPathname()}: {$args[0]}");
                }
                $keys[$key] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * A chave como texto: literal, ou `self::X`/`static::X` resolvida contra a
     * classe do próprio ficheiro (ex.: RealEstateOwnerReminderService::TYPE_KEY).
     */
    private function literalKey(string $arg, string $src): ?string
    {
        if (preg_match("/^['\"]([a-z0-9_]+)['\"]$/", $arg, $m)) {
            return $m[1];
        }
        if (preg_match('/^(?:self|static)::([A-Z][A-Z0-9_]*)$/', $arg, $m)
            && preg_match('/^namespace\s+([^;]+);/m', $src, $ns)
            && preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $src, $cls)) {
            $value = constant($ns[1] . '\\' . $cls[1] . '::' . $m[1]);

            return is_string($value) && preg_match('/^[a-z0-9_]+$/', $value) ? $value : null;
        }

        return null;
    }

    /** @return string[] argumentos de topo, já sem espaços à volta */
    private function arguments(string $src, int $start, ?int &$end): array
    {
        $depth = 1;
        $i = $start;
        $args = [];
        $cur = '';
        $inStr = null;
        $len = strlen($src);

        while ($i < $len && $depth > 0) {
            $c = $src[$i];
            if ($inStr !== null) {
                if ($c === '\\') {
                    $cur .= $c . ($src[$i + 1] ?? '');
                    $i += 2;
                    continue;
                }
                if ($c === $inStr) {
                    $inStr = null;
                }
                $cur .= $c;
                $i++;
                continue;
            }
            // Comentários dentro da chamada (um apóstrofo num «// someone's»
            // não é uma string): salta-os.
            if ($c === '/' && ($src[$i + 1] ?? '') === '/') {
                $nl = strpos($src, "\n", $i);
                $i = $nl === false ? $len : $nl + 1;
                continue;
            }
            if ($c === '/' && ($src[$i + 1] ?? '') === '*') {
                $close = strpos($src, '*/', $i + 2);
                $i = $close === false ? $len : $close + 2;
                continue;
            }
            if ($c === "'" || $c === '"') {
                $inStr = $c;
                $cur .= $c;
                $i++;
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
            if ($c === ',' && $depth === 1) {
                $args[] = trim($cur);
                $cur = '';
                $i++;
                continue;
            }
            $cur .= $c;
            $i++;
        }

        if (trim($cur) !== '') {
            $args[] = trim($cur);
        }
        $end = $i;

        return $args;
    }
}
