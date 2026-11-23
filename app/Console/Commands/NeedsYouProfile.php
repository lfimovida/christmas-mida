<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\NeedsYou\NeedsYouService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * LF-1710 (§2.4) — perfil, só de leitura, do motor «Precisa de ti» para UM
 * utilizador: tempo total, número de consultas, as consultas mais lentas e os
 * grupos devolvidos (chaves e contagens, sem nomes). Para correr numa cópia de
 * produção (tools/load_replica.sh) com um consultor, uma GC e o CEO: a meta é
 * ≤ 300 ms e ≤ 16 consultas. Força a flag ligada só neste processo: não
 * depende de NEEDS_YOU_ENABLED e não grava nada.
 */
class NeedsYouProfile extends Command
{
    protected $signature = 'needs-you:profile {userId : O id do utilizador} {--only= : Chaves separadas por vírgula (por omissão, todas)} {--sql : Mostra o SQL de cada consulta}';

    protected $description = 'Mede o tempo e as consultas do motor «Precisa de ti» para um utilizador (LF-1710)';

    public function handle(NeedsYouService $service): int
    {
        $user = User::find((int) $this->argument('userId'));
        if (! $user) {
            $this->error('Utilizador não encontrado.');

            return self::FAILURE;
        }

        config(['features.needs_you' => true]);

        $only = $this->option('only') ? array_values(array_filter(array_map('trim', explode(',', (string) $this->option('only'))))) : null;

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = ['sql' => $query->sql, 'ms' => (float) $query->time];
        });

        $started = hrtime(true);
        $result = $service->for($user, $only);
        $elapsedMs = (hrtime(true) - $started) / 1e6;

        $this->info(sprintf(
            '%s (#%d, %s): %.1f ms, %d consultas (%.1f ms em SQL), total %d, %d grupo(s).',
            $user->name,
            $user->id,
            (string) $user->getRoleNames()->first(),
            $elapsedMs,
            count($queries),
            array_sum(array_column($queries, 'ms')),
            $result->total(),
            count($result->groups),
        ));

        foreach ($result->groups as $group) {
            $this->line(sprintf('  %-32s %-9s count=%d  linhas=%d', $group->key, $group->mode, $group->count, count($group->items)));
        }

        usort($queries, fn ($a, $b) => $b['ms'] <=> $a['ms']);
        $this->line('');
        $this->line('Consultas mais lentas:');
        foreach (array_slice($queries, 0, 5) as $q) {
            $this->line(sprintf('  %7.1f ms  %s', $q['ms'], $this->option('sql') ? $q['sql'] : substr(preg_replace('/\s+/', ' ', $q['sql']), 0, 140)));
        }

        if ($elapsedMs > 300 || count($queries) > 16) {
            $this->warn('Acima da meta (≤ 300 ms, ≤ 16 consultas): ver §2.4 do cartão (EXPLAIN, cache de 60 s como seguimento).');
        }

        return self::SUCCESS;
    }
}
