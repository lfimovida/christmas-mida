<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Prod 02/10: a consultor chose «Imobiliário» in the proposal sector chooser,
 * filled the whole CREDIT wizard (the chooser sends every sector but insurance
 * there) and the emission died with a 500 at the status lookup, because the
 * credit status row does not exist for sector 3. The chooser now offers only
 * the sectors the wizard can emit, the POST refuses the others, and the
 * emission says what happened when a stale session still carries another one.
 */
class ProposalSectorChooserTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolesSeeder::class);
        Role::findOrCreate('Consultant', 'web');
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        BusinessSector::firstOrCreate(['id' => 3], ['name' => 'Imobiliário', 'slug' => 'imobiliario']);

        $this->user = User::factory()->create();
        $this->user->assignRole('Consultant');
    }

    public function test_the_chooser_offers_only_the_sectors_the_wizard_can_emit(): void
    {
        $response = $this->actingAs($this->user)->get(route('proposal.business-sector'));

        $response->assertOk();
        $ids = collect($response->viewData('page')['props']['sectors'])->pluck('id')->sort()->values()->all();
        $this->assertSame([1, 2], $ids);
    }

    public function test_choosing_imobiliario_is_refused_and_leaves_no_sector_in_the_session(): void
    {
        $this->actingAs($this->user)->get(route('proposal.business-sector'));

        $response = $this->actingAs($this->user)->post(route('proposal.business-sector-post'), ['business_sector' => 3]);

        $response->assertSessionHasErrors('business_sector');
        $this->assertNull(session('proposal.steps.proposal.business-sector.business_sector'));
    }

    public function test_the_two_real_sectors_still_go_through(): void
    {
        $this->actingAs($this->user)->get(route('proposal.business-sector'));
        $this->actingAs($this->user)->post(route('proposal.business-sector-post'), ['business_sector' => 2])
            ->assertRedirect(route('proposal.first-holder'));

        $this->actingAs($this->user)->get(route('proposal.business-sector'));
        $this->actingAs($this->user)->post(route('proposal.business-sector-post'), ['business_sector' => 1])
            ->assertRedirect(route('proposal.insurance-type'));
    }

    public function test_a_stale_session_with_another_sector_gets_a_clear_message_instead_of_a_500(): void
    {
        $this->withSession(['proposal' => [
            'steps' => ['proposal.business-sector' => ['business_sector' => '3']],
            'current_route' => 'proposal.funding-emit',
            'creator_id' => $this->user->id,
        ]]);

        $response = $this->actingAs($this->user)
            ->withHeader('X-Inertia', 'true')
            ->post(route('proposal.funding-emit-post'));

        $response->assertSessionHasErrors('general');
        $this->assertStringContainsString('Financiamentos', session('errors')->first('general'));
        $this->assertSame(0, \App\Models\Proposal::count());
    }
}
