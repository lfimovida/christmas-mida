<?php

namespace App\Console\Commands;

use App\Models\LeadDeletion;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaPrivateQueries;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Complete only previously authorised erasure plans after a lost connection. */
class ReconcileMidaErasures extends Command
{
    /** LF-100644 — uma corrida da Mida validada antes do apagamento pode gravar até aqui. */
    private const ERASED_LEAD_GRACE_MINUTES = 15;

    /** LF-100644 — mensagens por corrida: uma lista maior fica para a corrida seguinte. */
    private const ERASED_LEAD_MESSAGE_CAP = 1000;

    protected $signature = 'mida:reconcile-erasures {--limit=100 : Maximum pending processes per run (1-1000)} {--dry-run : Count pending processes without changing them} {--backlog : Also purge Mida text left by lead erasures from before LF-100644 (needs the owner\'s OK; count first with --dry-run)}';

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
     * prova é a linha em lead_deletions. Por corrida, as primeiras linhas por
     * marcar: apaga as memórias guardadas nelas e o texto da Mida que ainda
     * aponta para a lead. Uma linha fica marcada (mida_purged_at) quando a
     * leitura completa não encontra nada e já passou a margem; sem linhas por
     * marcar, mida_messages nem é lida. Uma lead viva com esse id não é tocada.
     */
    private function sweepErasedLeads(MidaFragmentStore $store, int $limit): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if ($this->option('backlog')) {
            if ($dryRun) {
                return $this->countBacklog();
            }
            $queued = DB::table('lead_deletions')->whereNotNull('mida_purged_at')->update(['mida_purged_at' => null]);
            $this->info(sprintf('Backlog: %d erased leads queued.', $queued));
        }

        $rows = LeadDeletion::query()->whereNull('mida_purged_at')->orderBy('id')->limit($limit)->get();
        if ($rows->isEmpty()) {
            return 0;
        }

        $failed = 0;
        $blocked = [];
        if (! $dryRun) {
            foreach ($rows as $row) {
                try {
                    $row->eraseMidaMemories();
                    if ($row->mida_memory_review_ids) {
                        $this->warn(sprintf('Mida memories kept for review for erased lead ID %d: %d.', (int) $row->lead_id, count($row->mida_memory_review_ids)));
                    }
                } catch (\Throwable) {
                    $failed++;
                    $blocked[$row->lead_id] = true;
                    $this->warn('Mida memories still pending for erased lead ID '.(int) $row->lead_id.'.');
                }
            }
        }

        [$found, $complete] = $this->messagesAboutErasedLeads($rows->pluck('lead_id')->all(), self::ERASED_LEAD_MESSAGE_CAP);

        $purged = 0;
        $stuck = [];
        if (! $dryRun) {
            foreach ($found as $leadId => $messageIds) {
                try {
                    MidaPrivateQueries::run(fn () => $store->purgeLeadEvidence($messageIds, [$leadId]));
                    $purged++;
                    // Um tool_lead_ids sem recibo: o expurgo não tem por onde lhe
                    // pegar e a linha não pode obrigar a ler a tabela para sempre.
                    if (MidaPrivateQueries::run(fn () => DB::table('mida_messages')->whereIn('id', $messageIds)->whereJsonContains('tool_calls->tool_lead_ids', (int) $leadId)->count()) === count($messageIds)) {
                        $stuck[$leadId] = true;
                    }
                } catch (\Throwable) {
                    // Como acima: a exceção pode trazer SQL; repete na próxima corrida.
                    $failed++;
                    $blocked[$leadId] = true;
                    $this->warn('Mida text still pending for erased lead ID '.(int) $leadId.'.');
                }
            }
            if ($complete) {
                $old = now()->subMinutes(self::ERASED_LEAD_GRACE_MINUTES);
                $done = $rows->filter(fn ($row) => $row->created_at <= $old && $row->mida_memory_ids === null
                    && ! isset($blocked[$row->lead_id]) && (! isset($found[$row->lead_id]) || isset($stuck[$row->lead_id])))->pluck('id');
                DB::table('lead_deletions')->whereIn('id', $done)->update(['mida_purged_at' => now()]);
            }
        }

        if ($found !== [] || $failed > 0) {
            $this->info(sprintf('%sErased leads with Mida text: %d; purged: %d; retry: %d.', $dryRun ? '[dry-run] ' : '', count($found), $purged, $failed));
        }

        return $failed;
    }

    /** O que o --backlog vai tratar, sem escrever nada. */
    private function countBacklog(): int
    {
        $leadIds = DB::table('lead_deletions')->whereNotNull('mida_purged_at')->pluck('lead_id')->all();
        [$found] = $this->messagesAboutErasedLeads($leadIds, PHP_INT_MAX);
        $this->info(sprintf('[dry-run] Backlog: erased leads with Mida text: %d; messages: %d.', count($found), collect($found)->flatten()->unique()->count()));

        return 0;
    }

    /**
     * Mensagens por lead apagada, em blocos por id (só ids e recibos, nunca o
     * texto). `false` no segundo valor: parou no limite e a lista não está completa.
     *
     * @return array{0: array<int, array<int, int>>, 1: bool}
     */
    private function messagesAboutErasedLeads(array $leadIds, int $cap): array
    {
        return MidaPrivateQueries::run(function () use ($leadIds, $cap): array {
            $live = array_flip(DB::table('leads')->whereIn('id', $leadIds)->pluck('id')->map(fn ($id) => (int) $id)->all());
            $wanted = array_diff_key(array_flip(array_map('intval', $leadIds)), $live);
            $found = [];
            $count = 0;
            $complete = true;
            if ($wanted !== []) {
                DB::table('mida_messages')->whereRaw("JSON_LENGTH(tool_calls, '$.tool_lead_ids') > 0")
                    ->selectRaw("id, JSON_EXTRACT(tool_calls, '$.tool_lead_ids') AS lead_ids")
                    ->chunkById(500, function ($messages) use ($wanted, $cap, &$found, &$count, &$complete) {
                        foreach ($messages as $message) {
                            foreach (json_decode((string) $message->lead_ids, true) ?: [] as $leadId) {
                                if (isset($wanted[(int) $leadId])) {
                                    $found[(int) $leadId][] = (int) $message->id;
                                    $count++;
                                }
                            }
                        }
                        if ($count >= $cap) {
                            $complete = false;

                            return false;
                        }
                    });
            }
            ksort($found);

            return [$found, $complete];
        });
    }
}
