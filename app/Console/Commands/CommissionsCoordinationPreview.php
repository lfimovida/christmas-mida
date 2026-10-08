<?php

namespace App\Console\Commands;

use App\Models\CommissionSetting;
use App\Models\CommissionSettingAudit;
use App\Models\RoleHistory;
use App\Models\User;
use App\Services\Commissions\ConsultantCommission;
use App\Services\Commissions\NationalCoordinatorCommission;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * LF-1470 — pré-visualização, só de leitura, da comissão de coordenação
 * nacional de um mês: por Coordenador Nacional, a base (produção da empresa
 * sem as apólices dele), as taxas das Definições, o valor e as apólices
 * próprias excluídas. Não grava nada: corre dentro de uma transação que é
 * sempre desfeita, para servir na réplica e antes de regenerar o mês.
 */
class CommissionsCoordinationPreview extends Command
{
    protected $signature = 'commissions:coordination-preview {year : Ano (ex.: 2026)} {month : Mês (1-12)}';

    protected $description = 'Pré-visualiza (sem gravar) a comissão de coordenação dos Coordenadores Nacionais num mês (LF-1470)';

    public function handle(): int
    {
        $year = (int) $this->argument('year');
        $month = (int) $this->argument('month');
        if ($month < 1 || $month > 12 || $year < 2000) {
            $this->error('Ano/mês inválidos.');
            return self::FAILURE;
        }
        $endOfMonth = Carbon::create($year, $month, 1)->endOfMonth();

        DB::beginTransaction();
        try {
            $coordinators = $this->coordinatorsAt($endOfMonth);
            $this->info(sprintf('Coordenação nacional %02d/%d — %d coordenador(es). Só leitura: nada é gravado.', $month, $year, $coordinators->count()));

            foreach ($coordinators as $user) {
                $this->previewFor($user, $month, $year);
            }
        } finally {
            DB::rollBack();
        }

        return self::SUCCESS;
    }

    /** Quem é Coordenador Nacional no fim do mês, com a mesma regra do gerador. */
    private function coordinatorsAt(Carbon $date)
    {
        $candidateIds = User::whereHas('roles', fn ($q) => $q->where('name', 'NationalCoordinator'))->pluck('id')
            ->merge(RoleHistory::where('role_name', 'NationalCoordinator')->pluck('user_id'))
            ->unique();

        return User::whereIn('id', $candidateIds)->orderBy('id')->get()
            ->filter(fn (User $u) => (RoleHistory::roleAt($u, $date) ?? $u->getRoleNames()->first()) === 'NationalCoordinator')
            ->values();
    }

    private function previewFor(User $user, int $month, int $year): void
    {
        $this->line('');
        $this->info("== #{$user->id} {$user->name}");

        $calc = new NationalCoordinatorCommission($user, $month, $year);
        $network = $calc->networkSummary();
        $active = $network->getActivePolicies();

        $baseApi = round($active->sum('base_api'), 2);
        $compApi = round($active->sum('complementary_api'), 2);
        $this->line(sprintf('Base (empresa sem as dos coordenadores nacionais): %d apólice(s) · API base %s € · API complementar %s €',
            $active->count(), $this->eur($baseApi), $this->eur($compApi)));

        $rows = $active->groupBy(fn ($r) => $r['policy']->insuranceType->acronym ?? $r['policy']->insuranceType->slug)
            ->map(fn ($g, $type) => [
                $type,
                $g->count(),
                $this->eur($g->sum('base_api')),
                $this->pct($g->first()['base_rate']) . ' ' . $this->since($g->first()['policy']->insuranceType->slug, 'base_commission', $calc),
                $this->eur($g->sum('complementary_api')),
                $this->pct($g->first()['complementary_rate']) . ' ' . $this->since($g->first()['policy']->insuranceType->slug, 'complementary_commission', $calc),
                $this->eur($g->sum('total_commission')),
            ])->values()->all();
        if ($rows) {
            $this->table(['Tipo', 'N.º', 'API base', 'Taxa base', 'API compl.', 'Taxa compl.', 'Comissão'], $rows);
        }

        $receivable = round($network->commission_receivable, 2);
        $refund = round($network->commission_refund, 2);
        $this->line(sprintf('Comissão de coordenação: %s € · estornos de rede: %d linha(s), -%s € · líquido de rede: %s €',
            $this->eur($receivable), $network->getCancelledPolicies()->count(), $this->eur($refund), $this->eur($receivable - $refund)));
        foreach ($network->getCancelledPolicies() as $c) {
            $this->line(sprintf('  estorno %s (%d meses pagos): -%s €', $c['policy']->number, $c['months_paid'], $this->eur($c['total_commission'])));
        }

        $own = $calc->ownPoliciesInMonth();
        $this->line(sprintf('Apólices próprias excluídas da base: %d', $own->count()));
        foreach ($own as $p) {
            $this->line(sprintf('  %s · %s · início %s · API base %s € + compl. %s €%s',
                $p->number, $p->insuranceType->acronym ?? '?', $p->start_date ? Carbon::parse($p->start_date)->toDateString() : '—',
                $this->eur((float) $p->base_api), $this->eur((float) $p->complementary_api),
                $p->cancel_date ? ' · anulada ' . Carbon::parse($p->cancel_date)->toDateString() : ''));
        }

        // LF-1475: as dos outros Coordenadores Nacionais do mês também ficam fora.
        $others = $calc->otherCoordinatorPoliciesInMonth();
        $this->line(sprintf('Apólices de outros coordenadores nacionais excluídas da base: %d', $others->count()));
        foreach ($others as $p) {
            $this->line(sprintf('  %s · %s · início %s · utilizador #%d',
                $p->number, $p->insuranceType->acronym ?? '?', $p->start_date ? Carbon::parse($p->start_date)->toDateString() : '—', $p->user_id));
        }

        $personal = (new ConsultantCommission($user, $month, $year))->personalProductionSummary();
        $this->line(sprintf('Produção própria paga como agente (P): %d linha(s) · %s € (rappel %s €, estornos -%s €)',
            $personal->nrActivePolicies(), $this->eur($personal->commission_receivable),
            $this->eur($personal->bonus_receivable), $this->eur($personal->commission_refund + $personal->bonus_refund)));
    }

    /**
     * De quando é a taxa usada no mês: a data da última alteração auditada até
     * ao fim do mês (é essa que CommissionSetting::getRate() devolve), ou a
     * criação da definição; «config» quando não há linha nas Definições.
     */
    private function since(string $slug, string $key, NationalCoordinatorCommission $calc): string
    {
        $endOfMonth = $calc->periodEnd();
        $setting = CommissionSetting::where('category', 'global')->where('role', 'NationalCoordinator')
            ->where('insurance_type_slug', $slug)->where('setting_key', $key)->whereNull('user_id')->first();
        if (! $setting) {
            return '(config)';
        }
        $audit = CommissionSettingAudit::where('commission_setting_id', $setting->id)
            ->where('created_at', '<=', $endOfMonth->copy()->endOfDay())
            ->orderByDesc('created_at')->orderByDesc('id')
            ->first();
        $since = $audit?->created_at ?? $setting->created_at;

        return '(desde ' . ($since ? Carbon::parse($since)->toDateString() : '—') . ')';
    }

    private function eur(float $v): string
    {
        return number_format(round($v, 2), 2, ',', ' ');
    }

    private function pct(float $rate): string
    {
        return rtrim(rtrim(number_format($rate * 100, 2, ',', ''), '0'), ',') . ' %';
    }
}
