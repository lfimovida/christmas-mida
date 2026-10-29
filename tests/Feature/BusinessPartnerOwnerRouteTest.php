<?php

namespace Tests\Feature;

use App\Models\BusinessPartner;
use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1124 — a ROTA (não só a decisão) deixa o dono do processo, de qualquer
 * papel dos processos (DE/DDJ...), chegar ao controlador; terceiros levam 403.
 */
class BusinessPartnerOwnerRouteTest extends TestCase
{
    use RefreshDatabase;

    private const PAYLOAD = ['new_partner' => ['name' => 'Parceiro Rota', 'email' => 'rota@example.invalid']];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function proposal(?User $creator): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $creator?->id,
            'stage' => 'Documentos requisitados',
            'priority' => 'media',
        ]);
    }

    private function send(User $actor, Proposal $proposal)
    {
        return $this->actingAs($actor)
            ->post(route('process.update-business-partner', ['id' => $proposal->id]), self::PAYLOAD);
    }

    public static function ownerRoles(): array
    {
        return [
            'DE' => ['TeamDirector'],
            'DDJ' => ['JuniorDistrictDirector'],
            'consultor' => ['Consultant'],
            'GC' => ['CreditManager'],
        ];
    }

    #[DataProvider('ownerRoles')]
    public function test_owner_of_any_process_role_saves_the_partner(string $role): void
    {
        $owner = $this->user($role);
        $proposal = $this->proposal($owner);

        $this->send($owner, $proposal)->assertRedirect();

        $partner = BusinessPartner::where('email', 'rota@example.invalid')->first();
        $this->assertNotNull($partner);
        $this->assertSame($partner->id, $proposal->fresh()->business_partner_id);
    }

    public static function thirdParties(): array
    {
        return [
            'DE' => ['TeamDirector'],
            'DDJ' => ['JuniorDistrictDirector'],
            'consultor' => ['Consultant'],
        ];
    }

    #[DataProvider('thirdParties')]
    public function test_a_third_party_gets_403_and_nothing_is_saved(string $role): void
    {
        $owner = $this->user('Consultant');
        $third = $this->user($role);
        $proposal = $this->proposal($owner);

        $this->send($third, $proposal)->assertForbidden();

        $this->assertNull($proposal->fresh()->business_partner_id);
        $this->assertSame(0, BusinessPartner::count());
    }
}
