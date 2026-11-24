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
 * LF-100155 — leitura sem guarda de $validatedData['notes'] em
 * ProposalsController::reviewInsuranceProposalPost.
 *
 * CORREÇÃO DE REGISTO. As mensagens dos commits e553d2412 e 9143f2eee — e a
 * versão anterior deste bloco — dizem que a falha acontecia "quando o painel
 * submete o formulário com a caixa de notas por tocar". É FALSO, e fica aqui
 * corrigido; o histórico do git, por si só, induz em erro.
 *
 * O painel nunca provoca esta falha. ReviewInsuranceProposal.jsx é o único
 * chamador desta rota (post() na linha 207) e usa o useForm do Inertia com
 * `notes: proposal.review_notes ?? ""` (linha 195) — a chave vai SEMPRE no
 * pedido. O middleware global ConvertEmptyStringsToNull converte esse `""` em
 * `null`, que continua a ser uma chave PRESENTE; $validatedData['notes']
 * existe e não rebenta. Medido: com notes='' o pedido segue e grava
 * description = NULL.
 *
 * O defeito é portanto LATENTE — alcançável só por um cliente que não seja a
 * UI (um integrador, um curl, um teste de API) que OMITA a chave. Sendo
 * `nullable|string`, a regra é saltada quando a chave está ausente, e a
 * ausência chega intacta à leitura: `Undefined array key "notes"` → 500.
 *
 * Continua a valer a pena corrigir, por um motivo concreto: nesta rota a Policy
 * é criada ANTES do $proposal->save(), por isso o 500 deixava uma APÓLICE ÓRFÃ
 * — a proposta não avançava de estado e todas as tentativas seguintes batiam em
 * `abort(403, 'Não é possível editar uma proposta que já tem apólice.')`, encravando o
 * processo definitivamente. Esse cenário é real e é a razão mais forte para o
 * fix. A transação acrescentada ao método fecha a janela inteira, não só esta
 * leitura.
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
     * O caso que dava 500: a chave "notes" é OMITIDA do payload. Não é string
     * vazia, é ausência de chave — e não é o que o painel envia (esse manda
     * sempre a chave, no máximo a null). É o payload de um cliente fora da UI,
     * o único caminho por onde o defeito era alcançável.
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

    /**
     * LF-100157 — sem a chave "number" (omitida, não vazia) a aprovação dava
     * 500 (`Undefined array key "number"`). Agora é um erro de validação e
     * nada é escrito: nem apólice, nem estado, nem histórico.
     */
    public function test_approving_without_the_number_key_is_a_validation_error(): void
    {
        Notification::fake();

        $proposal = $this->insuranceProposal();
        $approved = $this->approvedStatus();
        $before = $proposal->proposal_status_id;

        $payload = ['new_status' => $approved->id, 'base_api' => 100, 'complementary_api' => 0];
        $this->assertArrayNotHasKey('number', $payload);

        $this->actingAs($this->approver())
            ->from(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->post(route('proposal.review-insurance-specific-post', ['id' => $proposal->id]), $payload)
            ->assertRedirect(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertSessionHasErrors(['number']);

        $this->assertSame($before, $proposal->fresh()->proposal_status_id);
        $this->assertSame(0, $proposal->fresh()->proposalStatusHistory()->count());
        $this->assertSame(0, DB::table('policies')->where('proposal_id', $proposal->id)->count());
    }

    /** Um estado que não é de aprovação continua a dispensar a chave. */
    public function test_a_non_approval_status_still_accepts_the_request_without_number(): void
    {
        Notification::fake();
        $this->withoutExceptionHandling();

        $proposal = $this->insuranceProposal();
        $review = $this->makeStatus('Pedido de informação', 'insurance-info-requested');

        $this->actingAs($this->approver())
            ->post(route('proposal.review-insurance-specific-post', ['id' => $proposal->id]), ['new_status' => $review->id])
            ->assertRedirect();

        $this->assertSame($review->id, $proposal->fresh()->proposal_status_id);
    }

    /**
     * LF-100389 (tabs): after saving, the page opens on the tab it was posted
     * from (sent as ?tab=), for a status change and for the approval; Resumo
     * (where the form lives, D1 23/11) or an unknown tab — the retired
     * «estado» included — adds none.
     */
    public function test_the_status_form_comes_back_to_the_tab_it_was_sent_from(): void
    {
        Notification::fake();
        $proposal = $this->insuranceProposal();
        $review = $this->makeStatus('Pedido de informação', 'insurance-info-requested');

        $this->actingAs($this->approver())
            ->post(route('proposal.review-insurance-specific-post', ['id' => $proposal->id, 'tab' => 'comunicacoes']), ['new_status' => $review->id])
            // R3 (one list): the form lives only on Resumo, so the redirect never carries a tab.
            ->assertRedirect(route('proposal.review-insurance-specific', ['id' => $proposal->id]));

        foreach (['resumo', 'estado', 'nao-existe'] as $tab) {
            $this->actingAs($this->approver())
                ->post(route('proposal.review-insurance-specific-post', ['id' => $proposal->id, 'tab' => $tab]), ['new_status' => $review->id])
                ->assertRedirect(route('proposal.review-insurance-specific', ['id' => $proposal->id]));
        }

        $this->actingAs($this->approver())
            ->post(route('proposal.review-insurance-specific-post', ['id' => $proposal->id]), [
                'new_status' => $this->approvedStatus()->id, 'number' => '123458', 'base_api' => 100, 'complementary_api' => 0,
            ])
            ->assertRedirect(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertSessionHas('approval_success', true);
    }
}
