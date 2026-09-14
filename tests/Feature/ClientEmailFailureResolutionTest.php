<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\FundingDocumentRequestService;
use App\Services\RgpdConsentWithdrawalService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-1133 — revisão adversarial do PR #285.
 *
 * O aviso «Email ao cliente não entregue» só serve se DESAPARECER quando a GC
 * faz o que ele lhe pede: corrigir o email do titular e reenviar. A primeira
 * versão só resolvia uma falha por um envio posterior para o MESMO endereço —
 * ou seja, no caso mais comum de todos (lixo na coluna `email`, corrigido
 * depois) o aviso ficava vermelho para sempre. E a nota do processo enviada
 * ao cliente nunca deixava linha de sucesso no histórico, por isso uma falha
 * dela nunca podia ser resolvida.
 *
 * Estes testes fixam a regra: uma falha resolve-se por um envio posterior do
 * mesmo tipo que chegue ao mesmo endereço OU ao endereço actual do titular
 * cujo email falhou — nunca por um envio a outro titular.
 */
class ClientEmailFailureResolutionTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    /** Endereços para os quais o transporte de email vai rebentar. */
    private array $failingAddresses = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');

        Event::listen(MessageSending::class, function (MessageSending $event) {
            foreach ($event->message->getTo() as $address) {
                if (in_array(mb_strtolower($address->getAddress()), $this->failingAddresses, true)) {
                    throw new \RuntimeException('550 5.1.1 <' . $address->getAddress() . '>: Recipient address rejected: User unknown');
                }
            }
        });
    }

    // ——— Utilitários ———

    private function failMailFor(string ...$addresses): void
    {
        $this->failingAddresses = array_map('mb_strtolower', $addresses);
    }

    private function stopFailing(): void
    {
        $this->failingAddresses = [];
    }

    private function ensureStatus(string $slug, string $name): ProposalStatus
    {
        $status = ProposalStatus::where('slug', $slug)->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => $slug,
                'name'               => $name,
                'business_sector_id' => 2,
            ])->save();
        }

        return $status;
    }

    /**
     * @param array<int, array{name:string,email:string}> $holders o 1.º é o 1.º titular
     */
    private function makeProposal(string $stage, array $holders): Proposal
    {
        $status = $this->ensureStatus('funding-pending-validation', 'Pendente de Validação');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->creditManager->id,
            'credit_manager_id'  => $this->creditManager->id,
            'stage'              => $stage,
            'priority'           => 'media',
            'number'             => 'LFS.09.' . random_int(100, 999),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        foreach ($holders as $i => $h) {
            (new AccountHolder())->forceFill([
                'funding_proposal_id' => $details->id,
                'name'                => $h['name'],
                'email'               => $h['email'],
                'phone_number'        => '91234567' . $i,
                'first_holder'        => $i === 0,
            ])->save();
        }

        return $proposal->fresh();
    }

    private function holders(Proposal $proposal)
    {
        return FundingProposal::where('proposal_id', $proposal->id)->first()->accountHolders()->orderBy('id')->get();
    }

    private function signRgpd(Proposal $proposal): void
    {
        foreach ($this->holders($proposal) as $holder) {
            (new ProposalRgpdConsent())->forceFill([
                'proposal_id'       => $proposal->id,
                'account_holder_id' => $holder->id,
                'client_email'      => $holder->email,
                'client_name'       => $holder->name,
                'token'             => Str::random(48),
                'sent_at'           => now()->subDay(),
                'signed_at'         => now()->subDay(),
            ])->save();
        }
    }

    private function pending(Proposal $proposal): array
    {
        $response = $this->actingAs($this->creditManager)->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        return $response->viewData('page')['props']['proposal']['clientEmailFailures'];
    }

    private function failedRows(Proposal $proposal)
    {
        return ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)
            ->orderBy('id')
            ->get();
    }

    // ——— O caso mais comum: endereço inválido, corrigido, reenviado ———

    public function test_correcting_an_invalid_address_and_resending_clears_the_warning(): void
    {
        $proposal = $this->makeProposal('RGPD Submetido', [['name' => 'João Silva', 'email' => 'sem email']]);
        $this->signRgpd($proposal);

        $this->assertFalse(FundingDocumentRequestService::dispatch($proposal));
        $this->assertCount(1, $this->pending($proposal->fresh()), 'A falha por endereço inválido tem de aparecer.');

        // A GC faz exactamente o que o aviso lhe pede: corrige o email e reenvia.
        $holder = $this->holders($proposal)->first();
        $holder->forceFill(['email' => 'joao.silva@teste.pt'])->save();

        $this->assertTrue(FundingDocumentRequestService::dispatch($proposal->fresh()));

        $this->assertSame(
            [],
            $this->pending($proposal->fresh()),
            'Depois de corrigir o email e reenviar com sucesso, o aviso tem de desaparecer — é o próprio passo 2 do «Como testar» do PR.'
        );

        // A história fica: a falha e o envio que a resolveu.
        $this->assertCount(1, $this->failedRows($proposal));
        $this->assertSame(
            1,
            ProposalEmailLog::where('proposal_id', $proposal->id)
                ->where('email_type_key', 'funding_documents_request')
                ->where('recipient_email', 'joao.silva@teste.pt')
                ->count()
        );
    }

    // ——— Dois titulares: o sucesso de um não esconde a falha do outro ———

    public function test_the_first_holders_success_does_not_hide_the_second_holders_failure(): void
    {
        $proposal = $this->makeProposal('Novo', [
            ['name' => 'Ana Um',   'email' => 'ana@teste.pt'],
            ['name' => 'Rui Dois', 'email' => 'rui@teste.pt'],
        ]);
        $this->failMailFor('rui@teste.pt');

        // Pedido RGPD aos dois: a Ana recebe, o Rui não.
        $this->assertTrue(ProposalRgpdConsent::dispatchForProposal($proposal));
        $pending = $this->pending($proposal->fresh());
        $this->assertCount(1, $pending);
        $this->assertSame('rui@teste.pt', $pending[0]['recipient_email']);

        // Reenviar à Ana (que já tinha recebido) não pode resolver a falha do Rui.
        [$ana, $rui] = $this->holders($proposal);
        ProposalRgpdConsent::where('account_holder_id', $ana->id)->update(['signed_at' => null]);
        ProposalRgpdConsent::dispatchForHolder($proposal->fresh(), $ana, $this->creditManager->id);
        $pending = $this->pending($proposal->fresh());
        $this->assertCount(1, $pending, 'Um envio a outro titular não prova que este foi contactado.');
        $this->assertSame('rui@teste.pt', $pending[0]['recipient_email']);

        // A GC corrige o email do Rui (mailbox nova) e reenvia SÓ ao Rui: resolve.
        $this->stopFailing();
        $rui->forceFill(['email' => 'rui.dois@teste.pt'])->save();
        // O consentimento activo do Rui ficou com o endereço antigo; a correcção
        // do email cria um novo pedido para o endereço actual.
        ProposalRgpdConsent::where('account_holder_id', $rui->id)->update(['superseded_at' => now()]);
        ProposalRgpdConsent::dispatchForHolder($proposal->fresh(), $rui->fresh(), $this->creditManager->id);

        $this->assertSame([], $this->pending($proposal->fresh()), 'O pedido chegou ao endereço actual do Rui: a falha dele está resolvida.');
    }

    // ——— Nota do processo: o envio ao cliente tem de ficar no histórico ———

    public function test_a_note_emailed_to_the_client_is_logged_and_resolves_an_earlier_failure(): void
    {
        $proposal = $this->makeProposal('Documentos requisitados', [['name' => 'João Silva', 'email' => 'cliente@teste.pt']]);
        $this->signRgpd($proposal);
        $this->failMailFor('cliente@teste.pt');

        $first = $this->actingAs($this->creditManager)
            ->postJson("/processos/{$proposal->id}/notes", [
                'note'              => 'Primeira nota, o relay recusa.',
                'assigned_to'       => 'cliente',
                'delivery_channels' => ['email'],
            ]);
        $first->assertOk();
        $this->assertStringContainsString('User unknown', (string) $first->json('warning'));
        $this->assertCount(1, $this->pending($proposal->fresh()));

        // O relay voltou; a nota seguinte chega ao cliente.
        $this->stopFailing();
        $second = $this->actingAs($this->creditManager)
            ->postJson("/processos/{$proposal->id}/notes", [
                'note'              => 'Segunda nota, agora chega.',
                'assigned_to'       => 'cliente',
                'delivery_channels' => ['email'],
            ]);
        $second->assertOk();
        $this->assertNull($second->json('warning'));

        // O email que SAIU para o cliente tem de estar em «Emails enviados» —
        // sem isso o histórico só teria a falha, e ela nunca se resolveria.
        // Chave PRÓPRIA da nota ao cliente, não a do aviso interno
        // (`process_note_added`): são emails diferentes e partilhar a chave
        // punha os dois no painel com o mesmo título. A falha regista-se com o
        // mesmo `attempted_type_key`, senão pendingFor() nunca a resolveria.
        $sent = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', \App\Http\Controllers\ProcessManagementController::PROCESS_NOTE_EMAIL_TYPE)
            ->where('recipient_email', 'cliente@teste.pt')
            ->get();
        $this->assertCount(1, $sent, 'A nota enviada ao cliente tem de deixar linha no histórico.');
        $this->assertFalse((bool) ($sent[0]->context['failed'] ?? false));

        $this->assertSame([], $this->pending($proposal->fresh()), 'A nota chegou: a falha anterior está resolvida.');
    }

    // ——— Lembrete manual de documentos: a GC tem de saber PORQUÊ ———

    public function test_the_manual_docs_reminder_tells_the_gc_why_the_client_was_not_reached(): void
    {
        $proposal = $this->makeProposal('Documentos requisitados', [['name' => 'João Silva', 'email' => 'cliente@teste.pt']]);
        $this->signRgpd($proposal);
        $proposal->forceFill([
            'docs_request_token'   => Str::random(64),
            'docs_request_sent_at' => now()->subDays(3),
        ])->save();
        $this->failMailFor('cliente@teste.pt');

        $response = $this->actingAs($this->creditManager)
            ->from("/processos/detalhe/{$proposal->id}")
            ->post("/processos/{$proposal->id}/docs/lembrete");

        $response->assertSessionHasErrors('docs_reminder');
        $error = session('errors')->first('docs_reminder');
        $this->assertStringContainsString('User unknown', $error, 'O erro tem de trazer o motivo do relay, não «verifica a configuração».');
        $this->assertStringContainsString('cliente@teste.pt', $error);

        $rows = $this->failedRows($proposal);
        $this->assertCount(1, $rows);
        $this->assertSame('funding_documents_reminder', $rows[0]->context['attempted_type_key']);
    }

    // ——— RGPD: a linha de falha não pode trazer o endereço de volta ———

    public function test_the_withdrawal_purges_a_failed_client_row_written_after_the_erasure(): void
    {
        $this->ensureStatus('funding-rgpd-rejected', 'Recusado RGPD');
        $proposal = $this->makeProposal('Simulação banco', [['name' => 'Joana Martins', 'email' => 'joana@teste.pt']]);
        $holder = $this->holders($proposal)->first();
        $holder->forceFill(['nif' => '245678913'])->save();
        $consent = (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'consultant_id'     => $this->creditManager->id,
            'client_email'      => 'joana@teste.pt',
            'client_name'       => 'Joana Martins',
            'client_nif'        => '245678913',
            'token'             => Str::random(48),
            'sent_at'           => now()->subDays(2),
            'signed_at'         => now()->subDay(),
        ]);
        $consent->save();

        // O relay recusa a mailbox da Joana: o aviso de recusa (enviado DEPOIS
        // da transacção de anonimização) falha e escreve uma linha de falha
        // com o endereço e a mensagem do relay — que cita o endereço.
        $this->failMailFor('joana@teste.pt');
        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        $rows = DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)
            ->get();
        $this->assertNotEmpty($rows, 'Sem linha de falha o teste não prova nada.');
        foreach ($rows as $row) {
            $this->assertStringNotContainsString('joana', mb_strtolower((string) $row->recipient_email));
            $this->assertStringNotContainsString('Joana', (string) $row->recipient_name);
            $this->assertStringNotContainsString('joana', mb_strtolower((string) $row->context));
            $this->assertStringNotContainsString('User unknown', (string) $row->context);
        }
    }
}
