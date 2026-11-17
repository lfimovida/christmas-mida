<?php

namespace App\Console\Commands;

use App\Support\ProcessNotificationLinks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * LF-100517 — sinos de processos que já não existem.
 *
 * Até ao #592 (LF-100516), apagar um processo (`process.delete` e
 * `proposal.delete-funding`) deixava as linhas de `notifications` para trás:
 * número do processo e nome do cliente, na lista de cada utilizador, sem
 * processo por trás. Daqui para a frente o apagar leva-as; este comando limpa
 * as que ficaram de antes.
 *
 * Órfã = linha ligada a um processo (ProcessNotificationLinks: Proposal pelo
 * modelo relacionado, ou `data.data.proposal_id`) cujo id já não existe em
 * `proposals`. Basta UMA das ligações apontar para um processo que já não
 * existe: é a regra com que o apagar e a retirada as apagam.
 *
 * Sem `--apply` só conta: não apaga nada, nem dentro de uma transação — o dev
 * tem tabelas MyISAM, onde um rollback não desfaz nada. Com `--apply` volta a
 * contar dentro da transação e apaga só essas linhas, por id.
 */
class PurgeOrphanProcessNotifications extends Command
{
    protected $signature = 'notifications:purge-orphans
                            {--apply : Apaga de facto (sem isto, só conta)}
                            {--chunk=1000 : Linhas lidas de cada vez}';

    protected $description = 'Apaga os sinos (notifications) de processos que já não existem (LF-100517). Sem --apply só conta.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $chunk = max(100, (int) $this->option('chunk'));

        // Guarda: sem processos nenhuns, TODOS os sinos de processo seriam
        // «órfãos». Uma base vazia ou a base errada não é um caso a limpar.
        if (! DB::table('proposals')->exists()) {
            $this->error('A tabela proposals está vazia: nada é apagado (base errada?).');

            return self::FAILURE;
        }

        [$before, $ids] = $this->scan($chunk);
        $this->report('Sinos órfãos encontrados (antes)', $before);

        if (! $apply) {
            $this->line('Dry-run: nada foi apagado. Corre com --apply para apagar ' . count($ids) . ' linha(s).');

            return self::SUCCESS;
        }

        if ($ids === []) {
            $this->info('Nada a apagar.');

            return self::SUCCESS;
        }

        $deleted = DB::transaction(function () use ($chunk) {
            // Recontado aqui dentro: apaga-se o que é órfão AGORA, não o que era
            // na contagem acima (um processo apagado entretanto entra; nenhuma
            // linha de um processo que existe sai).
            [, $ids] = $this->scan($chunk);
            $deleted = 0;
            foreach (array_chunk($ids, 500) as $batch) {
                $deleted += DB::table('notifications')->whereIn('id', $batch)->delete();
            }

            return $deleted;
        });

        [$after] = $this->scan($chunk);
        $this->report('Sinos órfãos que restam (depois)', $after);
        $this->info("Apagadas {$deleted} linha(s) de notifications.");

        return self::SUCCESS;
    }

    /**
     * Percorre `notifications` por id, aos blocos, e devolve
     * [contagem por tipo, ids órfãos] (o id é um UUID).
     *
     * @return array{0: array<string,int>, 1: array<string>}
     */
    private function scan(int $chunk): array
    {
        $counts = [];
        $orphanIds = [];

        // Pré-filtro barato: só podem estar ligadas a um processo as linhas cujo
        // JSON fala em Proposal ou em proposal_id (LOWER: não depende da
        // collation da coluna). A decisão é feita em PHP, sobre o JSON descodificado.
        DB::table('notifications')
            ->select(['id', 'type', 'data'])
            ->whereRaw('LOWER(data) LIKE ?', ['%proposal%'])
            ->chunkById($chunk, function ($rows) use (&$counts, &$orphanIds) {
                $linked = [];
                foreach ($rows as $row) {
                    $data = json_decode((string) $row->data, true);
                    $ids = ProcessNotificationLinks::proposalIdsIn($data);
                    if ($ids !== []) {
                        $linked[$row->id] = [$ids, (string) ($data['type'] ?? $row->type)];
                    }
                }
                if ($linked === []) {
                    return;
                }

                $wanted = array_values(array_unique(array_merge(...array_column($linked, 0))));
                $existing = array_flip(DB::table('proposals')->whereIn('id', $wanted)->pluck('id')->map(fn ($id) => (int) $id)->all());

                foreach ($linked as $id => [$ids, $type]) {
                    foreach ($ids as $proposalId) {
                        if (! isset($existing[$proposalId])) {
                            $orphanIds[] = (string) $id;
                            $counts[$type] = ($counts[$type] ?? 0) + 1;
                            break;
                        }
                    }
                }
            });

        ksort($counts);

        return [$counts, $orphanIds];
    }

    /** @param array<string,int> $counts */
    private function report(string $title, array $counts): void
    {
        $this->info($title . ': ' . array_sum($counts));
        if ($counts !== []) {
            $this->table(['Tipo', 'Linhas'], collect($counts)->map(fn ($n, $type) => [$type, $n])->values()->all());
        }
    }
}
