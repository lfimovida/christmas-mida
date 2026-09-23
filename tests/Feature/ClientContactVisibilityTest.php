<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100307 — regra do Francisco Barbosa (23/09): o contacto do cliente só
 * aparece a quem gere carteira quando há razão para ligar — apólice com atraso
 * de pagamento, em anulação, recibo anulado (fica para sempre), apólice anulada,
 * aniversário. Nunca em cobrança sem cobrados, nunca em dia. CEO continua a ver.
 *
 * Cada caso lê o que o servidor manda para as páginas: «Apólices em Risco»
 * (reminders.at-risk), Detalhes da Apólice (proposal.review-policy) e
 * Aniversários (reminders.anniversaries).
 */
class ClientContactVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $consultant;
    private array $catalogs;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->ceo = User::factory()->create(['email_verified_at' => now(), 'can_access_insurance' => true]);
        $this->ceo->assignRole('CEO');
        $this->consultant = User::factory()->create(['email_verified_at' => now(), 'can_access_insurance' => true]);
        $this->consultant->assignRole('Consultant');

        $sectorId = DB::table('business_sectors')->insertGetId(['name' => 'Seguros', 'slug' => 'seguros']);
        $this->catalogs = [
            'sectorId' => $sectorId,
            'typeId' => DB::table('insurance_types')->insertGetId([
                'business_sector_id' => $sectorId, 'name' => 'Vida', 'slug' => 'vida', 'rv_code' => 'VD',
            ]),
            'statusId' => DB::table('policy_statuses')->insertGetId(['name' => 'Ativa']),
        ];
    }

    /** Ficha in-app com telefone (é daqui que o telefone vem: a RVS não o manda). */
    private function seedPolicyholder(string $nif, string $phone, ?string $birthDate = null): void
    {
        $proposalId = DB::table('proposals')->insertGetId([
            'business_sector_id' => $this->catalogs['sectorId'],
            'proposal_status_id' => DB::table('proposal_statuses')->insertGetId([
                'name' => 'Emitida '.$nif, 'slug' => 'emitida-'.$nif, 'business_sector_id' => $this->catalogs['sectorId'],
            ]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $insuranceProposalId = DB::table('insurance_proposals')->insertGetId([
            'proposal_id' => $proposalId,
            'insurance_type_id' => $this->catalogs['typeId'],
            'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => DB::table('payment_splittings')->insertGetId(['name' => 'Anual '.$nif, 'order' => 1]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('policyholders')->insert([
            'insurance_proposal_id' => $insuranceProposalId,
            'name' => 'Cliente '.$nif,
            'taxpayer_number' => $nif,
            'birth_date' => $birthDate,
            'email' => 'cliente@invalid.example',
            'phone_number' => $phone,
            'address' => 'Rua de Teste 1',
            'zip_code' => '1000-000',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedPolicy(string $number, string $nif, ?string $cancelDate = null): int
    {
        return DB::table('policies')->insertGetId([
            'number' => $number,
            'start_date' => now()->subYear()->toDateString(),
            'cancel_date' => $cancelDate,
            'base_api' => 100, 'complementary_api' => 0,
            'taxpayer_number' => $nif,
            'holder_name' => 'CLIENTE '.$nif,
            'insurance_type_id' => $this->catalogs['typeId'],
            'policy_status_id' => $this->catalogs['statusId'],
            'user_id' => $this->consultant->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedReceipt(string $report, string $number, string $nif, int $policyId): void
    {
        DB::table('rvs_snapshot_receipts')->insert([
            'report' => $report,
            'policy_number' => $number,
            'policy_id' => $policyId,
            'owner_user_id' => $this->consultant->id,
            'holder_name' => 'CLIENTE '.$nif,
            'taxpayer_number' => $nif,
            'premium_total' => 50,
            'days_overdue' => $report === 'overdue' ? 30 : 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedPayment(int $policyId, string $receipt, string $status): void
    {
        DB::table('policy_payments')->insert([
            'policy_id' => $policyId,
            'receipt_number' => $receipt,
            'premium_total' => 50,
            'payment_status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A linha da apólice no card pedido de «Apólices em Risco». */
    private function atRiskRow(User $viewer, string $card, string $number): array
    {
        $rows = $this->actingAs($viewer)
            ->get(route('reminders.at-risk', ['card' => $card]))
            ->assertOk()
            ->viewData('page')['props']['policies']['data'];

        $row = collect($rows)->firstWhere('policy_number', $number);
        // Âncora positiva: a linha existe e é a do cliente certo.
        $this->assertNotEmpty($row, "a apólice {$number} tem de estar no card {$card}");
        $this->assertSame('CLIENTE '.substr($row['nif'], 0, 9), $row['holder_name']);

        return $row;
    }

    private function detailContact(User $viewer, int $policyId): ?string
    {
        $props = $this->actingAs($viewer)
            ->get(route('proposal.review-policy', ['id' => $policyId]))
            ->assertOk()
            ->viewData('page')['props'];

        // Âncora positiva: é a página desta apólice.
        $this->assertSame($policyId, (int) $props['policy']['id']);

        return $props['clientContact'];
    }

    public function test_atraso_de_pagamento_mostra_o_contacto(): void
    {
        $this->seedPolicyholder('211111111', '912000101');
        $id = $this->seedPolicy('POL-ATRASO', '211111111');
        $this->seedReceipt('overdue', 'POL-ATRASO', '211111111', $id);
        $this->seedPayment($id, 'R-ATRASO', 'overdue');

        $row = $this->atRiskRow($this->consultant, 'overdue', 'POL-ATRASO');
        $this->assertSame('912000101', $row['client_phone']);
        $this->assertFalse($row['client_contact_withheld']);
        $this->assertSame('912000101', $this->detailContact($this->consultant, $id));
    }

    public function test_apolice_em_anulacao_mostra_o_contacto(): void
    {
        $this->seedPolicyholder('222222228', '912000202');
        $id = $this->seedPolicy('POL-ANULACAO', '222222228');
        $this->seedReceipt('pending_cancellation', 'POL-ANULACAO', '222222228', $id);

        $row = $this->atRiskRow($this->consultant, 'pending_cancellation', 'POL-ANULACAO');
        $this->assertSame('912000202', $row['client_phone']);
        $this->assertSame('912000202', $this->detailContact($this->consultant, $id));
    }

    public function test_apolice_anulada_mostra_o_contacto_no_detalhe(): void
    {
        $this->seedPolicyholder('233333333', '912000303');
        $id = $this->seedPolicy('POL-ANULADA', '233333333', now()->subMonth()->toDateString());

        $this->assertSame('912000303', $this->detailContact($this->consultant, $id));
    }

    public function test_recibo_anulado_mostra_o_contacto_para_sempre(): void
    {
        // O recibo anulado já saiu do snapshot (a sincronização substitui o
        // relatório), mas ficou em policy_payments. A apólice tem hoje um
        // recibo novo em cobrança — e o contacto continua a aparecer.
        $this->seedPolicyholder('244444444', '912000404');
        $id = $this->seedPolicy('POL-REC-ANUL', '244444444');
        $this->seedPayment($id, 'R-ANUL-ANTIGO', 'cancelled');
        $this->seedPayment($id, 'R-NOVO', 'in_collection');
        $this->seedReceipt('in_collection', 'POL-REC-ANUL', '244444444', $id);

        $row = $this->atRiskRow($this->consultant, 'in_collection', 'POL-REC-ANUL');
        $this->assertSame('912000404', $row['client_phone']);
        $this->assertSame('912000404', $this->detailContact($this->consultant, $id));
    }

    public function test_em_cobranca_sem_cobrados_esconde_o_contacto(): void
    {
        $this->seedPolicyholder('255555555', '912000505');
        $id = $this->seedPolicy('POL-COBRANCA', '255555555');
        $this->seedPayment($id, 'R-COBRANCA', 'in_collection');
        $this->seedReceipt('in_collection', 'POL-COBRANCA', '255555555', $id);

        $row = $this->atRiskRow($this->consultant, 'in_collection', 'POL-COBRANCA');
        $this->assertTrue($row['client_contact_withheld'], 'escondido pela regra, não «sem contacto»');
        $this->assertNull($row['client_phone']);
        $this->assertNull($this->detailContact($this->consultant, $id));
    }

    public function test_em_dia_esconde_o_contacto(): void
    {
        $this->seedPolicyholder('266666666', '912000606');
        $id = $this->seedPolicy('POL-EM-DIA', '266666666');
        $this->seedPayment($id, 'R-PAGO', 'paid');
        $this->seedReceipt('paid', 'POL-EM-DIA', '266666666', $id);

        $row = $this->atRiskRow($this->consultant, 'paid', 'POL-EM-DIA');
        $this->assertTrue($row['client_contact_withheld']);
        $this->assertNull($row['client_phone']);
        $this->assertNull($this->detailContact($this->consultant, $id));
    }

    public function test_aniversario_mostra_o_contacto_mesmo_em_dia(): void
    {
        $birth = now('Europe/Lisbon')->addDays(5)->setYear(1980)->toDateString();
        $this->seedPolicyholder('277777777', '912000707', $birth);
        $id = $this->seedPolicy('POL-ANIV', '277777777');
        $this->seedPayment($id, 'R-ANIV', 'paid');

        $clients = $this->actingAs($this->consultant)
            ->get(route('reminders.anniversaries'))
            ->assertOk()
            ->viewData('page')['props']['clients'];

        $client = collect($clients)->firstWhere('nif', '277777777');
        $this->assertNotEmpty($client, 'pré-condição: o aniversário está na janela');
        $this->assertSame('912000707', $client['client_phone']);
        // E a mesma apólice, fora do aniversário, continua sem contacto.
        $this->assertNull($this->detailContact($this->consultant, $id));
    }

    public function test_o_ceo_continua_a_ver_o_contacto_em_cobranca_e_em_dia(): void
    {
        $this->seedPolicyholder('288888888', '912000808');
        $id = $this->seedPolicy('POL-CEO', '288888888');
        $this->seedPayment($id, 'R-CEO', 'in_collection');
        $this->seedReceipt('in_collection', 'POL-CEO', '288888888', $id);

        $row = $this->atRiskRow($this->ceo, 'in_collection', 'POL-CEO');
        $this->assertSame('912000808', $row['client_phone']);
        $this->assertFalse($row['client_contact_withheld']);
        $this->assertSame('912000808', $this->detailContact($this->ceo, $id));

        // E o consultor, na mesma apólice, não.
        $this->assertNull($this->detailContact($this->consultant, $id));
    }
}
