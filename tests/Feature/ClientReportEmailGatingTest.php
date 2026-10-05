<?php

namespace Tests\Feature;

use App\Mail\ClientReportMail;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100094 — o relatório ao cliente TEM de passar pelas Definições de Email.
 *
 * Regra permanente do projeto: todo o email de saída é gerido em Admin →
 * Definições de Email (EmailNotificationSetting). A perna que vai para o cliente
 * do ClientReportMail contornava esse portão — era enviada mesmo com o tipo
 * "client_report_sent" desligado no painel. Estes testes fixam o contrato novo:
 * desligar o tipo impede efetivamente o envio (a nenhum destinatário) e não
 * avança o processo; ligado, o cliente continua a receber (sem regressão).
 */
class ClientReportEmailGatingTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    /**
     * O tipo "client_report_sent" é semeado pela migração 2026_08_14_130000
     * (ligado, com cópias internas para CEO + superior). Aqui apenas alternamos o
     * interruptor e simplificamos os destinatários, para o caminho feliz ter só o
     * cliente e o teste isolar o portão.
     */
    private function setReportEnabled(bool $enabled): void
    {
        $type = EmailNotificationType::where('key', 'client_report_sent')->firstOrFail();
        $type->setting->update([
            'is_enabled'         => $enabled,
            'recipient_type'     => 'roles',
            'recipient_roles'    => [],
            'recipient_emails'   => [],
            'user_related_field' => null,
            'include_supervisor' => false,
        ]);
    }

    private function makeProcess(): Proposal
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
            'stage'              => 'Documentos Aprovados',
            // Fixture anterior ao fluxo de consentimento (o RGPD tem o seu teste: OutgoingSendGuardsTest).
            'rgpd_consent_flow_exempt' => true,
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        // O relatório recusa um mapa vazio (LF-100465): uma coluna comparável.
        \App\Models\FundingSimulationMap::create([
            'proposal_id' => $proposal->id, 'scenario_index' => 0, 'scenario_name' => 'Cenário 1',
            'bank_name' => 'CGD', 'prestacao' => '750,00€', 'duracao' => '30',
            'seguro_vida' => '40,00€', 'multirriscos' => '20,00€',
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'joao@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        return $proposal->fresh();
    }

    public function test_disabled_toggle_blocks_the_client_report_entirely(): void
    {
        $this->setReportEnabled(false);
        $proposal = $this->makeProcess();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->from(route('process.detail', ['processId' => $proposal->id]))
            ->post(route('process.client-report.save', ['id' => $proposal->id]), [
                'body'   => 'Relatório de teste com as propostas dos bancos.',
                'action' => 'send',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('body');

        // Nada sai — nem ao cliente, nem cópias internas.
        Mail::assertNothingSent();

        // O processo NÃO avança e o relatório não fica marcado como enviado.
        $fresh = $proposal->fresh();
        $this->assertSame('Documentos Aprovados', $fresh->stage);
        $this->assertNull($fresh->bank_choice_token);
        $this->assertDatabaseMissing('proposal_client_reports', [
            'proposal_id' => $proposal->id,
            'status'      => 'sent',
        ]);
    }

    public function test_enabled_toggle_sends_the_report_to_the_client(): void
    {
        $this->setReportEnabled(true);
        $proposal = $this->makeProcess();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.client-report.save', ['id' => $proposal->id]), [
                'body'   => 'Relatório de teste com as propostas dos bancos.',
                'action' => 'send',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        Mail::assertSent(ClientReportMail::class, function ($mail) {
            return $mail->audience === 'client'
                && $mail->hasTo('joao@teste.pt');
        });

        $fresh = $proposal->fresh();
        $this->assertSame('Simulação de Bancos Enviada', $fresh->stage);
        $this->assertDatabaseHas('proposal_client_reports', [
            'proposal_id' => $proposal->id,
            'status'      => 'sent',
        ]);
    }
}
