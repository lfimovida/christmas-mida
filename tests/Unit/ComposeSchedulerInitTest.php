<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * LF-100425 — o contentor do scheduler tem de ter um init como PID 1.
 *
 * Cada tarefa `->runInBackground()` lança `(artisan <cmd>; artisan
 * schedule:finish …) &`; o filho fica órfão e o kernel entrega-o ao PID 1.
 * Se o PID 1 for o próprio `php artisan schedule:work`, ninguém lhe faz
 * wait() e fica zombie para sempre (~1/min em dev, 472 ao fim de ~10 h).
 * `init: true` põe o tini do Docker como PID 1, que recolhe os órfãos.
 */
class ComposeSchedulerInitTest extends TestCase
{
    /** Todo o serviço que corre o `schedule:work` pede o init do Docker. */
    public function test_every_schedule_work_service_runs_under_an_init(): void
    {
        $services = self::compose()['services'] ?? [];

        $schedulers = array_filter(
            $services,
            fn (array $service) => str_contains(self::command($service), 'artisan schedule:work'),
        );

        // Âncora: o serviço existe e é mesmo o que corre o scheduler.
        $this->assertArrayHasKey('scheduler', $schedulers, 'O serviço `scheduler` deixou de correr `php artisan schedule:work`.');

        foreach ($schedulers as $name => $service) {
            $this->assertTrue(
                ($service['init'] ?? null) === true,
                "O serviço [{$name}] corre o schedule:work sem `init: true`: os filhos do runInBackground() ficam zombies (LF-100425).",
            );
        }
    }

    /**
     * O tini só ajuda se o comando do serviço for o filho directo dele: o
     * ENTRYPOINT tem de estar na forma exec e o entrypoint.sh tem de acabar em
     * `exec "$@"` (senão fica um bash pelo meio a engolir sinais).
     */
    public function test_entrypoint_hands_the_process_over_with_exec(): void
    {
        $dockerfile = file_get_contents(self::basePath().'/Dockerfile');
        $this->assertMatchesRegularExpression(
            '/^ENTRYPOINT \["\/usr\/local\/bin\/entrypoint\.sh"\]$/m',
            $dockerfile,
            'O ENTRYPOINT tem de ser o entrypoint.sh na forma exec (JSON).',
        );

        $lines = array_values(array_filter(
            array_map('trim', file(self::basePath().'/docker/entrypoint.sh')),
            fn (string $line) => $line !== '' && ! str_starts_with($line, '#'),
        ));

        $this->assertSame('exec "$@"', end($lines), 'O entrypoint.sh tem de terminar em `exec "$@"`.');
    }

    private static function command(array $service): string
    {
        $command = $service['command'] ?? '';

        return is_array($command) ? implode(' ', $command) : (string) $command;
    }

    private static function compose(): array
    {
        return Yaml::parseFile(self::basePath().'/docker-compose.yml');
    }

    private static function basePath(): string
    {
        return dirname(__DIR__, 2);
    }
}
