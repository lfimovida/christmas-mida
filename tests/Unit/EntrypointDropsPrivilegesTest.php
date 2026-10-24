<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * LF-100550 — o scheduler (e qualquer outro serviço que não seja o apache)
 * corre como www-data, não como root.
 *
 * O entrypoint corre como root (chown, storage:link, migrações) e no fim faz
 * `exec "$@"`. Sem descer de privilégios, o `php artisan schedule:work` ficava
 * root a vida toda do contentor, e cada ficheiro que gravava no disco privado
 * (0600 / pastas 0700) ficava ilegível para o apache até ao arranque seguinte.
 *
 * Corre o bloco real do entrypoint.sh (entre os marcadores) num bash, com o
 * `id -u` a responder 0, e lê o comando que o `exec "$@"` final receberia.
 */
class EntrypointDropsPrivilegesTest extends TestCase
{
    public function test_scheduler_command_is_handed_over_as_www_data(): void
    {
        $this->assertSame(
            ['setpriv', '--reuid=www-data', '--regid=www-data', '--init-groups', '--', 'php', 'artisan', 'schedule:work'],
            self::finalCommand(['php', 'artisan', 'schedule:work']),
        );
    }

    public function test_any_other_non_apache_command_also_drops_to_www_data(): void
    {
        $this->assertSame(
            ['setpriv', '--reuid=www-data', '--regid=www-data', '--init-groups', '--', 'php', 'artisan', 'queue:work', '--tries=3'],
            self::finalCommand(['php', 'artisan', 'queue:work', '--tries=3']),
        );
    }

    /** O setpriv mantém o ambiente: o HOME do root (/root) não é gravável pelo www-data. */
    public function test_home_points_somewhere_www_data_can_write(): void
    {
        $this->assertSame('/tmp', self::homeAfter(['php', 'artisan', 'schedule:work']));
        $this->assertSame('/root', self::homeAfter(['apache2-foreground']));
    }

    /** O apache tem de arrancar como root (porta 80); desce sozinho para www-data. */
    public function test_apache_keeps_starting_as_root(): void
    {
        $this->assertSame(['apache2-foreground'], self::finalCommand(['apache2-foreground']));
    }

    /** Já sem root (ex.: `user:` no compose) não há nada a descer: o setpriv falharia. */
    public function test_non_root_start_is_left_alone(): void
    {
        $this->assertSame(['php', 'artisan', 'schedule:work'], self::finalCommand(['php', 'artisan', 'schedule:work'], uid: '33'));
    }

    /**
     * A descida é a ÚLTIMA coisa antes do exec: depois do último chown (que
     * precisa de root) e imediatamente antes do `exec "$@"`.
     */
    public function test_privilege_drop_sits_after_the_last_chown_right_before_exec(): void
    {
        $lines = array_values(array_filter(
            array_map('trim', file(self::entrypoint())),
            fn (string $line) => $line !== '' && ! str_starts_with($line, '#'),
        ));

        $chown = max(array_keys(array_filter($lines, fn (string $l) => str_starts_with($l, 'chown '))));
        $drop = array_search('if [ "$(id -u)" = "0" ] && [ "${1:-}" != "apache2-foreground" ]; then', $lines, true);

        $this->assertNotFalse($drop, 'O bloco que desce para www-data desapareceu do entrypoint.sh.');
        $this->assertGreaterThan($chown, $drop, 'A descida de privilégios tem de vir depois do último chown.');
        $this->assertSame('exec "$@"', $lines[$drop + 4], 'Entre a descida e o `exec "$@"` não pode haver mais nada.');
    }

    /** @return list<string> */
    private static function finalCommand(array $args, string $uid = '0'): array
    {
        return explode("\n", rtrim(self::runBlock($args, $uid, "printf '%s\\n' \"\$@\""), "\n"));
    }

    /** Corre o bloco do entrypoint.sh e depois $probe, no mesmo bash. */
    private static function runBlock(array $args, string $uid, string $probe): string
    {
        $source = file_get_contents(self::entrypoint());
        preg_match('/^# >>> drop-privileges\n(.*?)^# <<< drop-privileges$/ms', $source, $m);
        self::assertNotEmpty($m, 'Os marcadores «# >>> drop-privileges» / «# <<< drop-privileges» desapareceram do entrypoint.sh.');

        $script = "id() { echo {$uid}; }\n".$m[1].$probe."\n";
        $process = new Process(['bash', '-c', $script, 'entrypoint', ...$args], env: ['HOME' => '/root']);
        $process->mustRun();

        return $process->getOutput();
    }

    private static function homeAfter(array $args): string
    {
        return trim(self::runBlock($args, '0', 'printf \'%s\' "$HOME"'));
    }

    private static function entrypoint(): string
    {
        return dirname(__DIR__, 2).'/docker/entrypoint.sh';
    }
}
