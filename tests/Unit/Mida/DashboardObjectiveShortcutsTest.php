<?php

namespace Tests\Unit\Mida;

use App\Support\DashboardObjectiveShortcuts;
use PHPUnit\Framework\TestCase;

/**
 * LF-100271 — DashboardObjectiveShortcuts::ROLES_WITHOUT_AT_RISK_DEFAULT é escrita
 * à mão; este teste recalcula-a a partir da árvore do /painel:
 * Pages/Dashboard/Index.jsx (`role === "X" && <Componente`) → imports →
 * ficheiros cujo <NavigatePerObjective> lista "at-risk". Um papel sem ramo
 * próprio cai no ramo por omissão (o ConsultantDashboard).
 *
 * NÃO APANHA um separador escondido por uma condição dentro do componente do
 * papel, nem um redireccionamento do DashboardController (config
 * lf.role_reference) para um painel com atalhos diferentes. Hoje os três
 * papéis redirigidos (Direção Financeira, Coordenação Administrativa, Gestão de
 * Crédito) são exactamente os três sem o atalho.
 */
class DashboardObjectiveShortcutsTest extends TestCase
{
    private static function repo(string $path): string
    {
        return dirname(__DIR__, 3) . '/' . $path;
    }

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

    /** @return list<string> todos os ficheiros alcançáveis por imports */
    private function reach(string $file, array &$seen = []): array
    {
        if (isset($seen[$file])) {
            return [];
        }
        $seen[$file] = true;
        $out = [$file];
        preg_match_all('/import\s+\w+[^;]*?from\s+["\']([^"\']+)["\']/', (string) file_get_contents($file), $m);
        foreach ($m[1] as $path) {
            if ($target = $this->resolve($path, $file)) {
                $out = [...$out, ...$this->reach($target, $seen)];
            }
        }

        return $out;
    }

    /** O ficheiro desenha o «Navegar por objetivo» com esta chave nas listas? */
    private function offersKey(string $file, string $key): bool
    {
        $source = (string) file_get_contents($file);

        return str_contains($source, '<NavigatePerObjective') && str_contains($source, '"' . $key . '"');
    }

    /** @return array<string, bool> papel (ou «*» para o ramo por omissão) → tem o atalho */
    private function derive(string $key): array
    {
        $index = self::repo('resources/js/Pages/Dashboard/Index.jsx');
        $source = (string) file_get_contents($index);
        preg_match_all('/import\s+(\w+)\s+from\s+["\']([^"\']+)["\']/', $source, $imports, PREG_SET_ORDER);
        $components = [];
        foreach ($imports as [, $local, $path]) {
            $components[$local] = $this->resolve($path, $index);
        }
        preg_match_all('/role\s*===?\s*"(\w+)"\s*&&\s*\(\s*<(\w+)/', $source, $branches, PREG_SET_ORDER);
        $this->assertNotEmpty($branches, 'A derivação não encontrou nenhum ramo por papel em Dashboard/Index.jsx.');
        // O ramo por omissão: `!["…"].includes(role) && ( <Componente`.
        $this->assertSame(1, preg_match('/\.includes\(role\)\s*&&\s*\(\s*<(\w+)/', $source, $default));

        $result = [];
        foreach ([...array_map(fn ($b) => [$b[1], $b[2]], $branches), ['*', $default[1]]] as [$role, $component]) {
            $this->assertNotNull($components[$component] ?? null, $component);
            $result[$role] = (bool) array_filter($this->reach($components[$component]), fn ($f) => $this->offersKey($f, $key));
        }

        return $result;
    }

    public function test_the_roles_without_the_at_risk_shortcut_are_derived_from_the_dashboard_tree(): void
    {
        $derived = $this->derive('at-risk');
        // Âncoras positivas: o Consultant e o ramo por omissão têm o atalho.
        $this->assertTrue($derived['Consultant']);
        $this->assertTrue($derived['*']);

        $without = array_keys(array_filter($derived, fn ($has) => ! $has));
        sort($without);
        $expected = DashboardObjectiveShortcuts::ROLES_WITHOUT_AT_RISK_DEFAULT;
        sort($expected);
        $this->assertSame($expected, $without, 'Os papéis sem «Apólices em Risco» nos atalhos do /painel mudaram.');
    }

    /** «Comissões» não está nas listas fixas de nenhum separador: só aparece ganho pelo uso. */
    public function test_commissions_is_never_a_default_shortcut(): void
    {
        $this->assertContains(true, $this->derive('at-risk'));
        $this->assertNotContains(true, $this->derive('commissions'));
    }
}
