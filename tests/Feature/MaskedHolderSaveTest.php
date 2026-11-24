<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100918 — the process detail masks the holder for the coordinator roles
 * (ProcessManagementAccess::hidesDocumentPanels): «Nome (Anónimo)»,
 * anonymized@example.com, N/A, and the birth date. The holder card posts those
 * values back on every save, so the save must keep the stored ones for those
 * roles, or one coordinator save overwrites the client's real data.
 */
class MaskedHolderSaveTest extends TestCase
{
    use RefreshDatabase;

    private const COORDINATORS = ['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        foreach ([...self::COORDINATORS, 'CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function userWith(string $role): User
    {
        $u = User::factory()->create();
        $u->assignRole($role);

        return $u->fresh();
    }

    /** @return array{0: Proposal, 1: AccountHolder} */
    private function processOf(User $creator): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus;
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $creator->id, 'stage' => 'Em Análise', 'priority' => 'media',
        ]);
        $funding = FundingProposal::create(['proposal_id' => $proposal->id, 'requested_capital' => 150000.00, 'financing_type' => 'Nova Aquisição']);
        $holder = new AccountHolder;
        $holder->name = 'Maria Joana Titular';
        $holder->email = 'maria.titular@test.local';
        $holder->phone_number = '912345678';
        $holder->birth_date = '1980-05-14';
        $holder->funding_proposal_id = $funding->id;
        $holder->first_holder = true;
        $holder->save();

        return [$proposal, $holder];
    }

    /** What the detail page gives this user for the holder (the card's initial values). */
    private function cardFor(User $u, Proposal $p): array
    {
        $props = json_decode(json_encode($this->actingAs($u)->get(route('process.detail', ['processId' => $p->id]))
            ->assertOk()->viewData('page')['props']), true);
        $holders = $props['proposal']['fundingProposal']['accountHolders'] ?? null;
        $this->assertIsArray($holders, 'detail payload has the holders');

        return $holders[0];
    }

    private function save(User $u, Proposal $p, AccountHolder $h, array $card)
    {
        return $this->actingAs($u)->patch(route('process.update-holder', ['proposalId' => $p->id, 'holderId' => $h->id]), [
            'name' => $card['name'], 'email' => $card['email'], 'phone' => $card['phone'],
            'birth_date' => $card['birth_date'] ?? null,
        ]);
    }

    private function stored(AccountHolder $h): array
    {
        $f = $h->fresh();

        return [$f->name, $f->email, $f->phone_number, $f->birth_date];
    }

    public function test_a_coordinator_saving_the_masked_card_keeps_the_real_holder_data(): void
    {
        foreach (self::COORDINATORS as $role) {
            $coordinator = $this->userWith($role);
            [$proposal, $holder] = $this->processOf($coordinator);

            $card = $this->cardFor($coordinator, $proposal);
            // The page masks them (birth date too, LF-100918 point 2).
            $this->assertSame(['Maria (Anónimo)', 'anonymized@example.com', 'N/A', null],
                [$card['name'], $card['email'], $card['phone'], $card['birth_date']], $role);

            $this->save($coordinator, $proposal, $holder, $card)->assertSessionHasNoErrors();
            $this->assertSame(['Maria Joana Titular', 'maria.titular@test.local', '912345678', '1980-05-14'], $this->stored($holder), $role);

            // Typed values do not reach the record either: the role never saw the real ones.
            $this->save($coordinator, $proposal, $holder, ['name' => 'Outro Nome', 'email' => 'outro@test.local', 'phone' => '930000000', 'birth_date' => '1990-01-01']);
            $this->assertSame(['Maria Joana Titular', 'maria.titular@test.local', '912345678', '1980-05-14'], $this->stored($holder), $role);
        }
    }

    /**
     * The save supersedes a pending RGPD request when the holder's email
     * changes. A coordinator's masked email is no change: the client's link
     * must stay valid.
     */
    public function test_a_coordinator_save_leaves_the_pending_rgpd_request_alone(): void
    {
        $coordinator = $this->userWith('NationalCoordinator');
        [$proposal, $holder] = $this->processOf($coordinator);
        $consent = ProposalRgpdConsent::create([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'client_name' => $holder->name, 'client_email' => $holder->email, 'sent_at' => now()->subDay(),
        ]);

        $this->save($coordinator, $proposal, $holder, $this->cardFor($coordinator, $proposal))->assertSessionHasNoErrors();
        $this->assertNull($consent->fresh()->superseded_at);

        // A real email change by the credit manager still supersedes it.
        $this->save($this->userWith('CreditManager'), $proposal, $holder, ['name' => 'Maria Joana Titular', 'email' => 'nova@test.local', 'phone' => '912345678', 'birth_date' => '1980-05-14']);
        $this->assertNotNull($consent->fresh()->superseded_at);
    }

    public function test_a_credit_manager_still_edits_the_holder(): void
    {
        $manager = $this->userWith('CreditManager');
        [$proposal, $holder] = $this->processOf($this->userWith('Consultant'));

        $card = $this->cardFor($manager, $proposal);
        $this->assertSame(['Maria Joana Titular', 'maria.titular@test.local', '912345678', '1980-05-14'],
            [$card['name'], $card['email'], $card['phone'], $card['birth_date']]);

        $this->save($manager, $proposal, $holder, ['name' => 'Maria Joana Silva', 'email' => 'maria.silva@test.local', 'phone' => '913333333', 'birth_date' => '1981-06-15'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['Maria Joana Silva', 'maria.silva@test.local', '913333333', '1981-06-15'], $this->stored($holder));
    }
}
