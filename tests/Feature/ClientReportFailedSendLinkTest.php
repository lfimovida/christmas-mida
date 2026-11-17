<?php

namespace Tests\Feature;

use App\Mail\Transport\MailServerUnavailable;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-1157 — o relatório ao cliente carimbava `bank_choice_sent_at` ANTES de
 * saber se o email saiu. Com o envio falhado, o detalhe mostrava «Aguarda a
 * escolha do banco (link enviado em …)» e o botão de copiar o link, e a GC lia
 * que o cliente tinha o link quando nunca o recebeu.
 *
 * O contrato fixado aqui: o link só conta como enviado (data, cenário, etapa
 * «Simulação de Bancos Enviada») quando a cópia do CLIENTE sai. Uma falha —
 * do relay, do disjuntor do servidor de email, ou um endereço inválido —
 * deixa o processo como estava e a faixa vermelha do LF-1133 conta a história.
 */
class ClientReportFailedSendLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    /** Endereço => excepção que o transporte lança para ele. */
    private array $failures = [];

    /** Endereços para os quais houve tentativa de envio. */
    private array $attempted = [];

    /** Endereços que receberam o email (transporte `array`). */
    private array $delivered = [];

    protected function setUp(): void
    {
        parent::setUp();

        // O detalhe é lido só pelos props; sem manifesto do Vite aqui.
        $this->withoutVite();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');

        Event::listen(MessageSending::class, function (MessageSending $event) {
            foreach ($event->message->getTo() as $address) {
                $this->attempted[] = mb_strtolower($address->getAddress());
                $failure = $this->failures[mb_strtolower($address->getAddress())] ?? null;
                if ($failure) {
                    throw $failure;
                }
            }
        });
        Event::listen(MessageSent::class, function (MessageSent $event) {
            foreach ($event->message->getTo() as $address) {
                $this->delivered[] = mb_strtolower($address->getAddress());
            }
        });
    }

    private function makeProposal(string $holderEmail = 'cliente@teste.pt'): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->creditManager->id,
            'credit_manager_id'  => $this->creditManager->id,
            'stage'              => 'Documentos Aprovados',
            'priority'           => 'media',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => $holderEmail,
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'token'             => Str::random(48),
            'sent_at'           => now()->subDay(),
            'signed_at'         => now()->subDay(),
        ])->save();

        foreach ([0 => 'Taxa fixa', 1 => 'Taxa variável'] as $index => $name) {
            FundingSimulationMap::create([
                'proposal_id'    => $proposal->id,
                'scenario_index' => $index,
                'scenario_name'  => $name,
                'bank_name'      => 'CGD',
                'prestacao'      => '750,00€',
                'duracao'        => '30',
                'seguro_vida'    => '40,00€',
                'multirriscos'   => '20,00€',
            ]);
        }

        return $proposal->fresh();
    }

    private function send(Proposal $proposal, int $scenarioIndex = 0)
    {
        return $this->actingAs($this->creditManager)
            ->from("/processos/detalhe/{$proposal->id}")
            ->post(route('process.client-report.save', ['id' => $proposal->id]), [
                'body'           => 'Segue o relatório do processo.',
                'action'         => 'send',
                'scenario_index' => $scenarioIndex,
            ]);
    }

    private function detailProps(Proposal $proposal): array
    {
        $response = $this->actingAs($this->creditManager)->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    /** O que o cartão «Bancos» lê: sem `sent_at` não há «link enviado em» nem botão de copiar. */
    private function assertLinkNotShownAsSent(Proposal $proposal): void
    {
        $props = $this->detailProps($proposal);
        $this->assertNull($props['bankChoice']['sent_at'], 'Sem «link enviado em» quando o cliente não recebeu.');
        $this->assertNotEmpty($props['proposal']['clientEmailFailures'], 'A faixa vermelha (LF-1133) mostra a falha.');
    }

    public function test_relay_failure_does_not_stamp_the_link_nor_advance_the_stage(): void
    {
        $proposal = $this->makeProposal();
        $this->failures['cliente@teste.pt'] = new \RuntimeException('550 5.1.1 Recipient address rejected: User unknown');

        $this->send($proposal)->assertSessionHasErrors('body');
        $this->assertStringContainsString('User unknown', session('errors')->first('body'));

        $fresh = $proposal->fresh();
        $this->assertNull($fresh->bank_choice_sent_at);
        $this->assertNull($fresh->bank_choice_scenario_index);
        $this->assertSame('Documentos Aprovados', $fresh->stage);
        $this->assertLinkNotShownAsSent($fresh);
    }

    public function test_mail_breaker_open_counts_as_a_failed_send(): void
    {
        $proposal = $this->makeProposal();
        $this->failures['cliente@teste.pt'] = new MailServerUnavailable(now()->addMinute()->toIso8601String());

        $this->send($proposal)->assertSessionHasErrors('body');

        $fresh = $proposal->fresh();
        $this->assertNull($fresh->bank_choice_sent_at);
        $this->assertSame('Documentos Aprovados', $fresh->stage);
        $this->assertLinkNotShownAsSent($fresh);
    }

    public function test_invalid_client_address_does_not_stamp_the_link(): void
    {
        $proposal = $this->makeProposal(holderEmail: 'sem email');

        $this->send($proposal)->assertSessionHasErrors('body');

        $fresh = $proposal->fresh();
        $this->assertNull($fresh->bank_choice_sent_at);
        $this->assertSame('Documentos Aprovados', $fresh->stage);
        $this->assertLinkNotShownAsSent($fresh);
    }

    public function test_successful_send_stamps_the_link_and_advances_the_stage(): void
    {
        $proposal = $this->makeProposal();

        $this->send($proposal, 1)->assertSessionHasNoErrors();

        $this->assertContains('cliente@teste.pt', $this->delivered);
        $fresh = $proposal->fresh();
        $this->assertNotNull($fresh->bank_choice_sent_at);
        $this->assertNotEmpty($fresh->bank_choice_token);
        $this->assertSame(1, (int) $fresh->bank_choice_scenario_index);
        $this->assertNotNull($fresh->bank_choice_scenario_fingerprint);
        $this->assertSame('Simulação de Bancos Enviada', $fresh->stage);

        $props = $this->detailProps($fresh);
        $this->assertSame($fresh->bank_choice_sent_at->format('d-m-Y H:i'), $props['bankChoice']['sent_at']);
        $this->assertStringContainsString($fresh->bank_choice_token, (string) $props['bankChoice']['url']);
    }

    public function test_failed_resend_keeps_the_link_the_client_already_has(): void
    {
        $proposal = $this->makeProposal();
        $this->send($proposal, 0)->assertSessionHasNoErrors();
        $sent = $proposal->fresh();
        $this->assertNotNull($sent->bank_choice_sent_at);

        $this->travel(2)->days();
        $this->failures['cliente@teste.pt'] = new \RuntimeException('421 Service not available');
        $this->send($sent, 1)->assertSessionHasErrors('body');

        $after = $sent->fresh();
        // A data, o token e o cenário são os do envio que chegou: o link que o
        // cliente tem continua a abrir o cenário que lhe foi enviado.
        $this->assertEquals($sent->bank_choice_sent_at, $after->bank_choice_sent_at);
        $this->assertSame($sent->bank_choice_token, $after->bank_choice_token);
        $this->assertSame(0, (int) $after->bank_choice_scenario_index);
        $this->assertSame($sent->bank_choice_scenario_fingerprint, $after->bank_choice_scenario_fingerprint);
    }

    public function test_successful_resend_with_another_scenario_updates_the_link(): void
    {
        $proposal = $this->makeProposal();
        $this->send($proposal, 0)->assertSessionHasNoErrors();
        $sent = $proposal->fresh();

        $this->travel(2)->days();
        $this->send($sent, 1)->assertSessionHasNoErrors();

        // O carimbo corre em cada envio que chega, não só no primeiro: o mesmo
        // link passa a abrir o cenário reenviado, com a data do reenvio.
        $after = $sent->fresh();
        $this->assertSame($sent->bank_choice_token, $after->bank_choice_token);
        $this->assertSame(1, (int) $after->bank_choice_scenario_index);
        $this->assertNotSame($sent->bank_choice_scenario_fingerprint, $after->bank_choice_scenario_fingerprint);
        $this->assertTrue($after->bank_choice_sent_at->greaterThan($sent->bank_choice_sent_at));
    }

    public function test_failed_internal_copy_does_not_undo_the_client_send(): void
    {
        // LF-1526: a cópia ao consultor é opção (desligada por omissão); liga-se
        // aqui para haver uma cópia interna que falhe.
        \App\Models\EmailNotificationType::where('key', 'client_report_sent')->firstOrFail()
            ->setting->update(['include_assigned' => true]);
        $proposal = $this->makeProposal();
        $internal = mb_strtolower($this->creditManager->email);
        $this->failures[$internal] = new \RuntimeException('550 internal mailbox unavailable');

        $this->send($proposal, 1)->assertSessionHasNoErrors();

        $this->assertContains('cliente@teste.pt', $this->delivered);
        $this->assertContains($internal, $this->attempted, 'A cópia interna foi tentada.');
        $this->assertNotContains($internal, $this->delivered, 'A cópia interna falhou.');
        $fresh = $proposal->fresh();
        $this->assertNotNull($fresh->bank_choice_sent_at);
        $this->assertSame(1, (int) $fresh->bank_choice_scenario_index);
        $this->assertSame('Simulação de Bancos Enviada', $fresh->stage);
    }
}
