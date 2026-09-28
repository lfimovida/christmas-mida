<?php

namespace Tests\Feature;

use App\Models\RealEstateProcess;
use App\Models\RealEstateRgpdConsent;
use App\Models\User;
use App\Notifications\RealEstateRgpdConsentConfirmedNotification;
use App\Notifications\RealEstateRgpdConsentRequestNotification;
use App\Notifications\RealEstateRgpdSignedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1166 F2 — RGPD do proprietário por link público, com prova: «Enviar
 * RGPD» gera o token e o email; a página pública mostra/aceita/recusa; a
 * assinatura fica com IP e data e alimenta a prova e a banda de estado.
 */
class RealEstateRgpdConsentTest extends TestCase
{
    use RefreshDatabase;
    use MakesRealEstateProcesses;

    private User $consultant;
    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Notification::fake();

        $this->consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        $this->process = $this->makeProcess($this->consultant);
    }

    private function sendRgpd(?User $as = null)
    {
        return $this->actingAs($as ?? $this->consultant)
            ->from(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->post(route('real-estate.process.send-rgpd', ['id' => $this->process->id]));
    }

    public function test_enviar_rgpd_creates_the_token_and_emails_the_owner(): void
    {
        $this->sendRgpd()->assertSessionHasNoErrors();

        $consent = RealEstateRgpdConsent::sole();
        $this->assertSame(64, strlen($consent->token));
        $this->assertNotNull($consent->sent_at);
        $this->assertTrue($consent->isPending());
        $this->assertSame('maria.proprietaria@example.test', $consent->client_email);
        $this->assertSame($this->consultant->id, $consent->consultant_id);

        Notification::assertSentOnDemand(RealEstateRgpdConsentRequestNotification::class, function ($n, $channels, $notifiable) use ($consent) {
            return $notifiable->routes['mail'] === 'maria.proprietaria@example.test'
                && $n->logData()['signing_url'] === route('public.real-estate-rgpd.show', ['token' => $consent->token]);
        });

        $this->actingAs($this->consultant)->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('process.rgpd.status', 'pending')
                ->where('process.rgpd.public_url', $consent->publicUrl()));
    }

    public function test_it_refuses_to_send_without_a_valid_owner_email(): void
    {
        $this->process->forceFill(['owner_email' => null])->save();
        $this->sendRgpd()->assertSessionHasErrors('owner_email');
        $this->assertSame(0, RealEstateRgpdConsent::count());
    }

    public function test_the_public_page_renders_the_pending_state(): void
    {
        $this->sendRgpd();
        $consent = RealEstateRgpdConsent::sole();

        $this->get(route('public.real-estate-rgpd.show', ['token' => $consent->token]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/RealEstateRgpdConsent')
                ->where('state', 'pending')
                ->where('clientData.name', 'Maria Proprietária')
                ->where('clientData.email', 'maria.proprietaria@example.test')
                ->missing('propertyLabel'));

        $this->get(route('public.real-estate-rgpd.show', ['token' => str_repeat('x', 64)]))->assertNotFound();
    }

    public function test_accepting_records_the_proof_updates_the_owner_and_notifies(): void
    {
        $this->sendRgpd();
        $consent = RealEstateRgpdConsent::sole();

        // Sem aceitar as condições: nada.
        $this->from(route('public.real-estate-rgpd.show', ['token' => $consent->token]))
            ->post(route('public.real-estate-rgpd.accept', ['token' => $consent->token]), [
                'name' => 'Maria Proprietária', 'email' => 'maria.proprietaria@example.test', 'nif' => '123456789', 'phone' => '912345678',
            ])->assertSessionHasErrors('terms_accepted');
        $this->assertNull($consent->fresh()->signed_at);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post(route('public.real-estate-rgpd.accept', ['token' => $consent->token]), [
                'name' => 'Maria Proprietária Silva',
                'email' => 'maria.proprietaria@example.test',
                'nif' => '123456789',
                'phone' => '912345678',
                'terms_accepted' => 'on',
                'marketing_consent' => 'on',
            ])->assertRedirect(route('public.real-estate-rgpd.show', ['token' => $consent->token]));

        $consent->refresh();
        $this->assertNotNull($consent->signed_at);
        $this->assertSame('203.0.113.9', $consent->getAttributes()['signed_ip']);
        $this->assertTrue($consent->marketing_consent);
        $this->assertTrue($this->process->fresh()->rgpdSigned());
        $this->assertSame('123456789', $this->process->fresh()->owner_nif, 'o NIF confirmado passa para o processo');
        $this->assertSame('Maria Proprietária Silva', $this->process->fresh()->owner_name);

        Notification::assertSentOnDemand(RealEstateRgpdConsentConfirmedNotification::class);
        Notification::assertSentTo($this->consultant, RealEstateRgpdSignedNotification::class, fn ($n) => empty($n->logData()['rejected']));

        $this->get(route('public.real-estate-rgpd.show', ['token' => $consent->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'accepted')->where('marketingConsent', true));

        $this->actingAs($this->consultant)->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('process.rgpd.status', 'signed')
                ->where('process.rgpd.proof.client_nif', '123456789')
                ->where('process.rgpd.proof.process_number', $this->process->number)
                ->where('process.rgpd.proof.consultant_name', $this->consultant->name)
                ->where('process.rgpd.proof.marketing_consent', true)
                ->missing('process.rgpd.proof.signed_ip'));

        // Quem agiu foi o proprietário — o histórico não o atribui ao consultor.
        $this->assertDatabaseHas('real_estate_process_stage_histories', [
            'real_estate_process_id' => $this->process->id,
            'user_id' => null,
            'description' => 'O proprietário assinou o consentimento RGPD na página pública.',
        ]);
        // Três linhas, do mais recente para o mais antigo, e cada uma diz de
        // quem foi: o avanço que a assinatura desencadeou, a assinatura em si,
        // e o avanço que o envio do pedido tinha desencadeado antes.
        // É a assinatura que move o processo — não avança mais do que isto
        // porque falta o contrato de angariação.
        $this->actingAs($this->consultant)->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('process.stage_history.0.user', 'Automático')
                ->where('process.stage_history.0.automatic', true)
                ->where('process.stage_history.0.from', 'Consentimento RGPD')
                ->where('process.stage_history.0.to', 'Angariação do Imóvel')
                ->where('process.stage_history.1.user', 'Proprietário (página pública)')
                ->where('process.stage_history.1.automatic', false)
                ->where('process.stage_history.2.user', 'Automático')
                ->where('process.stage_history.2.to', 'Consentimento RGPD'));

        // Assinado: reenviar não cria outro pedido nem outro email.
        $this->sendRgpd();
        $this->assertSame(1, RealEstateRgpdConsent::count());
        Notification::assertSentOnDemandTimes(RealEstateRgpdConsentRequestNotification::class, 1);
    }

    public function test_refusing_closes_the_process_as_recusado(): void
    {
        $this->sendRgpd();
        $consent = RealEstateRgpdConsent::sole();

        $this->post(route('public.real-estate-rgpd.reject', ['token' => $consent->token]))
            ->assertRedirect(route('public.real-estate-rgpd.show', ['token' => $consent->token]));

        $fresh = $this->process->fresh();
        $this->assertSame('Recusado', $fresh->stage);
        $this->assertNotNull($fresh->closed_at);
        $this->assertNotNull($consent->fresh()->rejected_at);
        // O pedido enviado já tinha levado o processo a «Consentimento RGPD»,
        // que é onde ele espera pela assinatura — por isso a recusa fecha-o a
        // partir dali, e não de «Angariação», onde nunca chegou a estar.
        $this->assertDatabaseHas('real_estate_process_stage_histories', [
            'real_estate_process_id' => $fresh->id,
            'user_id' => null,
            'from_stage' => 'Consentimento RGPD',
            'to_stage' => 'Recusado',
        ]);
        Notification::assertSentTo($this->consultant, RealEstateRgpdSignedNotification::class, fn ($n) => $n->logData()['rejected'] === true);

        $this->get(route('public.real-estate-rgpd.show', ['token' => $consent->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'expired')->where('rejectedExplicit', true));

        $this->actingAs($this->consultant)->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('process.rgpd.status', 'rejected')->where('process.is_completed', true));
    }

    public function test_a_reopened_process_can_ask_for_a_new_consent_after_a_refusal(): void
    {
        $this->sendRgpd();
        $refused = RealEstateRgpdConsent::sole();
        $this->post(route('public.real-estate-rgpd.reject', ['token' => $refused->token]));
        $this->assertSame('Recusado', $this->process->fresh()->stage);

        // Fechado: nada a reenviar, a recusa fica.
        $this->sendRgpd();
        $this->assertSame(1, RealEstateRgpdConsent::count());

        // O Gestor(a) reabre → a recusa deixa de ser o consentimento activo.
        $manager = $this->userWithRole('RealEstateManager');
        $this->actingAs($manager)->patch(route('real-estate.process.update-stage', ['id' => $this->process->id]), ['stage' => 'Novo'])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($refused->fresh()->superseded_at);
        $this->assertNull($this->process->fresh()->activeRgpdConsent());

        $this->sendRgpd()->assertSessionHasNoErrors();
        $this->assertSame(2, RealEstateRgpdConsent::count());
        $new = $this->process->fresh()->activeRgpdConsent();
        $this->assertTrue($new->isPending());
        Notification::assertSentOnDemandTimes(RealEstateRgpdConsentRequestNotification::class, 2);

        // E o portão volta a abrir com a assinatura nova.
        $this->post(route('public.real-estate-rgpd.accept', ['token' => $new->token]), [
            'name' => 'Maria Proprietária', 'email' => 'maria.proprietaria@example.test', 'nif' => '123456789', 'phone' => '912345678', 'terms_accepted' => 'on',
        ]);
        $this->assertTrue($this->process->fresh()->rgpdSigned());
    }

    public function test_a_superseded_link_shows_nothing_and_accepts_nothing(): void
    {
        $this->sendRgpd();
        $old = RealEstateRgpdConsent::sole();

        $this->actingAs($this->consultant)->patch(route('real-estate.process.update-owner', ['id' => $this->process->id]), [
            'owner_name' => 'Maria Proprietária', 'owner_email' => 'outro@example.test', 'owner_phone' => '912345678',
        ]);

        // O link antigo está numa caixa de correio errada: nem formulário nem dados.
        $this->get(route('public.real-estate-rgpd.show', ['token' => $old->token]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('state', 'expired')
                ->where('clientData', null)
                ->where('clientName', null));

        $this->post(route('public.real-estate-rgpd.accept', ['token' => $old->token]), [
            'name' => 'Intruso', 'email' => 'intruso@example.test', 'nif' => '111111111', 'phone' => '900000000', 'terms_accepted' => 'on',
        ]);
        $this->assertNull($old->fresh()->signed_at);
        $this->assertFalse($this->process->fresh()->rgpdSigned());
    }

    public function test_changing_the_owner_email_supersedes_a_pending_request(): void
    {
        $this->sendRgpd();
        $consent = RealEstateRgpdConsent::sole();

        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-owner', ['id' => $this->process->id]), [
                'owner_name' => 'Maria Proprietária',
                'owner_email' => 'outro@example.test',
                'owner_phone' => '912345678',
            ])->assertSessionHasNoErrors();

        $this->assertNotNull($consent->fresh()->superseded_at);
        $this->assertNull($this->process->fresh()->activeRgpdConsent());

        // Reenviar cria um pedido novo para o email novo.
        $this->sendRgpd()->assertSessionHasNoErrors();
        $this->assertSame(2, RealEstateRgpdConsent::count());
        $this->assertSame('outro@example.test', $this->process->fresh()->activeRgpdConsent()->client_email);
    }

    public function test_a_stranger_cannot_send_the_rgpd(): void
    {
        $this->sendRgpd($this->userWithRole('Consultant'))->assertNotFound();
        $this->assertSame(0, RealEstateRgpdConsent::count());
    }
}
