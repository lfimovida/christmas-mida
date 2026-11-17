<?php

namespace Tests\Feature;

use App\Models\FundingProposal;
use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1588 — o «Capital requisitado» que a equipa escreve É o empréstimo:
 * gravar `loan_capital` = requisitado, sem subtrair a entrada. Fixa a regra
 * nos dois caminhos de criação (wizard de emissão e /processos/criar), com
 * uma entrada > 0.
 */
class FundingLoanCapitalIsRequestedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('private');
        Mail::fake();

        foreach (['Consultant', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        DB::table('business_sectors')->insertOrIgnore(['id' => 2, 'name' => 'Financiamentos', 'slug' => 'financiamentos']);
        DB::table('proposal_statuses')->insert([
            'name' => 'Pendente de validação', 'slug' => 'funding-pending-validation', 'business_sector_id' => 2,
        ]);
        GeneralSetting::setValue('cc_upload_mandatory_funding', false);
    }

    public function test_the_emission_wizard_saves_loan_capital_equal_to_requested_with_a_down_payment(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        $this->actingAs($user)->withSession(['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 2],
                'proposal.first-holder' => [
                    'name' => 'Rita Titular',
                    'birth_date' => '1980-01-01',
                    'email' => 'rita@example.invalid',
                    'phone_number' => '910000001',
                ],
                'proposal.funding-details' => [
                    'requested_capital' => 120000,
                    'down_payment' => 30000,
                    'financing_type' => 'habitacao',
                ],
            ],
            'current_route' => 'proposal.funding-cc-upload',
            'previous_route' => 'proposal.funding-details',
        ]]);

        $this->post(route('proposal.funding-emit-post'))->assertRedirect()->assertSessionHasNoErrors();

        $funding = FundingProposal::query()->latest('id')->firstOrFail();
        $this->assertEquals(120000, (float) $funding->requested_capital);
        $this->assertEquals(30000, (float) $funding->down_payment);
        $this->assertEquals(120000, (float) $funding->loan_capital);
    }

    public function test_processos_criar_saves_loan_capital_equal_to_requested_with_a_down_payment(): void
    {
        $user = User::factory()->create();
        $user->assignRole('CreditManager');

        $this->actingAs($user)->post(route('process.store'), [
            'requested_capital' => 120000,
            'down_payment' => 30000,
            'financing_type' => 'habitacao',
            'client_name' => 'Rita Titular',
            'client_birth_date' => '1980-01-01',
            'client_email' => 'rita@example.invalid',
            'client_phone' => '910000001',
        ])->assertSessionHasNoErrors();

        $funding = FundingProposal::query()->latest('id')->firstOrFail();
        $this->assertEquals(120000, (float) $funding->requested_capital);
        $this->assertEquals(30000, (float) $funding->down_payment);
        $this->assertEquals(120000, (float) $funding->loan_capital);
    }
}
