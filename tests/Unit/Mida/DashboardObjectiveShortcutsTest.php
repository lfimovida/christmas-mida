<?php

namespace Tests\Unit\Mida;

use App\Support\DashboardObjectiveShortcuts;
use PHPUnit\Framework\TestCase;

/**
 * LF-100271 — DashboardObjectiveShortcuts::ROLES_WITHOUT_OBJECTIVE_SHORTCUTS é escrita
 * à mão; este teste recalcula-a a partir da árvore do /painel:
 * Pages/Dashboard/Index.jsx (`role === "X" && <Componente`) → imports →
 * ficheiros que desenham <NavigatePerObjective> (fora de comentários) e as
 * chaves das suas listas. Um papel sem ramo próprio cai no ramo por omissão
 * (o ConsultantDashboard).
 *
 * NÃO APANHA um separador escondido por uma condição dentro do componente do
 * papel, nem um redireccionamento do DashboardController (config
 * lf.role_reference) para um painel com atalhos diferentes. Hoje os três
 * papéis redirigidos (Direção Financeira, Coordenação Administrativa, Gestão de
 * Crédito) são exactamente os três cuja árvore não desenha o componente — o
 * teste também o verifica.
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

    /** O código sem comentários: vários painéis citam «<NavigatePerObjective …/>» em comentário. */
    private function code(string $file): string
    {
        return (string) preg_replace(['#/\*.*?\*/#s', '#(?<![:"\'])//[^\n]*#', '#\{/\*.*?\*/\}#s'], '', (string) file_get_contents($file));
    }

    /** O ficheiro desenha o «Navegar por objetivo» (e, com $key, com essa chave nas listas)? */
    private function offersKey(string $file, ?string $key): bool
    {
        $source = $this->code($file);

        return str_contains($source, '<NavigatePerObjective') && ($key === null || str_contains($source, '"' . $key . '"'));
    }

    /** @return array<string, bool> papel (ou «*» para o ramo por omissão) → tem o atalho */
    private function derive(?string $key): array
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

    public function test_the_roles_without_shortcuts_are_derived_from_the_dashboard_tree(): void
    {
        $renders = $this->derive(null);
        // Âncoras positivas: o Consultant e o ramo por omissão desenham o componente.
        $this->assertTrue($renders['Consultant']);
        $this->assertTrue($renders['*']);

        $without = array_keys(array_filter($renders, fn ($has) => ! $has));
        sort($without);
        $expected = DashboardObjectiveShortcuts::ROLES_WITHOUT_OBJECTIVE_SHORTCUTS;
        sort($expected);
        $this->assertSame($expected, $without, 'Os papéis cujo /painel não desenha o «Navegar por objetivo» mudaram.');

        // Os três são exactamente os que o DashboardController redirige para outro
        // painel: pela config lf.role_reference, e a Gestão de Crédito por um `if`
        // próprio no index().
        $config = require self::repo('config/lf.php');
        $redirected = array_keys(array_filter($config['role_reference'], fn ($ref) => $ref !== '' && $ref !== 'people'));
        $controller = (string) file_get_contents(self::repo('app/Http/Controllers/DashboardController.php'));
        $this->assertMatchesRegularExpression("/user_role === 'CreditManager'\\) \\{\\s*return redirect\\(\\)->intended\\(route\\('dashboard\\.credit'\\)\\)/", $controller);
        $redirected[] = 'CreditManager';
        sort($redirected);
        $this->assertSame($expected, $redirected);
    }

    /** Todos os que desenham o componente têm «Apólices em Risco» por omissão (offersByDefault). */
    public function test_everyone_with_shortcuts_has_the_at_risk_default(): void
    {
        $renders = $this->derive(null);
        $atRisk = $this->derive('at-risk');
        $this->assertContains(true, $atRisk);
        $this->assertSame($renders, $atRisk);
    }

    /** «Comissões» não está nas listas fixas de nenhum separador: só aparece ganho pelo uso. */
    public function test_commissions_is_never_a_default_shortcut(): void
    {
        $this->assertContains(true, $this->derive('at-risk'));
        $this->assertNotContains(true, $this->derive('commissions'));
    }
}
