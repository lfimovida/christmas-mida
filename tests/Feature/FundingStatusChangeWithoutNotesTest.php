<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100155 — o mesmo defeito de ProposalsController::reviewInsuranceProposalPost
 * existia, linha por linha, em reviewFundingProposalPost: "notes" validado como
 * `nullable|string` e depois lido sem `?? null` ao gravar o histórico, enquanto
 * as três leituras seguintes (notificações) já tinham a guarda.
 *
 * CORREÇÃO DE REGISTO. As mensagens dos commits e553d2412 e 9143f2eee — e a
 * versão anterior deste bloco — dizem que a falha se dava "quando o painel
 * submete o formulário com a caixa de notas por tocar". É FALSO, e fica aqui
 * corrigido; o histórico do git, por si só, induz em erro.
 *
 * ReviewFundingProposal.jsx é o único chamador desta rota (post() na linha 67) e
 * usa o useForm do Inertia com `notes: ""` (linha 55) — a chave vai SEMPRE no
 * pedido. O middleware global ConvertEmptyStringsToNull converte esse `""` em
 * `null`, que continua a ser uma chave PRESENTE, portanto não há 500 nenhum a
 * partir do painel. Medido: com notes='' o pedido segue e grava
 * description = NULL.
 *
 * O defeito é LATENTE — alcançável só por um cliente que não seja a UI que
 * OMITA a chave: sendo `nullable|string`, a regra é saltada quando a chave está
 * ausente, e a ausência chega intacta à leitura.
 *
 * Corrigir a leitura, sozinho, não bastava: ver
 * test_a_failed_deeded_change_leaves_no_partial_write abaixo.
 */
class FundingStatusChangeWithoutNotesTest extends TestCase
{
    use RefreshDatabase;

    private function creditManager(): User
    {
        Role::findOrCreate('CreditManager', 'web');

        $user = User::factory()->create();
        $user->assignRole('CreditManager');

        return $user;
    }

    /**
     * ProposalStatus é guarded — insere-se direto.
     */
    private function makeStatus(string $name, string $slug): ProposalStatus
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $id = DB::table('proposal_statuses')->insertGetId([
            'name'               => $name,
            'slug'               => $slug,
            'business_sector_id' => 2,
        ]);

        return ProposalStatus::findOrFail($id);
    }

    private function fundingProposal(ProposalStatus $status): Proposal
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        return Proposal::create([
            'number'             => 'LFS.01.001',
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => User::factory()->create()->id,
        ]);
    }

    /**
     * Sem a chave "notes" no payload. NÃO é o que o painel envia (esse manda
     * sempre a chave, no máximo a null) — é o que manda um cliente fora da UI,
     * o único caminho por onde o defeito era alcançável.
     */
    public function test_changing_a_funding_status_without_notes_succeeds(): void
    {
        Notification::fake();
        $this->withoutExceptionHandling();

        $current = $this->makeStatus('Novo', 'funding-new');
        $next    = $this->makeStatus('Documentos requisitados', 'funding-documents-requested');
        $proposal = $this->fundingProposal($current);

        $payload = ['new_status' => $next->id];
        $this->assertArrayNotHasKey('notes', $payload);

        $this->actingAs($this->creditManager())->post(
            route('proposal.review-funding-specific-post', ['id' => $proposal->id]),
            $payload
        )->assertRedirect();

        $this->assertSame($next->id, $proposal->fresh()->proposal_status_id);

        $history = $proposal->fresh()->proposalStatusHistory()->latest('id')->first();
        $this->assertNotNull($history, 'A mudança de estado tem de deixar linha no histórico.');
        $this->assertSame($next->id, $history->proposal_status_id);
        $this->assertNull($history->description);
    }

    /**
     * LF-100155 — a guarda `?? null` no histórico não pode transformar uma
     * falha atómica numa gravação a meio.
     *
     * Em `funding-deeded` há uma segunda leitura sem guarda — `deed_date`
     * (:1641) — que só acontece DEPOIS de `$proposal->save()`. Sem transação,
     * a guarda do `notes` apenas empurra o rebentamento para essa linha e o
     * processo fica com estado "Escriturado" gravado, uma linha de histórico e
     * ZERO financiamentos — e é esse estado que alimenta as comissões e o
     * `fundings:audit-producers`.
     *
     * O pedido continua a falhar (a validação é que devia ter apanhado a chave
     * ausente — ver o `presentOrRuleIsImplicit` das regras de closure), mas tem
     * de falhar sem deixar rasto.
     */
    public function test_a_failed_deeded_change_leaves_no_partial_write(): void
    {
        Notification::fake();
        $this->withoutExceptionHandling();

        $current = $this->makeStatus('Aprovado', 'funding-approved');
        $deeded  = $this->makeStatus('Escriturado', 'funding-deeded');
        $proposal = $this->fundingProposal($current);

        // Nem "notes" nem "deed_date" — as duas leituras sem guarda do método.
        $payload = ['new_status' => $deeded->id];

        // LF-100157 — a chave em falta é agora recusada pela validação (antes
        // era um 500 por `Undefined array key`), antes de qualquer escrita.
        $errors = null;
        try {
            $this->actingAs($this->creditManager())->post(
                route('proposal.review-funding-specific-post', ['id' => $proposal->id]),
                $payload
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            $errors = $e->errors();
        }

        $this->assertNotNull($errors, 'As chaves em falta numa escritura têm de ser recusadas pela validação.');
        foreach (['number', 'deed_amount', 'deed_date', 'bank'] as $key) {
            $this->assertArrayHasKey($key, $errors, $key);
        }

        $fresh = $proposal->fresh();

        $observed = sprintf(
            'estado="%s", histórico=%d linha(s), financiamentos=%d',
            ProposalStatus::find($fresh->proposal_status_id)?->name,
            $fresh->proposalStatusHistory()->count(),
            DB::table('fundings')->where('proposal_id', $proposal->id)->count()
        );

        $this->assertSame(
            $current->id,
            $fresh->proposal_status_id,
            "O estado não pode ficar \"Escriturado\" quando a escritura não chegou a ser criada — observado: {$observed}."
        );

        $this->assertSame(
            0,
            $fresh->proposalStatusHistory()->count(),
            "Um pedido que falhou não pode deixar linha no histórico — observado: {$observed}."
        );

        $this->assertSame(
            0,
            DB::table('fundings')->where('proposal_id', $proposal->id)->count(),
            "Nenhum financiamento devia ter sido criado — observado: {$observed}."
        );
    }

    public function test_changing_a_funding_status_with_notes_stores_them(): void
    {
        Notification::fake();
        $this->withoutExceptionHandling();

        $current = $this->makeStatus('Novo', 'funding-new');
        $next    = $this->makeStatus('Documentos requisitados', 'funding-documents-requested');
        $proposal = $this->fundingProposal($current);

        $this->actingAs($this->creditManager())->post(
            route('proposal.review-funding-specific-post', ['id' => $proposal->id]),
            [
                'new_status' => $next->id,
                'notes'      => 'Faltam os recibos de vencimento.',
            ]
        )->assertRedirect();

        $history = $proposal->fresh()->proposalStatusHistory()->latest('id')->first();
        $this->assertNotNull($history);
        $this->assertSame('Faltam os recibos de vencimento.', $history->description);
    }
}
