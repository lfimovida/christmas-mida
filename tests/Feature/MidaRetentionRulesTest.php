<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionSetting;
use App\Models\CommissionStatus;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-101032: get_debt_and_retention carries the retention rule the platform
 * really applies (BaseCommissionCalculator::computeRetentionFund) and says
 * there is no release mechanism, so Mida stops inventing one (5/8 roles did in
 * the 16/11 evaluation, question comm_retention).
 */
class MidaRetentionRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');
        $this->agent = User::factory()->create(['name' => 'Agente Retenção']);
        $this->agent->assignRole('Consultant');
    }

    private function rules(): array
    {
        $result = app(MidaToolRegistry::class)->execute('get_debt_and_retention', [], $this->agent);
        $this->assertTrue($result['ok'], $result['content']);

        return json_decode($result['content'], true);
    }

    private function setting(string $key, string $value): void
    {
        CommissionSetting::create([
            'category' => 'retention',
            'role' => null,
            'insurance_type_slug' => null,
            'setting_key' => $key,
            'setting_value' => $value,
        ]);
    }

    public function test_rule_comes_from_the_settings_not_literals(): void
    {
        $this->setting('percentage', '0.07');
        $this->setting('accumulated_cap', '1500');
        $this->agent->forceFill(['opening_retention_fund' => 400])->save();
        // The total is the opening balance plus what earlier commissions withheld,
        // as BaseCommissionCalculator counts it (review t43: opening alone stayed green).
        $status = CommissionStatus::firstWhere('slug', 'paid')
            ?? CommissionStatus::forceCreate(['name' => 'Paid', 'slug' => 'paid']);
        Commission::create([
            'year' => 2026, 'month' => 10, 'user_id' => $this->agent->id, 'commission_status_id' => $status->id,
            'total_api' => 1000, 'gross_commission' => 300, 'retention_fund' => 200, 'net_amount' => 100,
            'commission_refund_total' => 0, 'total_charged' => 0, 'cancellation_debt_created' => 0, 'cancellation_debt_deducted' => 0,
        ]);

        $data = $this->rules();

        $this->assertSame(600, (int) $data['retention_fund_total']);
        $this->assertEquals(7, $data['retention_rules']['percentage_of_gross']);
        $this->assertEquals(1500, $data['retention_rules']['cap']);
        $this->assertEquals(900, $data['retention_rules']['remaining_to_cap']);
        $this->assertFalse($data['retention_rules']['withholding_stopped']);
    }

    public function test_at_the_cap_withholding_has_stopped(): void
    {
        $this->setting('accumulated_cap', '1000');
        $this->agent->forceFill(['opening_retention_fund' => 1000])->save();

        $rules = $this->rules()['retention_rules'];

        $this->assertEquals(0, $rules['remaining_to_cap']);
        $this->assertTrue($rules['withholding_stopped']);
    }

    public function test_no_cap_configured_means_no_cap_figures(): void
    {
        $this->setting('accumulated_cap', '0');

        $rules = $this->rules()['retention_rules'];

        $this->assertNull($rules['cap']);
        $this->assertNull($rules['remaining_to_cap']);
        $this->assertFalse($rules['withholding_stopped']);
        $this->assertStringContainsString('sem teto', $rules['rule']);
    }

    public function test_it_says_the_platform_has_no_release_rule(): void
    {
        $rules = $this->rules()['retention_rules'];

        $this->assertStringContainsString('não regista libertações', $rules['release']);
        $this->assertStringContainsString('não indique datas', $rules['release']);

        $def = collect(app(MidaToolRegistry::class)->definitionsForUser($this->agent))
            ->pluck('function')->firstWhere('name', 'get_debt_and_retention');
        $this->assertNotNull($def);
        $this->assertStringContainsString('nunca invente quando ou como é libertado', $def['description']);
    }
}
