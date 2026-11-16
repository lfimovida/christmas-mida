<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\User;
use Database\Seeders\CommissionStatusSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * LF-100679 (auditoria, pista 18; decisão do André 05/11, Q3 a): apagar o
 * recibo de uma comissão tem a regra do upload: o próprio, a Direção
 * Financeira ou o CEO. As chefias VEEM o recibo da equipa (canAccessCommission
 * fica igual) mas não o apagam; antes, um DE/DDJ/Coordenador/Coordenador
 * Nacional/Gestora de Crédito apagava o recibo de um subordinado por pagar e a
 * comissão voltava a «Pendente de Recibo».
 */
class CommissionReceiptDeleteOwnerTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, User> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->seed(RolesSeeder::class);
        $this->seed(CommissionStatusSeeder::class);

        // Uma cadeia: cada chefia tem a consultora na sua estrutura.
        $this->people['CEO'] = $this->person('CEO');
        $this->people['FinancialDirector'] = $this->person('FinancialDirector');
        $this->people['NationalCoordinator'] = $this->person('NationalCoordinator');
        $this->people['Coordinator'] = $this->person('Coordinator', $this->people['NationalCoordinator']);
        $this->people['CreditTeamManager'] = $this->person('CreditTeamManager', $this->people['Coordinator']);
        $this->people['JuniorDistrictDirector'] = $this->person('JuniorDistrictDirector', $this->people['CreditTeamManager']);
        $this->people['TeamDirector'] = $this->person('TeamDirector', $this->people['JuniorDistrictDirector']);
        $this->people['owner'] = $this->person('Consultant', $this->people['TeamDirector']);
        $this->people['peer'] = $this->person('Consultant', $this->people['TeamDirector']);
    }

    private function person(string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create(['supervisor_id' => $supervisor?->id, 'email_verified_at' => now()]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /** @return array{0: Commission, 1: CommissionReceipt} */
    private function unpaidWithReceipt(): array
    {
        $commission = Commission::create([
            'year' => 2026,
            'month' => 6,
            'user_id' => $this->people['owner']->id,
            'commission_status_id' => CommissionStatus::where('slug', 'pending-payment')->value('id'),
            'total_api' => 1000,
            'gross_commission' => 321.87,
            'retention_fund' => 0,
            'net_amount' => 321.87,
            'commission_refund_total' => 0,
            'total_charged' => 0,
            'cancellation_debt_created' => 0,
            'cancellation_debt_deducted' => 0,
        ]);
        $receipt = CommissionReceipt::create([
            'commission_id' => $commission->id,
            'user_id' => $commission->user_id,
            'file_name' => 'recibo-verde.pdf',
            'path' => 'commission-receipts/recibo-verde.pdf',
            'bucket' => 'local',
        ]);

        return [$commission, $receipt];
    }

    public static function teamHeads(): array
    {
        return [
            'TeamDirector' => ['TeamDirector'],
            'JuniorDistrictDirector' => ['JuniorDistrictDirector'],
            'Coordinator' => ['Coordinator'],
            'NationalCoordinator' => ['NationalCoordinator'],
            'CreditTeamManager' => ['CreditTeamManager'],
        ];
    }

    /** @dataProvider teamHeads */
    public function test_a_team_head_sees_the_subordinates_receipt_but_cannot_delete_it(string $role): void
    {
        [$commission, $receipt] = $this->unpaidWithReceipt();
        $head = $this->people[$role];

        // Âncora: a chefia continua a ter acesso à comissão (sem documento → 404, não 403).
        $this->actingAs($head)->get("/api/commissions/{$commission->id}/receipt/view")->assertNotFound();

        $this->actingAs($head)
            ->deleteJson("/api/commissions/{$commission->id}/receipt")
            ->assertForbidden();

        $this->assertTrue(CommissionReceipt::whereKey($receipt->id)->exists());
        $this->assertSame('pending-payment', $commission->fresh()->commissionStatus->slug);
    }

    public static function allowed(): array
    {
        return [
            'the owner' => ['owner'],
            'FinancialDirector' => ['FinancialDirector'],
            'CEO' => ['CEO'],
        ];
    }

    /** @dataProvider allowed */
    public function test_the_owner_the_financial_director_and_the_ceo_can_delete_it(string $who): void
    {
        [$commission, $receipt] = $this->unpaidWithReceipt();

        $this->actingAs($this->people[$who])
            ->deleteJson("/api/commissions/{$commission->id}/receipt")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertFalse(CommissionReceipt::whereKey($receipt->id)->exists());
        $this->assertSame('pending-receipt', $commission->fresh()->commissionStatus->slug);
    }

    public function test_a_peer_outside_the_commission_still_gets_403(): void
    {
        [$commission, $receipt] = $this->unpaidWithReceipt();

        $this->actingAs($this->people['peer'])
            ->deleteJson("/api/commissions/{$commission->id}/receipt")
            ->assertForbidden();

        $this->assertTrue(CommissionReceipt::whereKey($receipt->id)->exists());
    }
}
