<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\InsuranceProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100155 — aprovar uma proposta de seguro sem preencher as notas dava 500.
 *
 * O campo "notes" é validado como `nullable|string`, portanto quando o painel
 * submete o formulário com a caixa de notas por tocar a chave nem sequer chega
 * ao $validatedData. O registo do histórico lia $validatedData['notes'] sem
 * `?? null` (ProposalsController::reviewInsuranceProposalPost) e rebentava com
 * `Undefined array key "notes"` — depois de $proposal->proposal_status_id já
 * ter sido atribuído em memória, ou seja, a aprovação ficava a meio.
 *
 * As três linhas seguintes do mesmo método já liam o valor com `?? null`.
 */
class InsuranceApprovalWithoutNotesTest extends TestCase
{
    use RefreshDatabase;

    private function approver(): User
    {
        Role::findOrCreate('AdministrativeCoordinator', 'web');

        $user = User::factory()->create(['can_access_insurance' => true]);
        $user->assignRole('AdministrativeCoordinator');

        return $user;
    }

    /**
     * A proposta de seguro pronta a aprovar: sector 1, detalhes com tipo de
     * seguro (rv_code alimenta o número da apólice), tomador e fracionamento.
     */
    private function insuranceProposal(): Proposal
    {
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);

        $pending = $this->makeStatus('Em análise', 'insurance-pending');

        $insuranceTypeId = DB::table('insurance_types')->insertGetId([
            'business_sector_id' => 1,
            'name'               => 'Vida Crédito Habitação',
            'slug'               => 'vida-ch-' . uniqid(),
            'rv_code'            => 'RV01',
        ]);

        $splittingId = DB::table('payment_splittings')->insertGetId([
            'name'  => 'Anual',
            'order' => 1,
        ]);

        DB::table('policy_statuses')->insert(['name' => 'Ativa', 'slug' => 'active']);

        $creator = User::factory()->create();

        $proposal = Proposal::create([
            'number'             => 'LFS.01.001',
            'business_sector_id' => 1,
            'proposal_status_id' => $pending->id,
            'creator_id'         => $creator->id,
        ]);

        $details = InsuranceProposal::create([
            'proposal_id'          => $proposal->id,
            'insurance_type_id'    => $insuranceTypeId,
            'payment_splitting_id' => $splittingId,
            'iban'                 => 'PT50000000000000000000000',
        ]);

        // Policyholder tem $fillable curto — insere-se direto.
        DB::table('policyholders')->insert([
            'insurance_proposal_id' => $details->id,
            'entity_type'           => 'singular',
            'name'                  => 'Tomador Teste',
            'taxpayer_number'       => '123456789',
            'email'                 => 'tomador.teste@example.invalid',
            'phone_number'          => '912000000',
            'address'               => 'Rua de Teste 1',
            'zip_code'              => '1000-001',
            'resides_in_portugal'   => 1,
        ]);

        return $proposal->fresh();
    }

    /**
     * ProposalStatus é guarded — insere-se direto.
     */
    private function makeStatus(string $name, string $slug): ProposalStatus
    {
        $id = DB::table('proposal_statuses')->insertGetId([
            'name'               => $name,
            'slug'               => $slug,
            'business_sector_id' => 1,
        ]);

        return ProposalStatus::findOrFail($id);
    }

    private function approvedStatus(): ProposalStatus
    {
        return $this->makeStatus('Aprovada', 'insurance-approved');
    }

    /**
     * O caso que dava 500: a chave "notes" é OMITIDA do payload — que é
     * exatamente o que o painel envia quando a caixa de notas fica por tocar.
     * Não é string vazia, é ausência de chave.
     */
    public function test_approving_an_insurance_proposal_without_notes_succeeds(): void
    {
        Notification::fake();
        $this->withoutExceptionHandling();

        $proposal = $this->insuranceProposal();
        $approved = $this->approvedStatus();

        $payload = [
            'new_status'        => $approved->id,
            'number'            => '123456',
            'base_api'          => 100,
            'complementary_api' => 0,
        ];

        $this->assertArrayNotHasKey('notes', $payload, 'O teste tem de submeter sem a chave "notes".');

        $response = $this->actingAs($this->approver())->post(
            route('proposal.review-insurance-specific-post', ['id' => $proposal->id]),
            $payload
        );

        $response->assertRedirect(
            route('proposal.review-insurance-specific', ['id' => $proposal->id])
        );

        // O estado avança e fica gravado.
        $this->assertSame($approved->id, $proposal->fresh()->proposal_status_id);

        // E fica registo no histórico, com descrição nula (a coluna é nullable
        // e a UI mostra "Sem comentários").
        $history = $proposal->fresh()->proposalStatusHistory()->latest('id')->first();
        $this->assertNotNull($history, 'A aprovação tem de deixar linha no histórico.');
        $this->assertSame($approved->id, $history->proposal_status_id);
        $this->assertNull($history->description);
    }

    /**
     * Companheiro: com notas preenchidas, a descrição é guardada tal e qual.
     */
    public function test_approving_with_notes_stores_them_as_the_history_description(): void
    {
        Notification::fake();
        $this->withoutExceptionHandling();

        $proposal = $this->insuranceProposal();
        $approved = $this->approvedStatus();

        $this->actingAs($this->approver())->post(
            route('proposal.review-insurance-specific-post', ['id' => $proposal->id]),
            [
                'new_status'        => $approved->id,
                'number'            => '123457',
                'base_api'          => 100,
                'complementary_api' => 0,
                'notes'             => 'Aprovada com prémio revisto.',
            ]
        )->assertRedirect();

        $history = $proposal->fresh()->proposalStatusHistory()->latest('id')->first();
        $this->assertNotNull($history);
        $this->assertSame('Aprovada com prémio revisto.', $history->description);
    }
}
