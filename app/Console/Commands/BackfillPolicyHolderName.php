<?php

namespace App\Console\Commands;

use App\Models\Policy;
use App\Models\Policyholder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Backfills policies.holder_name (the client / Tomador name) for policies that
 * are missing it, resolving the name from policyholders — by NIF first, then via
 * the proposal chain. Persisting it means every table that shows the client name
 * (at-risk, anniversaries, listings, receipts…) is filled, not just one page.
 *
 * Safe & idempotent: only touches policies whose holder_name is blank; never
 * overwrites a name already set by an RVS sync. Policies with no policyholder
 * match stay blank — their name only exists in the RVS files, so a full RVS
 * sync (which writes the Tomador) is the way to fill those.
 */
class BackfillPolicyHolderName extends Command
{
    protected $signature = 'policies:backfill-holder-name {--dry-run : Report the coverage without writing anything}';

    protected $description = 'Fill blank policies.holder_name from policyholders (by NIF, then proposal chain).';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $blank = Policy::query()
            ->where(fn ($q) => $q->whereNull('holder_name')->orWhere('holder_name', ''))
            ->get(['id', 'taxpayer_number', 'proposal_id']);

        if ($blank->isEmpty()) {
            $this->info('Nenhuma apólice com holder_name em branco. Nada a fazer.');
            return self::SUCCESS;
        }

        [$nameByNif, $nameByProposal] = $this->buildNameMaps($blank);

        $filled = 0;
        $stillBlank = 0;

        foreach ($blank as $p) {
            $name = $nameByNif[trim((string) $p->taxpayer_number)]
                ?? ($p->proposal_id ? ($nameByProposal[$p->proposal_id] ?? null) : null);

            if ($name === null || $name === '') {
                $stillBlank++;
                continue;
            }

            if (! $dry) {
                DB::table('policies')->where('id', $p->id)->update(['holder_name' => $name]);
            }
            $filled++;
        }

        $verb = $dry ? 'preencheria' : 'preencheu';
        $this->info("Apólices sem nome: {$blank->count()}. {$verb}: {$filled}. Ainda em branco (sem fonte): {$stillBlank}.");

        if ($stillBlank > 0) {
            $this->warn("As {$stillBlank} sem fonte não estão em policyholders nem têm proposta — corra uma Sincronização RVS completa para gravar o Tomador dessas.");
        }

        return self::SUCCESS;
    }

    /** @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection} */
    private function buildNameMaps($blank): array
    {
        $nifs = $blank->pluck('taxpayer_number')
            ->map(fn ($n) => trim((string) $n))
            ->filter()
            ->unique()
            ->values();

        $nameByNif = $nifs->isEmpty() ? collect() : Policyholder::query()
            ->whereIn('taxpayer_number', $nifs->all())
            ->whereNotNull('name')
            ->where('name', '<>', '')
            ->get(['taxpayer_number', 'name'])
            ->keyBy(fn (Policyholder $ph) => trim((string) $ph->taxpayer_number))
            ->map(fn (Policyholder $ph) => $ph->name);

        $proposalIds = $blank->pluck('proposal_id')->filter()->unique()->values();

        $nameByProposal = $proposalIds->isEmpty() ? collect() : collect(
            DB::table('policyholders')
                ->join('insurance_proposals', 'policyholders.insurance_proposal_id', '=', 'insurance_proposals.id')
                ->whereIn('insurance_proposals.proposal_id', $proposalIds->all())
                ->whereNotNull('policyholders.name')
                ->where('policyholders.name', '<>', '')
                ->get(['insurance_proposals.proposal_id', 'policyholders.name'])
        )->keyBy('proposal_id')->map(fn ($r) => $r->name);

        return [$nameByNif, $nameByProposal];
    }
}
