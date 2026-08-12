<?php

namespace App\Console\Commands;

use App\Models\Commission;
use App\Models\Funding;
use App\Services\ProcessAssignmentService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Who, if anyone, earns production on each escriturado financing.
 *
 * `fundings.user_id` is written once, at deed time, and nothing in the app can
 * change it afterwards — there is no screen, route or other command. This is
 * the only way to see where it went wrong, and the only way to repair the
 * unambiguous half of it.
 *
 * Two distinct problems, deliberately treated differently:
 *
 *  - **No producer** (`user_id IS NULL`). Always wrong: nobody is paid and the
 *    amount still counts in company totals, so per-user figures stop summing to
 *    the global one. Repairable with --fix-orphans, which re-runs the normal
 *    rule (Responsável → Criador). Reaches these rows either from a website
 *    submission that was deeded without an eligible producer, or from the FK,
 *    which is ON DELETE SET NULL — deleting a user silently orphans everything
 *    they produced.
 *
 *  - **Producer who cannot be paid** — the role holds no commission calculator
 *    (CreditManager, AdministrativeCoordinator, CEO…). Reported only. Whether
 *    an internal registering in their own name means "house production" is a
 *    business decision, not something to rewrite from a console.
 */
class AuditFundingProducers extends Command
{
    protected $signature = 'fundings:audit-producers
                            {--fix-orphans : Re-resolve the producer for fundings that have none (never touches a month with commissions already generated)}';

    protected $description = 'Report escriturado financings whose production commission goes to nobody, or to a role that cannot be paid';

    public function handle(): int
    {
        $fundings = Funding::with(['user.roles', 'proposal'])->orderBy('id')->get();

        $orphans = $fundings->filter(fn (Funding $f) => $f->user_id === null);
        $unpayable = $fundings->filter(
            fn (Funding $f) => $f->user_id !== null
                && !ProcessAssignmentService::earnsProductionCommission($f->user)
        );

        $this->info("Financiamentos analisados: {$fundings->count()}");
        $this->newLine();

        $this->reportUnpayable($unpayable);
        $this->reportOrphans($orphans);

        if ($orphans->isEmpty() || !$this->option('fix-orphans')) {
            if ($orphans->isNotEmpty()) {
                $this->newLine();
                $this->warn('Só relatório. Use --fix-orphans para reatribuir os que não têm produtor.');
            }

            return self::SUCCESS;
        }

        return $this->fixOrphans($orphans);
    }

    private function reportUnpayable($unpayable): void
    {
        if ($unpayable->isEmpty()) {
            $this->info('Sem financiamentos atribuídos a papéis que não recebem comissão.');

            return;
        }

        $this->warn("Produtor não elegível para comissão: {$unpayable->count()} financiamento(s)");
        $this->line('Decisão de negócio — este comando não os altera.');
        $this->table(
            ['Funding', 'Processo', 'Produtor', 'Papel', 'Valor', 'Mês'],
            $unpayable->map(fn (Funding $f) => [
                $f->id,
                $f->proposal_id,
                $f->user?->name,
                $f->user?->getRoleNames()->first() ?? '—',
                number_format((float) $f->deed_amount, 2, ',', '.') . ' €',
                $this->monthLabel($f),
            ])->all()
        );
        $this->line('Total: ' . number_format((float) $unpayable->sum('deed_amount'), 2, ',', '.') . ' €');
        $this->newLine();
    }

    private function reportOrphans($orphans): void
    {
        if ($orphans->isEmpty()) {
            $this->info('Sem financiamentos por atribuir.');

            return;
        }

        $this->error("Sem produtor: {$orphans->count()} financiamento(s)");
        $this->table(
            ['Funding', 'Processo', 'Valor', 'Mês', 'Produtor que a regra resolve'],
            $orphans->map(function (Funding $f) {
                $resolved = $f->proposal
                    ? ProcessAssignmentService::fundingProducerId($f->proposal)
                    : null;

                return [
                    $f->id,
                    $f->proposal_id,
                    number_format((float) $f->deed_amount, 2, ',', '.') . ' €',
                    $this->monthLabel($f),
                    $resolved ? (\App\Models\User::find($resolved)?->name ?? "#{$resolved}") : 'ninguém',
                ];
            })->all()
        );
        $this->line('Total: ' . number_format((float) $orphans->sum('deed_amount'), 2, ',', '.') . ' €');
    }

    private function fixOrphans($orphans): int
    {
        $fixed = 0;
        $skipped = 0;

        foreach ($orphans as $funding) {
            [$month, $year] = $this->commissionPeriod($funding);

            // Commissions already generated for that month means the numbers
            // have been seen and possibly paid; rewriting the source now would
            // desync them. Those need a deliberate regeneration, not a backfill.
            if (Commission::where('month', $month)->where('year', $year)->exists()) {
                $this->warn("  #{$funding->id}: comissões de {$month}/{$year} já geradas — ignorado");
                $skipped++;
                continue;
            }

            $producerId = $funding->proposal
                ? ProcessAssignmentService::fundingProducerId($funding->proposal)
                : null;

            if (!$producerId) {
                $this->warn("  #{$funding->id}: continua sem produtor elegível — ignorado");
                $skipped++;
                continue;
            }

            $funding->user_id = $producerId;
            $funding->save();
            $this->line("  #{$funding->id} → " . (\App\Models\User::find($producerId)?->name ?? $producerId));
            $fixed++;
        }

        $this->newLine();
        $this->info("Reatribuídos: {$fixed}. Ignorados: {$skipped}.");

        return self::SUCCESS;
    }

    /**
     * The month the commission engine places this funding in: the explicit one
     * chosen by the financeira, else the deed date's — mirroring
     * BaseCommissionCalculator::applyFundingMonthFilter().
     */
    private function commissionPeriod(Funding $funding): array
    {
        if ($funding->commission_month && $funding->commission_year) {
            return [(int) $funding->commission_month, (int) $funding->commission_year];
        }

        $deed = Carbon::parse($funding->deed_date);

        return [(int) $deed->month, (int) $deed->year];
    }

    private function monthLabel(Funding $funding): string
    {
        [$month, $year] = $this->commissionPeriod($funding);

        return str_pad((string) $month, 2, '0', STR_PAD_LEFT) . '/' . $year;
    }
}
