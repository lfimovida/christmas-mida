<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\MarketingConsent;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\RgpdConsentWithdrawalService;
use App\Support\ConsentDocumentScope;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The consent proof has to be evidence, which means it may not assert anything
 * nobody ever said. Each test here pins one thing the review round found it
 * asserting anyway — and every one of them failed before the fix.
 *
 *  - the process number printed on it is the one everybody else uses (`number`),
 *    not the primary key;
 *  - a withdrawal does not turn "never asked" into "asked and declined", and
 *    does not overwrite the timestamp that records when consent was given;
 *  - a marketing opt-in reaches the operational register, so the person it
 *    describes can actually get out (LF-100128);
 *  - the mandatory acceptance of the CGU + Política de Privacidade is enforced
 *    on the server, not merely by a disabled button;
 *  - the "Documentos Abrangidos" scope is the financing type's own set.
 */
class RgpdConsentEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');

        // A retirada regista um histórico de estado com este slug; sem ele o
        // serviço grava proposal_status_id nulo e a FK rejeita.
        if (! ProposalStatus::where('slug', 'funding-rgpd-rejected')->exists()) {
            (new ProposalStatus())->forceFill([
                'slug'               => 'funding-rgpd-rejected',
                'name'               => 'RGPD recusado',
                'business_sector_id' => 2,
            ])->save();
        }
    }

    // ————————————————————————————— helpers —————————————————————————————

    private function fundingStatus(): ProposalStatus
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            // ProposalStatus guards slug/name → forceFill (mesmo padrão do
            // RgpdMarketingConsentTest).
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return $status;
    }

    /** @return array{0: Proposal, 1: AccountHolder} */
    private function makeProcessWithHolder(string $financingType = 'Crédito Pessoal'): array
    {
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $this->fundingStatus()->id,
            'creator_id'         => $this->creditManager->id,
            // Neutral stage so accept() skips the funnel-advance branch.
            'stage'              => 'Em análise',
            'priority'           => 'media',
        ]);

        FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => $financingType,
            'requested_capital' => 100000,
        ]);

        $proposal->loadProposalDetails();

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id'    => $proposal->proposalDetails->id,
            'name'                   => 'João Silva',
            'email'                  => 'joao@teste.pt',
            'phone_number'           => '912345678',
            'first_holder'           => true,
            'identity_document_type' => 'cc',
        ])->save();

        return [$proposal->fresh(), $holder->fresh()];
    }

    private function signPayload(array $overrides = []): array
    {
        return array_merge([
            'name'           => 'João Silva',
            'email'          => 'joao@teste.pt',
            'nif'            => '123456789',
            'phone'          => '912345678',
            'terms_accepted' => 'on',
        ], $overrides);
    }

    private function proofForHolder(Proposal $proposal, AccountHolder $holder): ?array
    {
        $response = $this->actingAs($this->creditManager)
            ->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        // rgpdConsentsByHolder vive dentro da prop 'proposal' ($proposalData).
        $consents = $response->viewData('page')['props']['proposal']['rgpdConsentsByHolder'] ?? [];
        foreach ($consents as $row) {
            if (($row['account_holder_id'] ?? null) === $holder->id) {
                return $row['proof'] ?? null;
            }
        }

        return null;
    }

    // ——— The number the proof prints ———

    public function test_the_proof_prints_the_process_number_not_the_primary_key(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        // A numbered process whose number is deliberately NOT its id — which is
        // the whole point: printing the id read "GC 284" for a process the page
        // header, the bank subject and the client's own email all call 5048.
        $proposal->forceFill(['number' => '5048'])->save();

        ProposalRgpdConsent::create([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'sent_at'           => now()->subDay(),
            'signed_at'         => now(),
            'signed_ip'         => '203.0.113.9',
        ]);

        $proof = $this->proofForHolder($proposal, $holder);

        $this->assertNotNull($proof);
        $this->assertSame('5048', (string) $proof['process_gc']);
        $this->assertNotSame((string) $proposal->id, (string) $proof['process_gc']);
    }

    public function test_the_proof_names_the_assigned_credit_manager_and_never_the_consultant(): void
    {
        // LF-1476: a prova vai para os bancos; o consultor não é intermediário
        // de crédito. O payload leva só o nome da gestora atribuída.
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $gestora = User::factory()->create(['name' => 'Gestora Atribuída']);
        $gestora->assignRole('CreditManager');
        $proposal->forceFill(['credit_manager_id' => $gestora->id])->save();

        ProposalRgpdConsent::create([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'consultant_id'     => $this->creditManager->id,
            'sent_at'           => now()->subDay(),
            'signed_at'         => now(),
            'signed_ip'         => '203.0.113.9',
        ]);

        $proof = $this->proofForHolder($proposal, $holder);

        $this->assertNotNull($proof);
        $this->assertSame('Gestora Atribuída', $proof['credit_manager_name']);
        $this->assertArrayNotHasKey('consultant_name', $proof);

        // Sem gestora atribuída: a chave existe e vem vazia.
        $proposal->forceFill(['credit_manager_id' => null])->save();
        $this->assertNull($this->proofForHolder($proposal, $holder)['credit_manager_name']);
    }

    // ——— What a withdrawal may and may not rewrite ———

    public function test_a_withdrawal_leaves_a_never_asked_consent_as_never_asked(): void
    {
        // The common case today: every consent signed before this feature has
        // marketing_consent = null. Forcing false would make the proof print
        // "Não Autorizado" — an answer that was never given.
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $consent = ProposalRgpdConsent::create([
            'proposal_id'          => $proposal->id,
            'account_holder_id'    => $holder->id,
            'client_email'         => $holder->email,
            'client_name'          => $holder->name,
            'client_nif'           => '123456789',
            'sent_at'              => now()->subDay(),
            'signed_at'            => now()->subHour(),
            'signed_ip'            => '203.0.113.9',
            'marketing_consent'    => null,
            'marketing_consent_at' => null,
        ]);

        RgpdConsentWithdrawalService::withdraw($consent->fresh(), '123456789', request());

        $consent->refresh();
        $this->assertNull(
            $consent->marketing_consent,
            'Um consentimento nunca perguntado tem de continuar «não recolhido» depois da retirada.'
        );
        $this->assertNull($consent->marketing_consent_at);
    }

    public function test_a_withdrawal_demotes_a_granted_marketing_consent_but_keeps_its_timestamp(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $grantedAt = now()->subDays(3);
        $consent = ProposalRgpdConsent::create([
            'proposal_id'          => $proposal->id,
            'account_holder_id'    => $holder->id,
            'client_email'         => $holder->email,
            'client_name'          => $holder->name,
            'client_nif'           => '123456789',
            'sent_at'              => now()->subDays(4),
            'signed_at'            => $grantedAt,
            'signed_ip'            => '203.0.113.9',
            'marketing_consent'    => true,
            'marketing_consent_at' => $grantedAt,
        ]);

        RgpdConsentWithdrawalService::withdraw($consent->fresh(), '123456789', request());

        $consent->refresh();
        // The grant is revoked...
        $this->assertFalse($consent->marketing_consent);
        // ...but WHEN it was given survives. It is the Art. 7 record, next to
        // signed_at and the IPs the same service preserves on purpose; the
        // withdrawal has its own stamp in rejected_at.
        $this->assertSame(
            $grantedAt->format('Y-m-d H:i:s'),
            $consent->marketing_consent_at->format('Y-m-d H:i:s'),
            'A hora em que o consentimento foi DADO não pode ser substituída pela da retirada.'
        );
        $this->assertNotNull($consent->rejected_at);
    }

    // ——— The bridge to the operational register (LF-100128) ———

    public function test_an_opt_in_reaches_the_marketing_register_with_an_unsubscribe_token(): void
    {
        Notification::fake();

        [$proposal, $holder] = $this->makeProcessWithHolder();
        $consent = ProposalRgpdConsent::create([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'sent_at'           => now(),
        ]);

        $this->post(
            route('public.rgpd.accept', ['token' => $consent->token]),
            $this->signPayload(['marketing_consent' => 'on'])
        )->assertRedirect();

        // The Art. 7 evidence stays on the consent row...
        $this->assertTrue($consent->fresh()->marketing_consent);

        // ...and the person now exists in the register that can let them out.
        $row = MarketingConsent::where('email', 'joao@teste.pt')->first();
        $this->assertNotNull($row, 'Quem marca a caixa tem de passar a existir no registo de marketing.');
        $this->assertSame(MarketingConsent::SOURCE_CREDIT_PROCESS, $row->source);
        $this->assertTrue((bool) $row->consented);
        $this->assertNotNull($row->unsubscribe_token, 'Sem token de anulação não há forma de sair.');
        // Traceable back to the consent it came from, so a later withdrawal can
        // find it even after the anonymisation wipes client_email.
        $this->assertSame($consent->id, $row->consentable_id);
    }

    public function test_a_decline_creates_no_row_in_the_marketing_register(): void
    {
        Notification::fake();

        [$proposal, $holder] = $this->makeProcessWithHolder();
        $consent = ProposalRgpdConsent::create([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'sent_at'           => now(),
        ]);

        $this->post(
            route('public.rgpd.accept', ['token' => $consent->token]),
            $this->signPayload()
        )->assertRedirect();

        $this->assertFalse($consent->fresh()->marketing_consent);
        $this->assertSame(
            0,
            MarketingConsent::where('email', 'joao@teste.pt')->count(),
            'Quem recusou não pode entrar no registo operacional.'
        );
    }

    public function test_the_proof_reports_a_later_unsubscribe_without_rewriting_the_evidence(): void
    {
        Notification::fake();

        [$proposal, $holder] = $this->makeProcessWithHolder();
        $consent = ProposalRgpdConsent::create([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'sent_at'           => now(),
        ]);

        $this->post(
            route('public.rgpd.accept', ['token' => $consent->token]),
            $this->signPayload(['marketing_consent' => 'on'])
        )->assertRedirect();

        MarketingConsent::withdrawAll('joao@teste.pt');

        $proof = $this->proofForHolder($proposal->fresh(), $holder);

        $this->assertNotNull($proof);
        // The Art. 7 answer is untouched — it is what he answered at signing.
        $this->assertTrue($proof['marketing_consent']);
        // And the document says, next to it, that it no longer holds. Without
        // this the two stores contradict each other in silence.
        $this->assertNotNull($proof['marketing_registry']);
        $this->assertNotNull($proof['marketing_registry']['withdrawn_at_formatted']);
    }

    public function test_the_opt_in_is_active_at_signing_and_needs_no_second_confirmation(): void
    {
        // Sem segunda camada: a caixa de correio já foi provada pelo token que
        // trouxe o titular à página de assinatura, e a assinatura — com data, IP e
        // user-agent — é prova mais forte do que um clique de confirmação. Manter a
        // camada deixava quem não clicasse com «Autorizado» na prova e uma
        // subscrição que nunca ativava.
        \Illuminate\Support\Facades\Notification::fake();

        [$proposal, $holder] = $this->makeProcessWithHolder();
        $consent = ProposalRgpdConsent::create([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'sent_at'           => now(),
        ]);

        $this->post(
            route('public.rgpd.accept', ['token' => $consent->token]),
            $this->signPayload(['marketing_consent' => 'on'])
        )->assertRedirect();

        $row = MarketingConsent::where('email', 'joao@teste.pt')->firstOrFail();

        // Ativa desde a assinatura...
        $this->assertNotNull($row->confirmed_at);
        $this->assertTrue(MarketingConsent::hasActiveConsent('joao@teste.pt'));

        // ...mas com saída: o token de anulação existe e a página funciona.
        $this->assertNotNull($row->unsubscribe_token, 'Sem token de anulação não há forma de sair.');
        $this->post(route('marketing.unsubscribe', ['token' => $row->unsubscribe_token]))->assertOk();
        $this->assertFalse(MarketingConsent::hasActiveConsent('joao@teste.pt'));

        // E não saiu email de confirmação nenhum: não há nada a confirmar.
        $this->assertNull(
            $row->confirmation_sent_at,
            'O opt-in do processo de crédito não pode disparar o email de duplo opt-in do #209.'
        );
    }

    public function test_a_public_form_opt_in_still_gets_its_own_confirmation_email(): void
    {
        // A supressão é só desta origem: os formulários públicos continuam iguais.
        // O envio precisa do tipo de notificação semeado, senão
        // EmailNotificationService::send() devolve false por configuração e o
        // teste passaria a medir a infraestrutura de email em vez desta regra.
        $this->seed(\Database\Seeders\EmailNotificationTypesSeeder::class);
        \Illuminate\Support\Facades\Notification::fake();

        $row = MarketingConsent::record(
            MarketingConsent::SOURCE_CONTACT,
            'publico@teste.pt',
            true,
        );

        $this->assertNotNull($row);
        $this->assertNotNull(
            $row->fresh()->confirmation_sent_at,
            'O consentimento de um formulário público continua a receber o seu email de confirmação.'
        );

        // E a mesma escrita, com a origem do processo de crédito, não envia.
        $credit = MarketingConsent::record(
            MarketingConsent::SOURCE_CREDIT_PROCESS,
            'credito@teste.pt',
            true,
        );
        $this->assertNull($credit->fresh()->confirmation_sent_at);
    }

    // ——— The mandatory acceptance ———

    public function test_signing_without_accepting_the_terms_is_refused_by_the_server(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $consent = ProposalRgpdConsent::create([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'sent_at'           => now(),
        ]);

        $payload = $this->signPayload();
        unset($payload['terms_accepted']);

        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), $payload)
            ->assertSessionHasErrors('terms_accepted');

        $this->assertNull(
            $consent->fresh()->signed_at,
            'Sem a aceitação das CGU e da Política de Privacidade não pode ficar consentimento nenhum registado.'
        );
    }

    // ——— «Documentos Abrangidos» ———

    public function test_the_document_scope_is_the_financing_types_own_set(): void
    {
        FundingRequiredDocument::create([
            'financing_type' => 'Crédito Pessoal',
            'title'          => 'Recibos de vencimento',
            'order'          => 1,
            'is_required'    => true,
        ]);
        FundingRequiredDocument::create([
            'financing_type' => 'Transferência',
            'title'          => 'Escritura do imóvel',
            'order'          => 1,
            'is_required'    => true,
        ]);

        [$transfer] = $this->makeProcessWithHolder('Transferência');

        $titles = array_column(ConsentDocumentScope::forProposal($transfer), 'title');

        $this->assertContains('Escritura do imóvel', $titles);
        $this->assertNotContains(
            'Recibos de vencimento',
            $titles,
            'O âmbito tem de ser o do tipo de financiamento do processo, não uma lista fixa.'
        );
    }

    public function test_the_document_scope_falls_back_to_the_baseline_set_without_a_financing_type(): void
    {
        FundingRequiredDocument::create([
            'financing_type' => 'Crédito Pessoal',
            'title'          => 'Recibos de vencimento',
            'order'          => 1,
            'is_required'    => true,
        ]);

        // A tipo that has no set of its own — the same fallback the document
        // request itself uses, so the two can never disagree.
        [$proposal] = $this->makeProcessWithHolder('Tipo Sem Conjunto');

        $titles = array_column(ConsentDocumentScope::forProposal($proposal), 'title');

        $this->assertSame(['Recibos de vencimento'], $titles);
    }
}
