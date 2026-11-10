<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1670 — switching the proposal sector to Financiamentos clears every
 * wizard step, so going back (browser history, bookmark) to a later insurance
 * page arrived without `steps['proposal.insurance-type']` and crashed with
 * `Undefined array key "proposal.insurance-type"` (GlitchTip 857, on
 * /proposta/seguros/quarta-pessoa-segura). Those pages now send the user back
 * to the insurance type choice, or to the sector chooser when the session is
 * no longer an insurance proposal.
 */
class InsurancePagesWithoutInsuranceTypeTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');
        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        DB::table('insurance_types')->insertOrIgnore([
            'id' => 4, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'vida-pleno-lf1670', 'rv_code' => 'RV04',
        ]);
    }

    private function insuranceWizard(): array
    {
        $person = ['name' => 'Pessoa Teste'];

        return [
            'current_route' => 'proposal.fourth-insured-person',
            'creator_id' => $this->consultant->id,
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 1],
                'proposal.insurance-type' => ['insurance' => 4],
                'proposal.policyholder-question' => ['is_first_insured' => true],
                'proposal.first-insured-person' => $person,
                'proposal.second-insured-person' => $person,
                'proposal.third-insured-person' => $person,
            ],
        ];
    }

    public function test_after_switching_to_financiamentos_the_fourth_insured_person_page_redirects_to_the_insurance_type(): void
    {
        $this->actingAs($this->consultant)->withSession(['proposal' => $this->insuranceWizard()]);

        // Back to the sector chooser, switch to Financiamentos: every step is cleared.
        $this->get(route('proposal.business-sector'));
        $this->post(route('proposal.business-sector-post'), ['business_sector' => 2])
            ->assertRedirect(route('proposal.first-holder'));
        $this->assertArrayNotHasKey('proposal.insurance-type', session('proposal.steps'));

        // Browser history forward to the fourth insured person: the session is a
        // credit proposal now, so back to the sector chooser, not the insurance
        // type (picking one there would keep sector 2 and fail at submission).
        $this->get(route('proposal.fourth-insured-person'))
            ->assertRedirect(route('proposal.business-sector'));
    }

    public function test_every_later_person_page_without_an_insurance_type_redirects_to_it(): void
    {
        $proposal = $this->insuranceWizard();
        unset($proposal['steps']['proposal.insurance-type']);

        foreach (['proposal.second-insured-person', 'proposal.third-insured-person', 'proposal.fourth-insured-person', 'proposal.policyholder'] as $route) {
            $this->actingAs($this->consultant)
                ->withSession(['proposal' => $proposal])
                ->get(route($route))
                ->assertRedirect(route('proposal.insurance-type'));
        }

    }

    public function test_with_the_insurance_type_the_fourth_insured_person_page_still_renders(): void
    {
        $this->actingAs($this->consultant)
            ->withSession(['proposal' => $this->insuranceWizard()])
            ->get(route('proposal.fourth-insured-person'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Proposal/Insurances/PersonForm')
                ->where('insuranceTypeId', 4)
                ->where('currentInsuredPerson', 4));
    }
}
