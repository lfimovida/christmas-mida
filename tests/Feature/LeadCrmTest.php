<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Lead;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\RealEstateLead;
use App\Models\User;
use App\Services\LeadCaptureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Leads CRM — Part A findings (phone E.164, assign-by-id scope) and Part B
 * (auto-capture de-dup, convert-to-proposal).
 */
class LeadCrmTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // All assignable staff roles must exist because the "Atribuir a" query
        // filters by the full role set (mirrors the seeded production roles).
        foreach ([
            'CEO', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
            'OperationsDirector', 'NationalCoordinator', 'FinancialDirector',
            'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector',
            'CreditManager', 'CreditTeamManager', 'NorthCoordinator', 'SouthCoordinator',
            'Trainer', 'Trainee', 'RealEstateManager', 'RealEstateAgent', 'Inactive',
        ] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    // --- Finding 3: phone normalisation ---------------------------------

    public function test_phone_is_normalised_to_e164_on_create(): void
    {
        $lead = Lead::create([
            'source' => 'manual',
            'name' => 'Ana',
            'phone' => '912 653 866',
            'interest' => 'seguro',
            'status' => 'novo',
        ]);

        $this->assertSame('+351912653866', $lead->phone);
        $this->assertSame('912653866', $lead->phone_normalized);
    }

    public function test_phone_is_normalised_on_update_and_from_351_prefix(): void
    {
        $lead = Lead::create([
            'source' => 'manual',
            'name' => 'Ana',
            'phone' => '912653866',
            'interest' => 'seguro',
        ]);

        $lead->phone = '00351 913 000 111';
        $lead->save();

        $this->assertSame('+351913000111', $lead->fresh()->phone);
        $this->assertSame('913000111', $lead->fresh()->phone_normalized);
    }

    // --- Finding 2: assign only to staff inside scope -------------------

    public function test_consultant_cannot_assign_lead_outside_structure(): void
    {
        $consultant = $this->makeUser('Consultant');
        $stranger = $this->makeUser('Consultant');

        $lead = Lead::create([
            'source' => 'manual', 'name' => 'X', 'phone' => '911111111',
            'interest' => 'seguro', 'status' => 'novo',
            'owner_id' => $consultant->id, 'assigned_consultant_id' => $consultant->id,
        ]);

        $this->actingAs($consultant)
            ->patch(route('leads.assign', $lead->id), ['assigned_consultant_id' => $stranger->id])
            ->assertStatus(422);

        $this->assertSame($consultant->id, $lead->fresh()->assigned_consultant_id);
    }

    public function test_ceo_can_assign_to_any_active_staff_but_not_inactive(): void
    {
        $ceo = $this->makeUser('CEO');
        $staff = $this->makeUser('Consultant');
        $archived = $this->makeUser('Inactive');

        $lead = Lead::create([
            'source' => 'manual', 'name' => 'X', 'phone' => '911111112',
            'interest' => 'seguro', 'status' => 'novo',
        ]);

        $this->actingAs($ceo)
            ->patch(route('leads.assign', $lead->id), ['assigned_consultant_id' => $staff->id])
            ->assertRedirect();
        $this->assertSame($staff->id, $lead->fresh()->assigned_consultant_id);

        // An archived (Inactive) user is not assignable.
        $this->actingAs($ceo)
            ->patch(route('leads.assign', $lead->id), ['assigned_consultant_id' => $archived->id])
            ->assertStatus(422);
    }

    // --- Part B.5: auto-capture de-dup ----------------------------------

    public function test_capture_dedups_by_phone(): void
    {
        LeadCaptureService::capture([
            'source' => 'site_simulador', 'interest' => 'financiamento',
            'name' => 'Bruno', 'email' => null, 'phone' => '912 653 866',
        ]);
        LeadCaptureService::capture([
            'source' => 'site_simulador', 'interest' => 'financiamento',
            'name' => 'Bruno again', 'email' => null, 'phone' => '+351 912 653 866',
        ]);

        $this->assertSame(1, Lead::where('phone_normalized', '912653866')->count());
    }

    public function test_real_estate_capture_links_and_does_not_double_create(): void
    {
        $houseId = \Illuminate\Support\Facades\DB::table('houses')->insertGetId([
            'listing_type' => 'buy', 'location' => 'Lisboa', 'city' => 'Lisboa',
            'property_type' => 'apartment', 'price' => 100000, 'bedrooms' => 2,
            'bathrooms' => 1, 'area' => 80, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $rel = RealEstateLead::create([
            'house_id' => $houseId, 'agent_id' => null, 'source' => 'whatsapp_contact',
            'name' => 'Carla', 'email' => 'carla@example.com', 'phone' => '913222333',
        ]);

        LeadCaptureService::captureFromRealEstate($rel);
        LeadCaptureService::captureFromRealEstate($rel);

        $leads = Lead::where('real_estate_lead_id', $rel->id)->get();
        $this->assertCount(1, $leads);
        // Real-estate origin normalises into the XD taxonomy (Pessoais).
        $this->assertSame('pessoal', $leads->first()->source);
        $this->assertSame('imobiliario', $leads->first()->interest);
    }

    // --- Part B.6: convert to proposal ----------------------------------

    public function test_convert_financiamento_creates_and_links_funding_proposal(): void
    {
        // Force the canonical ids the app assumes (SECTOR_INSURANCE=1,
        // SECTOR_CREDIT=2). Explicit ids because RefreshDatabase's transaction
        // rollback lets MariaDB's AUTO_INCREMENT drift across the full suite.
        foreach ([[1, 'Seguros', 'insurances'], [2, 'Financiamentos', 'fundings']] as [$sid, $sname, $sslug]) {
            if (! BusinessSector::find($sid)) {
                $bs = new BusinessSector();
                $bs->id = $sid;
                $bs->name = $sname;
                $bs->slug = $sslug;
                $bs->save();
            }
        }
        $status = new ProposalStatus();
        $status->name = 'Pendente de Validação';
        $status->slug = 'funding-pending-validation';
        $status->business_sector_id = 2;
        $status->save();

        $consultant = $this->makeUser('Consultant');
        $lead = Lead::create([
            'source' => 'manual', 'name' => 'Diogo', 'phone' => '914555666',
            'email' => 'diogo@example.com', 'interest' => 'financiamento', 'status' => 'novo',
            'owner_id' => $consultant->id, 'assigned_consultant_id' => $consultant->id,
        ]);

        $this->actingAs($consultant)
            ->post(route('leads.convert', $lead->id))
            ->assertRedirect();

        $lead->refresh();
        $this->assertSame('proposta', $lead->status);
        $this->assertNotNull($lead->proposal_id);

        $proposal = Proposal::find($lead->proposal_id);
        $this->assertSame(2, (int) $proposal->business_sector_id);
        $this->assertSame('Diogo', $proposal->proposalDetails->accountHolders->first()->name);
    }

    /** Bootstrap the canonical credit sector + funding status the flow assumes. */
    private function seedCreditSector(): void
    {
        foreach ([[1, 'Seguros', 'insurances'], [2, 'Financiamentos', 'fundings']] as [$sid, $sname, $sslug]) {
            if (! BusinessSector::find($sid)) {
                $bs = new BusinessSector();
                $bs->id = $sid;
                $bs->name = $sname;
                $bs->slug = $sslug;
                $bs->save();
            }
        }
        if (! ProposalStatus::where('slug', 'funding-pending-validation')->exists()) {
            $status = new ProposalStatus();
            $status->name = 'Pendente de Validação';
            $status->slug = 'funding-pending-validation';
            $status->business_sector_id = 2;
            $status->save();
        }
    }

    // --- Convert fires the RGPD + GC-triage flow (HIGH finding) ----------

    public function test_convert_financiamento_dispatches_rgpd_consent(): void
    {
        $this->seedCreditSector();

        $consultant = $this->makeUser('Consultant');
        $lead = Lead::create([
            'source' => 'manual', 'name' => 'Elsa', 'phone' => '914777888',
            'email' => 'elsa@example.com', 'interest' => 'financiamento', 'status' => 'novo',
            'owner_id' => $consultant->id, 'assigned_consultant_id' => $consultant->id,
        ]);

        $this->actingAs($consultant)
            ->post(route('leads.convert', $lead->id))
            ->assertRedirect();

        $proposalId = $lead->fresh()->proposal_id;
        $this->assertNotNull($proposalId);
        // The lead-convert path must trigger RGPD consent just like the funding
        // create flows — a consent row per holder is the observable proof.
        $this->assertTrue(
            \App\Models\ProposalRgpdConsent::where('proposal_id', $proposalId)->exists(),
            'convert-to-proposal did not dispatch an RGPD consent for the new process'
        );
    }

    // --- Convert is blocked on a non-convertible source state -----------

    public function test_convert_is_blocked_on_a_perdido_lead(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = Lead::create([
            'source' => 'manual', 'name' => 'Fabio', 'phone' => '914888999',
            'email' => 'fabio@example.com', 'interest' => 'financiamento', 'status' => 'perdido',
            'owner_id' => $consultant->id, 'assigned_consultant_id' => $consultant->id,
        ]);

        $this->actingAs($consultant)
            ->post(route('leads.convert', $lead->id))
            ->assertSessionHasErrors('convert');

        $lead->refresh();
        $this->assertNull($lead->proposal_id);
        $this->assertSame('perdido', $lead->status);
    }
}
