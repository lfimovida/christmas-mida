<?php

namespace App\Console\Commands;

use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaPrivateQueries;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Complete only previously authorised erasure plans after a lost connection. */
class ReconcileMidaErasures extends Command
{
    protected $signature = 'mida:reconcile-erasures {--limit=100 : Maximum pending processes per run (1-1000)} {--dry-run : Count pending processes without changing them}';

    protected $description = 'Recovers interrupted Mida erasures using their existing lifecycle plans';

    public function handle(MidaFragmentStore $store): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($limit === false) {
            $this->error('The limit must be an integer between 1 and 1000.');

            return self::INVALID;
        }
        // Recovery must see the committed source outcome, never a caller's
        // in-progress deletion. The scheduler invokes this outside transactions.
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            $this->error('Mida erasure recovery requires a connection without an active transaction.');

            return self::FAILURE;
        }

        $counts = ['pending' => 0, 'recovered' => 0, 'failed' => 0];
        // Persisted attempt counts give failed plans their turn without starving later work.
        $withdrawals = $connection->table('rgpd_withdrawal_erasures')
            ->selectRaw("proposal_id, attempts, 'withdrawal' AS kind");
        $plans = $connection->table('mida_process_lifecycles')->whereNotNull('pending_erasure')
            ->selectRaw("proposal_id, erasure_attempts AS attempts, 'lifecycle' AS kind")
            ->unionAll($withdrawals)->orderBy('attempts')->orderBy('kind')->orderBy('proposal_id')->limit($limit)->get();
        foreach ($plans as $plan) {
            $id = (int) $plan->proposal_id;
            $counts['pending']++;
            if ($this->option('dry-run')) {
                continue;
            }
            try {
                // The store acquires the existing lease and revalidates the
                // stored plan/source. Never create a new purge plan here.
                if ($plan->kind === 'withdrawal') {
                    RgpdConsentWithdrawalService::reconcileWithdrawal($id);
                    $pending = RgpdConsentWithdrawalService::hasPendingErasure($id);
                } else {
                    $connection->table('mida_process_lifecycles')->where('proposal_id', $id)
                        ->increment('erasure_attempts');
                    $store->reconcileErasure($id);
                    $pending = $connection->table('mida_process_lifecycles')->where('proposal_id', $id)->whereNotNull('pending_erasure')->exists();
                }
                if ($pending) {
                    throw new \RuntimeException('Mida erasure remains pending.');
                }
                $counts['recovered']++;
            } catch (\Throwable) {
                // Exceptions can contain SQL/bindings; keep them out of logs
                // and console output. A live peer lease is retried next run.
                $counts['failed']++;
                $this->warn('Mida erasure still pending for process ID '.(int) $id.'.');
            }
        }

        $this->info(sprintf('%sPending: %d; recovered: %d; retry: %d.', $this->option('dry-run') ? '[dry-run] ' : '', $counts['pending'], $counts['recovered'], $counts['failed']));

        $leadFailures = $this->sweepErasedLeads($store, $limit);

        return $counts['failed'] > 0 || $leadFailures > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * LF-100644 — o apagamento no Centro de Leads não tem plano por processo: a
     * prova é a linha em lead_deletions. O texto da Mida que ainda aponta para
     * uma lead apagada sai aqui, sem depender da passagem feita no pedido. Lê a
     * tabela inteira (ids e recibos, nunca o texto); uma lead viva com esse id
     * não é tocada.
     */
    private function sweepErasedLeads(MidaFragmentStore $store, int $limit): int
    {
        $erased = MidaPrivateQueries::run(function (): array {
            $deleted = DB::table('lead_deletions')->whereNotNull('lead_id')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('leads')->whereColumn('leads.id', 'lead_deletions.lead_id'))
                ->pluck('lead_id')->map(fn ($id) => (int) $id)->flip();
            if ($deleted->isEmpty()) {
                return [];
            }
            $byLead = [];
            $rows = DB::table('mida_messages')->whereRaw("JSON_LENGTH(tool_calls, '$.tool_lead_ids') > 0")
                ->selectRaw("id, JSON_EXTRACT(tool_calls, '$.tool_lead_ids') AS lead_ids")->get();
            foreach ($rows as $row) {
                foreach (json_decode((string) $row->lead_ids, true) ?: [] as $leadId) {
                    if ($deleted->has((int) $leadId)) {
                        $byLead[(int) $leadId][] = (int) $row->id;
                    }
                }
            }
            ksort($byLead);

            return $byLead;
        });
        if ($erased === []) {
            return 0;
        }

        $purged = 0;
        $failed = 0;
        if (! $this->option('dry-run')) {
            foreach (array_slice($erased, 0, $limit, true) as $leadId => $messageIds) {
                try {
                    MidaPrivateQueries::run(fn () => $store->purgeLeadEvidence($messageIds, [$leadId]));
                    $purged++;
                } catch (\Throwable) {
                    // Como acima: a exceção pode trazer SQL; repete na próxima corrida.
                    $failed++;
                    $this->warn('Mida text still pending for erased lead ID '.(int) $leadId.'.');
                }
            }
        }
        $this->info(sprintf('%sErased leads with Mida text: %d; purged: %d; retry: %d.', $this->option('dry-run') ? '[dry-run] ' : '', count($erased), $purged, $failed));

        return $failed;
    }
}
