<?php

namespace Tests\Feature\NeedsYou;

use App\Models\PerformanceAnalysis;
use App\Services\NeedsYou\Support\Thresholds;
use Illuminate\Support\Carbon;

/** #14 monthly_commitment_unfilled (Qb a: o mês corrente). */
class MonthlyCommitmentUnfilledProviderTest extends NeedsYouTestCase
{
    public function test_the_current_month_is_asked_until_submitted(): void
    {
        $consultant = $this->user('Consultant');
        $now = Carbon::now(Thresholds::TIMEZONE);

        $group = $this->group($consultant, 'monthly_commitment_unfilled');
        $this->assertNotNull($group);
        $this->assertSame('Compromisso de ' . Thresholds::monthName((int) $now->month), $group->items[0]->title);
        $this->assertSame('Seguros, crédito, recrutamentos e consentimentos.', $group->items[0]->subtitle);
        $this->assertSame(route('performance.analysis.personal'), $group->items[0]->url);

        $row = PerformanceAnalysis::create([
            'user_id' => $consultant->id, 'year' => $now->year, 'month' => $now->month,
            'api' => 1000, 'credits' => 2, 'rgpds' => 3, 'recruitment' => 1, 'personal' => true, 'team' => false,
            'submitted_at' => null,
        ]);
        $this->assertNotNull($this->group($consultant, 'monthly_commitment_unfilled'), 'Um rascunho sem submitted_at ainda conta.');

        $row->update(['submitted_at' => now()]);
        $this->assertNoItem($consultant, 'monthly_commitment_unfilled', 'Submetido.');
    }

    public function test_roles_whose_home_does_not_offer_the_form_get_nothing(): void
    {
        foreach (['FinancialDirector', 'CEO', 'Trainee', 'AcademyDirector'] as $role) {
            $this->assertNoItem($this->user($role), 'monthly_commitment_unfilled', $role);
        }
        $this->assertNotNull($this->group($this->user('TeamDirector'), 'monthly_commitment_unfilled'));
    }
}
