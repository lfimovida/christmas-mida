<?php

namespace App\Console\Commands;

use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\PolicyStatusHistory;
use App\Services\PolicyReactivationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * LF-151 — reconcile the local carteira against the RVS portal's "apólices
 * anuladas" list.
 *
 * The file is a plain-text export/copy of that list; we parse every policy
 * number (NN/NNNNNN) out of the raw text. Policies present in the list but
 * still active locally are cancelled (stamped with the given cycle). With
 * --complete, policies cancelled locally but absent from the list are treated
 * as having been reactivated on the portal and reactivated here too — behind a
 * safety guard, because a partial/paginated export must never mass-reactivate.
 */
class SyncPolicyStatusesFromRvs extends Command
{
    protected $signature = 'rvs:sync-policy-statuses
        {file : Path to a text/csv export of the RVS "apólices anuladas" list}
        {--cycle= : Cancellation cycle as M/YYYY (default: current month)}
        {--complete : Treat the file as the COMPLETE anuladas list and reactivate policies missing from it}
        {--dry-run : Report everything, write nothing}
        {--force : Override the reactivation safety guard (large/partial-export protection)}';

    protected $description = 'Sync policy cancelled/reactivated status from an RVS "apólices anuladas" list';

    // Above this many reactivations (or share of currently-cancelled) we refuse
    // to proceed without --force — a real incident: a screenshot/partial export
    // was missing known-cancelled policies and would have reactivated them all.
    private const REACTIVATION_ABS_LIMIT = 5;
    private const REACTIVATION_PCT_LIMIT = 0.20;

    public function handle(PolicyReactivationService $reactivationService): int
    {
        $path = $this->argument('file');
        if (!is_file($path)) {
            $this->error("File not found: {$path}");
            return 1;
        }

        [$cycleMonth, $cycleYear] = $this->resolveCycle();
        if ($cycleMonth === null) {
            $this->error("Invalid --cycle. Expected M/YYYY, e.g. 7/2026.");
            return 1;
        }

        $dryRun = (bool) $this->option('dry-run');
        $complete = (bool) $this->option('complete');
        $force = (bool) $this->option('force');

        $numbers = $this->parsePolicyNumbers((string) file_get_contents($path));
        if (empty($numbers)) {
            $this->warn("No policy numbers (NN/NNNNNN) found in {$path}.");
            return 0;
        }

        $this->info("Parsed " . count($numbers) . " distinct policy number(s) from the list.");
        $this->info("Cycle: {$cycleMonth}/{$cycleYear}" . ($dryRun ? '  [DRY RUN]' : ''));

        $cancelledStatusId = PolicyStatus::where('slug', 'cancelled')->value('id');

        // Group local policies by number for the parsed set.
        $localByNumber = Policy::whereIn('number', $numbers)->get()->groupBy('number');

        $newlyCancelled = 0;
        $alreadyRegistered = 0;
        $unknown = [];

        foreach ($numbers as $number) {
            $matches = $localByNumber->get($number);
            if ($matches === null || $matches->isEmpty()) {
                $unknown[] = $number;
                continue;
            }

            foreach ($matches as $policy) {
                if ($policy->cancel_date !== null) {
                    $alreadyRegistered++;
                    continue;
                }

                $newlyCancelled++;
                if (!$dryRun) {
                    $this->cancelPolicy($policy, $cycleMonth, $cycleYear, $cancelledStatusId);
                }
                $this->line("  cancelar: {$policy->number}");
            }
        }

        // Reactivation candidates: locally cancelled but absent from the list.
        $fileSet = array_flip($numbers);
        $currentlyCancelled = Policy::whereNotNull('cancel_date')->get(['id', 'number']);
        $reactivationCandidates = $currentlyCancelled
            ->filter(fn ($p) => !isset($fileSet[$p->number]))
            ->values();

        $reactivated = 0;

        if (!$complete) {
            if ($reactivationCandidates->isNotEmpty()) {
                $this->warn($reactivationCandidates->count() . " cancelados na BD mas fora da lista — verificar (use --complete para reativar):");
                foreach ($reactivationCandidates->take(20) as $p) {
                    $this->line("  {$p->number}");
                }
            }
        } else {
            $cancelledCount = $currentlyCancelled->count();
            $pct = $cancelledCount > 0 ? $reactivationCandidates->count() / $cancelledCount : 0;
            $overGuard = $reactivationCandidates->count() > self::REACTIVATION_ABS_LIMIT
                || $pct > self::REACTIVATION_PCT_LIMIT;

            if ($reactivationCandidates->isNotEmpty() && $overGuard && !$force) {
                $this->error(sprintf(
                    "Refusing to reactivate %d policies (%.0f%% of %d cancelled) — this looks like a partial/paginated export. Re-run with --force if the list really is complete.",
                    $reactivationCandidates->count(),
                    $pct * 100,
                    $cancelledCount
                ));
                return 1;
            }

            foreach ($reactivationCandidates as $candidate) {
                $reactivated++;
                $this->line("  reativar: {$candidate->number}");
                if (!$dryRun) {
                    DB::transaction(function () use ($reactivationService, $candidate) {
                        $policy = Policy::with('proposal')->find($candidate->id);
                        if ($policy) {
                            // LF-100262: dated by the business date (first paid
                            // receipt after the cancellation, else today), read
                            // before reactivate() clears cancel_date.
                            $reactivationService->reactivate(
                                $policy,
                                null,
                                'Reativada — saiu da lista de anuladas RVS (sincronização)',
                                PolicyReactivationService::businessDateOfReturn($policy, Carbon::now())
                            );
                        }
                    });
                }
            }
        }

        $this->newLine();
        $this->info("Resumo:");
        $this->line("  {$newlyCancelled} cancelados novos");
        $this->line("  {$alreadyRegistered} já registados");
        $this->line("  " . count($unknown) . " desconhecidos (não constam da carteira — backlog)");
        $this->line("  {$reactivated} reativados");

        if (!empty($unknown)) {
            $this->newLine();
            $this->warn(count($unknown) . " número(s) não constam da carteira:");
            foreach (array_slice($unknown, 0, 20) as $u) {
                $this->line("  {$u}");
            }
            if (count($unknown) > 20) {
                $this->line("  ... e mais " . (count($unknown) - 20));
            }
        }

        return 0;
    }

