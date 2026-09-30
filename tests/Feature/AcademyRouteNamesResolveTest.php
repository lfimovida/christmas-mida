<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * LF-100435 — o controller das tentativas redirecionava para
 * `academy.quiz-attempts.show`, um nome que não existia em runtime: a rota com
 * esse nome tinha o mesmo método e URI que a do formando, registada depois, que
 * a substituía. Este teste lê os controllers, serviços e páginas da Academia e
 * exige que cada nome literal passado a route() esteja registado.
 */
class AcademyRouteNamesResolveTest extends TestCase
{
    public function test_every_route_name_used_by_the_academy_resolves(): void
    {
        $files = array_merge(
            glob(base_path('app/Http/Controllers/Academy*.php')),
            glob(base_path('app/Services/Academy/*.php')),
        );
        $pages = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('js/Pages/Academy')));
        foreach ($pages as $file) {
            if (preg_match('/\.jsx?$/', (string) $file)) {
                $files[] = (string) $file;
            }
        }

        $names = [];
        foreach ($files as $file) {
            preg_match_all("/route\(\s*['\"]([a-z0-9_.\-]+)['\"]/i", file_get_contents($file), $m);
            foreach ($m[1] as $name) {
                $names[$name][] = str_replace(base_path().'/', '', $file);
            }
        }

        // Âncora positiva: a leitura apanha os nomes que existem, incluindo o
        // do redirecionamento corrigido.
        $this->assertGreaterThan(50, count($names));
        $this->assertArrayHasKey('academy.trainer.quiz-attempts.show', $names);

        $missing = [];
        foreach ($names as $name => $where) {
            if (! Route::has($name)) {
                $missing[] = $name.' ('.implode(', ', array_unique($where)).')';
            }
        }
        $this->assertSame([], $missing, 'Nomes de rota da Academia que não existem');
    }

    /**
     * O mesmo defeito visto do lado da definição: um nome declarado em
     * routes/academy.php que não existe em runtime é uma rota substituída por
     * outra com o mesmo método e URI registada depois.
     */
    public function test_every_route_name_declared_in_the_academy_routes_file_exists(): void
    {
        preg_match_all("/->name\\(\\s*'([a-z0-9_.\\-]+)'/i", file_get_contents(base_path('routes/academy.php')), $m);

        // Âncora positiva: o ficheiro declara dezenas de nomes, incluindo o da direção.
        $this->assertGreaterThan(50, count($m[1]));
        $this->assertContains('academy.trainer.quiz-attempts.show', $m[1]);

        $shadowed = array_values(array_filter($m[1], fn ($name) => ! Route::has($name)));
        $this->assertSame([], $shadowed, 'Nomes declarados em routes/academy.php que não existem em runtime');
    }
}
