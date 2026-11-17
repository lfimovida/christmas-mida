<?php

namespace Tests\Feature\NeedsYou;

use App\Models\Commission;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\Funding;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\RvsSync;
use App\Models\User;
use App\Services\NeedsYou\Support\Thresholds;
use Illuminate\Support\Carbon;

/**
 * §6 — #12 commission_close_step: os seis passos (Qa a) sobre o mês anterior,
 * um de cada vez, até estar tudo pago. O Consultor nunca o recebe.
 */
class CommissionCloseStepProviderTest extends NeedsYouTestCase
{
    private User $fd;
    private int $year;
    private int $month;
    private string $name;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fd = $this->user('FinancialDirector');
        $previous = Carbon::now(Thresholds::TIMEZONE)->startOfMonth()->subMonth();
        $this->year = (int) $previous->year;
        $this->month = (int) $previous->month;
        $this->name = Thresholds::monthName($this->month);
        foreach ([['Pendente de Pagamento', 'pending-payment'], ['Pago', 'paid']] as [$n, $slug]) {
            CommissionStatus::forceCreate(['name' => $n, 'slug' => $slug]);
        }
    }

    private function step(): array
    {
        $group = $this->group($this->fd, 'commission_close_step');
        $this->assertNotNull($group, 'Devia haver um passo por fazer.');
        $item = $group->items[0];

        return [$item->title, $item->subtitle, $item->url, $item->actionLabel];
    }

    public function test_a_fresh_install_has_nothing_to_close(): void
    {
        // Nunca houve sincronização nem comissões: o fecho nunca começou (LF-1687).
        $this->assertNoItem($this->fd, 'commission_close_step', 'Sem RVS e sem comissões não há mês por fechar.');

        // Bastou uma comissão antiga para o fecho existir: o passo 1 volta.
        Commission::create([
            'user_id' => $this->user('Consultant')->id, 'year' => $this->year - 1, 'month' => 1,
            'commission_status_id' => CommissionStatus::where('slug', 'paid')->value('id'), 'net_amount' => 10,
        ]);
        [$title] = $this->step();
        $this->assertSame("Atualizar dados da Real Vida de {$this->name}", $title);
    }

    public function test_the_steps_follow_each_other_until_the_month_is_paid(): void
    {
        // Uma sincronização antiga: o fecho já existe nesta instalação.
        $older = Carbon::create($this->year, $this->month, 1)->subMonth();
        RvsSync::create(['year' => (int) $older->year, 'month' => (int) $older->month]);

        // 1 — Real Vida do mês
        [$title, $subtitle, $url] = $this->step();
        $this->assertSame("Atualizar dados da Real Vida de {$this->name}", $title);
        $this->assertSame('Fecho · passo 1 de 6', $subtitle);
        $this->assertSame(route('rvs.sync'), $url);

        RvsSync::create(['year' => $this->year, 'month' => $this->month]);

        // 2 — 3 escrituras por marcar
        $deeds = collect(range(1, 3))->map(fn () => Proposal::factory()->credit()->create(['stage' => 'Escriturado']));
        [$title, $subtitle, $url, $action] = $this->step();
        $this->assertSame("Marcar os escriturados de {$this->name}", $title);
        $this->assertSame('Fecho · passo 2 de 6 · 3 escrituras por marcar', $subtitle);
        $this->assertSame(route('financial.escriturados'), $url);
        $this->assertSame('Marcar', $action);

        foreach ($deeds as $i => $deed) {
            Funding::create(['number' => 'F' . $i, 'deed_date' => now()->toDateString(), 'deed_amount' => 100000, 'proposal_id' => $deed->id]);
        }

        // 3 — gerar
        [$title, $subtitle, $url] = $this->step();
        $this->assertSame("Gerar as comissões de {$this->name}", $title);
        $this->assertSame(route('commissions.generate'), $url);

        $pending = CommissionStatus::where('slug', 'pending-payment')->value('id');
        $commission = Commission::create([
            'user_id' => $this->user('Consultant')->id, 'year' => $this->year, 'month' => $this->month,
            'commission_status_id' => $pending, 'net_amount' => 500,
        ]);

        // 4 — publicar
        [$title, , $url] = $this->step();
        $this->assertSame("Publicar as comissões de {$this->name}", $title);
        $this->assertSame(route('commissions.financial'), $url);

        GeneralSetting::publishCommissionMonth($this->year, $this->month);

        // 5 — recibos
        [$title, $subtitle] = $this->step();
        $this->assertSame("Recibos de {$this->name} em falta", $title);
        $this->assertSame('Fecho · passo 5 de 6 · 1 recibo por receber', $subtitle);

        CommissionReceipt::create(['commission_id' => $commission->id, 'user_id' => $commission->user_id, 'file_name' => 'r.pdf', 'path' => 'r.pdf', 'bucket' => 'local']);

        // 6 — pagar
        [$title, $subtitle, , $action] = $this->step();
        $this->assertSame("Pagar as comissões de {$this->name}", $title);
        $this->assertSame('Fecho · passo 6 de 6 · 1 comissão por pagar', $subtitle);
        $this->assertSame('Pagar', $action);

        $commission->update(['commission_status_id' => CommissionStatus::where('slug', 'paid')->value('id')]);

        $this->assertNoItem($this->fd, 'commission_close_step', 'Tudo pago: nada a fazer.');
    }

    public function test_only_the_financial_close_roles_get_it(): void
    {
        // Numa instalação nova não há mês por fechar (LF-1687): uma comissão antiga
        // faz o fecho existir, para que o «não recebe» dos outros papéis valha algo.
        Commission::create([
            'user_id' => $this->user('Consultant')->id, 'year' => $this->year - 1, 'month' => 1,
            'commission_status_id' => CommissionStatus::where('slug', 'paid')->value('id'), 'net_amount' => 10,
        ]);
        $this->assertNotNull($this->group($this->fd, 'commission_close_step'));
        $this->assertNotNull($this->group($this->user('CEO'), 'commission_close_step'));
        foreach (['Consultant', 'CreditTeamManager', 'OperationsDirector', 'AdministrativeCoordinator'] as $role) {
            $this->assertNoItem($this->user($role), 'commission_close_step', $role);
        }
    }
}