    /** Cancel a still-active policy, stamping the given cancellation cycle. */
    private function cancelPolicy(Policy $policy, int $cycleMonth, int $cycleYear, ?int $cancelledStatusId): void
    {
        $update = [
            'cancel_date' => Carbon::now(),
            'cancellation_cycle_year' => $cycleYear,
            'cancellation_cycle_month' => $cycleMonth,
            'is_reactivated' => false,
        ];
        if ($cancelledStatusId) {
            $update['policy_status_id'] = $cancelledStatusId;
        }
        $policy->update($update);

        PolicyStatusHistory::create([
            'policy_id' => $policy->id,
            'status' => 'cancelled',
            'effective_date' => Carbon::now()->toDateString(),
            'changed_by' => null,
            'notes' => PolicyStatusHistory::NOTE_RVS_LIST_SYNC,
        ]);

        Log::info("RVS sync cancelled policy {$policy->number} (cycle {$cycleMonth}/{$cycleYear})");
    }

    /** @return array{0: int|null, 1: int|null} [month, year] or [null, null] on bad input. */
    private function resolveCycle(): array
    {
        $cycle = $this->option('cycle');
        if (!$cycle) {
            $now = Carbon::now();
            return [(int) $now->month, (int) $now->year];
        }

        if (!preg_match('#^(\d{1,2})/(\d{4})$#', trim($cycle), $m)) {
            return [null, null];
        }
        $month = (int) $m[1];
        $year = (int) $m[2];
        if ($month < 1 || $month > 12) {
            return [null, null];
        }
        return [$month, $year];
    }

    /**
     * Extract every distinct policy number (NN/NNNNNN) from raw text. Works for
     * txt and csv alike — we just scan the whole content.
     *
     * @return array<int, string>
     */
    private function parsePolicyNumbers(string $text): array
    {
        preg_match_all('#\d{2}/\d{6}#', $text, $matches);
        return array_values(array_unique($matches[0] ?? []));
    }
}
