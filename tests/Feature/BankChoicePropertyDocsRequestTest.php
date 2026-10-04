<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\ProposalStatusHistory;
use App\Services\PropertyDocumentRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesPropertyDocsProcesses;
use Tests\TestCase;

/**
 * LF-1460 — quando o cliente escolhe o banco na página pública, sai o pedido
 * dos documentos do imóvel para a avaliação (Q1: automático, com interruptor
 * em Administração para o pôr manual).
 *
 * O que se prova aqui: o disparo (e só um, salvo reenvio), as guardas (fechado,
 * RGPD por assinar, tipo sem imóvel), a definição manual, o WhatsApp com
 * consentimento, e que nada disto toca na etapa nem no ciclo docs_* (#514).
 */
class BankChoicePropertyDocsRequestTest extends TestCase
{
    use MakesPropertyDocsProcesses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPropertyDocs();
    }

    public function test_the_migration_seeds_the_six_property_slots_with_the_cpcv_optional(): void
    {
        $slots = $this->propertySlots();

        $this->assertSame(
            ['Plantas do Imóvel', 'Licença de Utilização', 'CPCV', 'Certificado Energético', 'Certidão Permanente', 'Caderneta Predial'],
            $slots->pluck('title')->all()
        );
        $this->assertSame(['CPCV'], $slots->where('is_required', false)->pluck('title')->values()->all());
        // Um por processo, nunca por titular; e fora de qualquer tipo real.
        $this->assertTrue($slots->every(fn ($s) => ! $s->is_per_holder && $s->financing_type === '*'));
    }

    public function test_choosing_the_bank_sends_the_property_request_to_the_first_holder(): void
    {
        $proposal = $this->makeProcess();
        $before = $proposal->only(['docs_request_token', 'docs_request_sent_at', 'docs_submitted_at', 'docs_approved_at']);

        $this->chooseBank($proposal)->assertRedirect();

        $fresh = $proposal->fresh();
        $this->assertSame('Banco Selecionado', $fresh->stage);
        $this->assertNotNull($fresh->property_docs_requested_at);
        $this->assertFalse($fresh->property_docs_request_send_failed);

        $logs = $this->emailLogs($proposal, 'funding_property_documents_request');
        $this->assertCount(1, $logs);
        $this->assertSame('ana.ferreira@cliente.test', $logs->first()->recipient_email);

        // O email leva as 6 linhas, o CPCV marcado «se existir», e o link da
        // MESMA página de documentos.
        $html = $this->sentHtmlTo('ana.ferreira@cliente.test');
        foreach ($this->propertySlots() as $slot) {
            $this->assertStringContainsString(e($slot->title), $html);
        }
        $this->assertStringContainsString('CPCV <span style="font-weight: normal; font-size: 12px;">(se existir)</span>', $html);
        $this->assertStringContainsString(route('public.docs.show', ['token' => $fresh->docs_request_token]), $html);

        // Nem o ciclo dos documentos da análise nem o token mudam.
        $this->assertEquals($before, $fresh->only(array_keys($before)));
        $this->assertTrue(ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', 'Pedido de documentos do imóvel enviado ao cliente (automático%')->exists());
    }

    public function test_the_whatsapp_goes_too_when_the_holder_consented(): void
    {
        $this->enableWhatsApp();
        $proposal = $this->makeProcess(whatsappOptIn: true);

        $this->chooseBank($proposal);

        Http::assertSentCount(1);
        $call = Http::recorded()[0][0]->data();
        $this->assertSame('funding_property_documents_request', $call['template']['name']);
        $params = array_column($call['template']['components'][0]['parameters'], 'text');
        $this->assertSame('Ana Ferreira', $params[0]);
        $this->assertSame(route('public.docs.show', ['token' => $proposal->fresh()->docs_request_token]), $params[2]);
    }

    public function test_no_whatsapp_without_the_holder_consent(): void
    {
        $this->enableWhatsApp();
        $proposal = $this->makeProcess(whatsappOptIn: false);

        $this->chooseBank($proposal);

        Http::assertSentCount(0);
        $this->assertCount(1, $this->emailLogs($proposal, 'funding_property_documents_request'));
    }

    public function test_the_request_goes_once_per_process(): void
    {
        $proposal = $this->makeProcess();
        $this->chooseBank($proposal);

        // A escolha reaberta e refeita, e o gancho chamado outra vez: nada sai.
        $proposal->fresh()->forceFill(['selected_bank_name' => null, 'bank_selected_at' => null, 'stage' => 'Simulação de Bancos Enviada'])->save();
        $this->chooseBank($proposal->fresh(), 'BPI');
        PropertyDocumentRequestService::onBankChosen($proposal->fresh());

        $this->assertCount(1, $this->emailLogs($proposal, 'funding_property_documents_request'));
    }

    public function test_with_the_manual_setting_nothing_goes_until_the_gc_asks(): void
    {
        GeneralSetting::where('key', PropertyDocumentRequestService::AUTO_SETTING_KEY)->update(['value' => 'false']);
        $proposal = $this->makeProcess();

        $this->chooseBank($proposal);

        $this->assertSame('Banco Selecionado', $proposal->fresh()->stage);
        $this->assertNull($proposal->fresh()->property_docs_requested_at);
        $this->assertCount(0, $this->emailLogs($proposal, 'funding_property_documents_request'));

        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.request', ['proposalId' => $proposal->id]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertNotNull($proposal->fresh()->property_docs_requested_at);
        $this->assertCount(1, $this->emailLogs($proposal, 'funding_property_documents_request'));
        $this->assertSame('Banco Selecionado', $proposal->fresh()->stage);
    }

    public function test_a_process_with_rgpd_still_unsigned_gets_nothing(): void
    {
        $proposal = $this->makeProcess(consentSigned: false);

        $this->chooseBank($proposal);

        $this->assertNull($proposal->fresh()->property_docs_requested_at);
        $this->assertCount(0, $this->emailLogs($proposal, 'funding_property_documents_request'));

        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.request', ['proposalId' => $proposal->id]))
            ->assertSessionHasErrors('property_docs');
        $this->assertCount(0, $this->emailLogs($proposal, 'funding_property_documents_request'));
    }

    public function test_a_closed_process_gets_nothing(): void
    {
        $proposal = $this->makeProcess(stage: 'Cancelado');

        PropertyDocumentRequestService::onBankChosen($proposal);
        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.request', ['proposalId' => $proposal->id]))
            ->assertSessionHasErrors('property_docs');

        $this->assertNull($proposal->fresh()->property_docs_requested_at);
        $this->assertCount(0, $this->emailLogs($proposal, 'funding_property_documents_request'));
        $this->assertSame('Cancelado', $proposal->fresh()->stage);
    }

    public function test_a_financing_type_without_a_property_gets_nothing(): void
    {
        $proposal = $this->makeProcess(financingType: 'Crédito ao Consumo');

        $this->chooseBank($proposal);

        $this->assertSame('Banco Selecionado', $proposal->fresh()->stage);
        $this->assertNull($proposal->fresh()->property_docs_requested_at);
        $this->assertCount(0, $this->emailLogs($proposal, 'funding_property_documents_request'));
    }

    public function test_a_resend_by_the_gc_keeps_the_stage_and_the_documents_cycle(): void
    {
        $proposal = $this->makeProcess(stage: 'Banco Selecionado', attributes: ['selected_bank_name' => 'CGD', 'bank_selected_at' => now()]);
        $proposal->forceFill(['property_docs_requested_at' => now()->subDays(3)])->save();
        $before = $proposal->fresh()->only(['stage', 'docs_request_sent_at', 'docs_submitted_at', 'docs_approved_at', 'pending_side']);

        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.request', ['proposalId' => $proposal->id]))
            ->assertSessionHas('success', 'Pedido dos documentos do imóvel reenviado por email.');

        $this->assertEquals($before, $proposal->fresh()->only(array_keys($before)));
        $this->assertCount(1, $this->emailLogs($proposal, 'funding_property_documents_request'));
        $this->assertTrue($proposal->fresh()->property_docs_requested_at->isToday());
    }

    public function test_only_the_credit_management_can_send_the_request(): void
    {
        GeneralSetting::where('key', PropertyDocumentRequestService::AUTO_SETTING_KEY)->update(['value' => 'false']);
        $proposal = $this->makeProcess(stage: 'Banco Selecionado');
        $consultant = $this->user('Consultant');
        $otherGc = $this->user('CreditTeamManager');
        $ownGc = $this->user('CreditTeamManager');
        $proposal->forceFill(['credit_manager_id' => $ownGc->id])->save();

        foreach ([$consultant, $otherGc] as $user) {
            $this->actingAs($user)
                ->post(route('process.property-docs.request', ['proposalId' => $proposal->id]))
                ->assertForbidden();
        }
        $this->assertCount(0, $this->emailLogs($proposal, 'funding_property_documents_request'));

        $this->actingAs($ownGc)
            ->post(route('process.property-docs.request', ['proposalId' => $proposal->id]))
            ->assertSessionHas('success');
        $this->assertCount(1, $this->emailLogs($proposal, 'funding_property_documents_request'));
    }

    /** Ronda 3 (revisão B): com a avaliação pedida ou para lá de Banco Selecionado não se pede nada. */
    public function test_no_request_once_the_valuation_is_marked_or_past_banco_selecionado(): void
    {
        $approved = $this->makeProcess(stage: 'Crédito Aprovado', attributes: ['selected_bank_name' => 'CGD']);
        $marked = $this->makeProcess(stage: 'Banco Selecionado', attributes: ['selected_bank_name' => 'CGD', 'property_valuation_requested_at' => now()]);

        foreach ([$approved, $marked] as $proposal) {
            $this->actingAs($this->creditManager)
                ->post(route('process.property-docs.request', ['proposalId' => $proposal->id]))
                ->assertSessionHasErrors('property_docs');
            $this->assertCount(0, $this->emailLogs($proposal, 'funding_property_documents_request'));
        }
    }

    // -----------------------------------------------------------------

    private function enableWhatsApp(): void
    {
        GeneralSetting::updateOrCreate(['key' => 'whatsapp_enabled'], ['value' => 'true', 'type' => 'boolean']);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.PROP']]], 200)]);
        config([
            'services.whatsapp.phone_number_id' => '109876543210987',
            'services.whatsapp.token'           => 'EAAtest-access-token',
            'services.whatsapp.language'        => 'pt_PT',
        ]);
        $type = EmailNotificationType::where('key', 'funding_property_documents_request')->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['channel' => 'both']);
    }

    /** O HTML do email que o mailer de testes (array) entregou a este endereço. */
    private function sentHtmlTo(string $address): string
    {
        $messages = app('mail.manager')->mailer()->getSymfonyTransport()->messages();
        foreach ($messages as $sent) {
            $email = $sent->getOriginalMessage();
            foreach ($email->getTo() as $to) {
                if ($to->getAddress() === $address) {
                    return (string) $email->getHtmlBody();
                }
            }
        }
        $this->fail("Nenhum email enviado a {$address}.");
    }
}
