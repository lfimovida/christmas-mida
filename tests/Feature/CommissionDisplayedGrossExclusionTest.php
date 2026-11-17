<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Commissions\BaseCommissionCalculator;
use App\Services\Commissions\CommissionSummary;
use App\Services\Commissions\CommissionToDBConverter;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100574 — the gross shown for a commission («Comissão Bruta», «Resumo da
 * Comissão», the month list, the PDF total, Mida) leaves the rows the DF
 * excluded out, like the stored net does. Excluding or restoring a row only
 * changes the stored totals at the next generation, so until then the
 * summary says so (`exclusions_pending`).
 *
 * LF-1599 — the gross shown is now the STORED gross (Commission::
 * displayedGross), the one the net is computed from: between an exclusion
 * and the next generation gross and net stay together (both still count the
 * row) instead of the gross dropping alone below the net.
 */
class CommissionDisplayedGrossExclusionTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $consultant;
    private Policy $kept;
    private Policy $excluded;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BaseCommissionCalculator::forgetReceiptCoverage();
        CommissionStatus::firstWhere('slug', 'pending-receipt')
            ?? CommissionStatus::forceCreate(['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt']);

        $sector = BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        $type = InsuranceType::forceCreate(['business_sector_id' => $sector->id, 'name' => 'Vida', 'slug' => 'vida', 'rv_code' => 'VH']);
        $status = PolicyStatus::forceCreate(['name' => 'Ativa']);

        $this->ceo = User::factory()->create(['can_access_insurance' => true]);
        $this->ceo->assignRole('CEO');
        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');

        foreach (['kept' => '07/555881', 'excluded' => '07/555882'] as $prop => $number) {
            $this->{$prop} = Policy::create([
                'number' => $number,
                'start_date' => '2026-07-02',
                'base_api' => 100,
                'complementary_api' => 0,
                'taxpayer_number' => '123456789',
                'insurance_type_id' => $type->id,
                'policy_status_id' => $status->id,
                'user_id' => $this->consultant->id,
            ]);
        }
    }

    /** July 2026: 60 € + 40 € of personal production, net 100 €. */
    private function generate(): Commission
    {
        $summary = new CommissionSummary(7, 2026);
        $summary->total_api = 1000;
        $summary->gross_commission = 100;
        $summary->net_amount = 100;
        foreach ([[$this->kept, 60], [$this->excluded, 40]] as [$policy, $amount]) {
            $summary->getPersonal()->addActivePolicy(['policy' => $policy, 'total_api' => 500, 'total_commission' => $amount]);
        }
        CommissionToDBConverter::saveToDatabase($summary, $this->consultant->id);

        return Commission::where('user_id', $this->consultant->id)->where('year', 2026)->where('month', 7)->firstOrFail();
    }

    private function row(Commission $commission): CommissionPolicy
    {
        return CommissionPolicy::where('commission_id', $commission->id)->where('policy_number', '07/555882')->firstOrFail();
    }

    /** The DF acts a minute after the generation, as on the real screen. */
    private function exclude(Commission $commission): void
    {
        $this->travel(1)->minutes();
        $this->actingAs($this->ceo)->postJson('/web-api/commission-policy/' . $this->row($commission)->id . '/exclude', ['reason' => 'teste'])->assertOk();
    }

    private function restore(Commission $commission): void
    {
        $this->travel(1)->minutes();
        $this->actingAs($this->ceo)->postJson('/web-api/commission-policy/' . $this->row($commission)->id . '/restore')->assertOk();
    }

    private function summary(Commission $commission)
    {
        return $this->actingAs($this->ceo)->getJson('/web-api/commission-summary/' . $commission->id)->assertOk();
    }

    public function test_after_an_exclusion_and_a_regeneration_the_gross_shown_agrees_with_the_net(): void
    {
        $this->exclude($this->generate());
        $commission = $this->generate();

        // The stored totals already leave the excluded row out (gross 60 €,
        // net 57 € after the 5% retention).
        $this->assertEqualsWithDelta(60.00, (float) $commission->gross_commission, 0.001);
        $this->assertEqualsWithDelta(57.00, (float) $commission->net_amount, 0.001);
        $summary = $this->summary($commission);
        $this->assertEqualsWithDelta(60.00, $summary->json('gross_commission'), 0.001, '«Valor Bruto» still counts the excluded row.');
        $this->assertEqualsWithDelta(57.00, $summary->json('net_amount'), 0.001);
        $this->assertFalse($summary->json('exclusions_pending'));

        $list = $this->actingAs($this->ceo)->getJson('/web-api/commission-list?year=2026&month=7')->assertOk();
        $this->assertEqualsWithDelta(60.00, collect($list->json('commissions'))->firstWhere('id', $commission->id)['gross_commission'], 0.001);
    }

    public function test_excluding_a_row_is_flagged_until_the_month_is_generated_again(): void
    {
        $commission = $this->generate();
        $this->assertFalse($this->summary($commission)->json('exclusions_pending'));

        $this->exclude($commission);

        $summary = $this->summary($commission);
        $this->assertTrue($summary->json('exclusions_pending'));
        // LF-1599: gross and net move together at the next generation.
        $this->assertEqualsWithDelta(100.00, $summary->json('gross_commission'), 0.001, 'Excluding does not recalculate the stored gross.');
        $this->assertEqualsWithDelta(100.00, $summary->json('net_amount'), 0.001, 'Excluding does not recalculate the stored net.');
        $this->assertSame(1, CommissionPolicy::where('commission_id', $commission->id)->whereNotNull('excluded_at')->count(), 'The PDF lines drop the excluded row (detail).');

        $this->assertFalse($this->summary($this->generate())->json('exclusions_pending'));
    }

    public function test_restoring_a_row_is_flagged_until_the_month_is_generated_again(): void
    {
        $this->exclude($this->generate());
        $commission = $this->generate();
        $updatedAt = (string) $commission->updated_at;

        $this->restore($commission);
        $this->assertSame($updatedAt, (string) $commission->fresh()->updated_at, 'Restoring recalculated nothing; the commission must not look updated.');

        $summary = $this->summary($commission);
        $this->assertTrue($summary->json('exclusions_pending'));
        // LF-1599: gross and net move together at the next generation.
        $this->assertEqualsWithDelta(60.00, $summary->json('gross_commission'), 0.001, 'Restoring does not recalculate the stored gross.');
        $this->assertEqualsWithDelta(57.00, $summary->json('net_amount'), 0.001, 'Restoring does not recalculate the stored net.');

        $summary = $this->summary($this->generate());
        $this->assertFalse($summary->json('exclusions_pending'));
        $this->assertEqualsWithDelta(100.00, $summary->json('gross_commission'), 0.001);
        $this->assertEqualsWithDelta(100.00, $summary->json('net_amount'), 0.001);
    }

    public function test_undoing_an_exclusion_before_the_next_generation_leaves_nothing_pending(): void
    {
        $commission = $this->generate();
        $this->exclude($commission);
        $this->restore($commission);

        $summary = $this->summary($commission);
        $this->assertFalse($summary->json('exclusions_pending'));
        $this->assertEqualsWithDelta(100.00, $summary->json('gross_commission'), 0.001);
        $this->assertEqualsWithDelta(100.00, $summary->json('net_amount'), 0.001);
    }

    public function test_a_month_closed_by_another_receipt_is_reported_so_the_notice_does_not_say_generate_again(): void
    {
        $commission = $this->generate();
        $this->assertFalse($this->summary($commission)->json('month_locked'));
        $this->exclude($commission);

        // Another agent of the same month uploads a receipt: the month closes
        // and «Gerar comissões» refuses it from now on.
        $other = User::factory()->create();
        $other->assignRole('Consultant');
        $otherCommission = Commission::create([
            'year' => 2026, 'month' => 7, 'user_id' => $other->id,
            'commission_status_id' => CommissionStatus::firstWhere('slug', 'pending-receipt')->id,
        ]);
        CommissionReceipt::create([
            'commission_id' => $otherCommission->id, 'user_id' => $other->id,
            'file_name' => 'recibo.pdf', 'path' => 'recibos/recibo.pdf', 'bucket' => 'local',
        ]);

        $summary = $this->summary($commission);
        $this->assertTrue($summary->json('exclusions_pending'));
        $this->assertTrue($summary->json('month_locked'), 'The summary must say the month can no longer be generated.');
    }
}
