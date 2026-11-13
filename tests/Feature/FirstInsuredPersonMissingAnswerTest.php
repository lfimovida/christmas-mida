<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1668 — re-submitting the insurance type clears every later step, so a
 * browser back/forward to "primeira pessoa segura" arrived without the answer
 * to "o tomador é a 1.ª pessoa segura?" and crashed with
 * `Undefined array key "proposal.policyholder-question"`. The page now sends
 * the user back to that question.
 */
class FirstInsuredPersonMissingAnswerTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');
        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'seguros']);
        DB::table('insurance_types')->insertOrIgnore([
            'id' => 4, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'vida-pleno-lf1668', 'rv_code' => 'RV04',
        ]);
    }

    private function proposal(array $steps): array
    {
        return [
            'business_sector' => 1,
            'current_route' => 'proposal.insurance-type',
            'steps' => ['proposal.business-sector' => ['business_sector' => 1]] + $steps,
        ];
    }

    public function test_after_resubmitting_the_insurance_type_the_page_redirects_to_the_policyholder_question(): void
    {
        $this->actingAs($this->consultant)
            ->withSession(['proposal' => $this->proposal([
                'proposal.policyholder-question' => ['is_first_insured' => true],
            ])])
            ->post(route('proposal.insurance-type-post'), ['insurance' => 4])
            ->assertRedirect(route('proposal.policyholder-question'));

        // Browser history back to the first insured person, before answering again.
        $this->actingAs($this->consultant)
            ->get(route('proposal.first-insured-person'))
            ->assertRedirect(route('proposal.policyholder-question'));
    }

    public function test_with_the_answer_the_page_still_renders(): void
    {
        foreach ([true, false] as $isFirstInsured) {
            $steps = [
                'proposal.insurance-type' => ['insurance' => 4],
                'proposal.policyholder-question' => ['is_first_insured' => $isFirstInsured],
            ];

            if (! $isFirstInsured) {
                $steps['proposal.policyholder'] = ['name' => 'Test Policyholder'];
            }

            $this->actingAs($this->consultant)
                ->withSession(['proposal' => $this->proposal($steps)])
                ->get(route('proposal.first-insured-person'))
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->component('Proposal/Insurances/PersonForm')
                    ->where('policyHolderIsAnInsuredPerson', $isFirstInsured)
                    ->where('previousRoute', $isFirstInsured ? 'proposal.policyholder-question' : 'proposal.policyholder'));
        }
    }
}
