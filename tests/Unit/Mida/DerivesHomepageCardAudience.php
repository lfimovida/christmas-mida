<?php

namespace Tests\Unit\Mida;

/**
 * Deriva de que homepages um cartão é desenhado, seguindo os imports JSX:
 * Pages/Homepage/<Role>.jsx → … → o componente do cartão.
 *
 * Partilhado pelos testes que comparam uma lista de papéis escrita à mão
 * (Mida / props partilhadas) com a árvore de componentes. A classe que o usa
 * declara `$card` (caminho do cartão, ex.: 'ResponsibilityCards/LeadCenter'),
 * `$conditional`, `$renderers`, a constante RESPONSIBILITIES e `repo()`.
 * Os limites (o que a derivação NÃO vê) estão em MidaLeadCentreAudienceTest.
 */
trait DerivesHomepageCardAudience
{
    /** @return list<string> */
    private function responsibilityFiles(): array
    {
        $files = [];
        $directory = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::repo(self::RESPONSIBILITIES)));
        foreach ($directory as $file) {
            if ($file->isFile() && $file->getExtension() === 'jsx') {
                $files[] = (string) $file->getRealPath();
            }
        }

        return $files;
    }

    /**
     * Um ficheiro mostra o cartão se o importa e o usa como tag, ou se algum dos
     * seus imports locais o fizer. `$seen` corta ciclos de import.
     */
    private function rendersTheCard(string $file, array &$seen = []): bool
    {
        $real = realpath($file);
        if ($real === false || isset($seen[$real])) {
            return in_array($real, $this->renderers, true);
        }
        $seen[$real] = true;

        $source = (string) file_get_contents($real);
        preg_match_all('/import\s+(\w+)[^;]*?from\s+["\']([^"\']+)["\']/', $source, $imports, PREG_SET_ORDER);
        foreach ($imports as [, $local, $path]) {
            $target = $this->resolve($path, $real);
            if ($target === null) {
                continue;   // pacote npm, não um componente nosso
            }
            if (str_ends_with($path, $this->card)) {
                $uses = $this->tagUsage($source, $local);
                if ($uses === 'conditional' && !in_array($real, $this->conditional, true)) {
                    $this->conditional[] = $real;
                }
                if ($uses === 'plain') {
                    if (!in_array($real, $this->renderers, true)) {
                        $this->renderers[] = $real;
                    }

                    return true;
                }

                continue;
            }
            if ($this->rendersTheCard($target, $seen)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Como é que a tag aparece no ficheiro: incondicional, só atrás de uma
     * condição na mesma expressão JSX, ou de todo.
     *
     * `{userRole !== 'X' && <LeadCenterCard />}` mantinha a derivação a dizer
     * «mostra» enquanto a plataforma já escondia o cartão — o defeito M1 de
     * volta, invisível. A derivação não sabe avaliar a condição; o que pode
     * fazer é recusar-se a adivinhar e falhar alto.
     *
     * @return 'plain'|'conditional'|'none'
     */
    private function tagUsage(string $source, string $local): string
    {
        if (!preg_match_all('/(.{0,160})<' . preg_quote($local, '/') . '\b/s', $source, $matches, PREG_SET_ORDER)) {
            return 'none';
        }
        foreach ($matches as [, $before]) {
            if (!preg_match('/(?:&&|\|\||\?|:)\s*$/', $before)) {
                return 'plain';
            }
        }

        return 'conditional';
    }

    /** Resolve um import `@/…` ou relativo para um ficheiro do repositório. */
    private function resolve(string $path, string $from): ?string
    {
        if (str_starts_with($path, '@/')) {
            $base = self::repo('resources/js/' . substr($path, 2));
        } elseif (str_starts_with($path, '.')) {
            $base = dirname($from) . '/' . $path;
        } else {
            return null;
        }

        foreach ([$base, $base . '.jsx', $base . '.js', $base . '/index.jsx'] as $candidate) {
            if (is_file($candidate)) {
                return (string) realpath($candidate);
            }
        }

        return null;
    }
}
