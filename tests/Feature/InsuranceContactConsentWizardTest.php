<?php

namespace Tests\Feature;

use App\Models\ClientContactConsent;
use App\Models\InsuranceRgpdConsent;
use App\Models\WhatsAppMessage;
use App\Notifications\InsuranceProposalReceivedClientNotification;
use App\Notifications\InsuranceRgpdConsentRequestNotification;
use App\Services\WhatsAppService;
use App\Models\Policyholder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1773 — the emission wizard asks the consultant, on the policyholder's own
 * step, whether the client accepts WhatsApp messages (required; email is not
 * asked: it counts as authorised until the client answers, 19/11) and saves
 * it as the first history row when the proposal is issued.
 */
class InsuranceContactConsentWizardTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    /** LF-101106 — the policy variant's type, and its notification (a string: it may not exist yet). */
    private const POLICY_TYPE = 'insurance_policy_issued_client';
    private const POLICY_NOTIFICATION = 'App\\Notifications\\InsurancePolicyIssuedClientNotification';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('private');

        Role::findOrCreate('Consultant', 'web');
        $this->consultant = User::factory()->create(['name' => 'Consultora Teste']);
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'seguros']);
        DB::table('proposal_statuses')->insert(['name' => 'Pendente de validação', 'slug' => 'insurance-pending-validation', 'business_sector_id' => 1]);
        DB::table('insurance_types')->insertOrIgnore(['id' => 4, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'vida-pleno-lf1773', 'rv_code' => 'RV04']);
        DB::table('genders')->insertOrIgnore(['id' => 1, 'name' => 'Feminino']);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);
        // The identity documents are not what this card tests.
        \App\Models\GeneralSetting::setValue('cc_upload_mandatory', false);

        // The wizard of LF-1773 alone: the RGPD request and the «proposta
        // recebida» message are InsuranceProposalReceivedTest's.
        config([
            'services.insurance_contact_consent.enabled' => true,
            'services.insurance_rgpd.consent_enabled' => false,
        ]);
        Notification::fake();
    }

    // ---- the holder's step: one WhatsApp question ---------------------------

    public function test_the_holder_step_refuses_without_the_whatsapp_answer_and_asks_nothing_about_email(): void
    {
        $this->startWizard(firstInsured: false, upTo: 'proposal.policyholder');

        $this->post(route('proposal.policyholder-post'), $this->person('Tiago Tomador', '300000001') + ['entity_type' => 'singular', 'resides_in_portugal' => 1])
            ->assertSessionHasErrors(['contact_consent_whatsapp' => 'Responde à pergunta do WhatsApp para continuar.'])
            ->assertSessionDoesntHaveErrors(['contact_consent_email']);

        // An email answer sent anyway is not kept: email is not asked any more.
        $this->post(route('proposal.policyholder-post'), $this->person('Tiago Tomador', '300000001') + [
            'entity_type' => 'singular', 'resides_in_portugal' => 1, 'contact_consent_email' => false, 'contact_consent_whatsapp' => true,
        ])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('contact_consent_email', session('proposal')['steps']['proposal.policyholder']);
    }

    public function test_the_holder_step_keeps_the_answer_for_the_way_back_and_says_it_asks(): void
    {
        $this->startWizard(firstInsured: false, upTo: 'proposal.policyholder');
        $this->get(route('proposal.policyholder'))->assertInertia(fn ($page) => $page->where('asksContactConsent', true));

        $this->post(route('proposal.policyholder-post'), $this->person('Tiago Tomador', '300000001') + [
            'entity_type' => 'singular', 'resides_in_portugal' => 1, 'contact_consent_whatsapp' => false,
        ])->assertRedirect(route('proposal.first-insured-person'))->assertSessionHasNoErrors();

        $this->assertFalse(session('proposal')['steps']['proposal.policyholder']['contact_consent_whatsapp']);
        $this->get(route('proposal.policyholder'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('stepData.contact_consent_whatsapp', false));
    }

    public function test_a_company_holder_is_asked_too(): void
    {
        $this->startWizard(firstInsured: false, upTo: 'proposal.policyholder');

        $this->post(route('proposal.policyholder-post'), [
            'entity_type' => 'company', 'name' => 'Empresa Teste, Lda', 'taxpayer_number' => '500000000',
            'email' => 'empresa@example.invalid', 'phone_number' => '910000000', 'address' => 'Rua 1', 'zip_code' => '1000-001',
            'resides_in_portugal' => 1,
        ])->assertSessionHasErrors(['contact_consent_whatsapp' => 'Responde à pergunta do WhatsApp para continuar.']);
    }

    /** Holder = first insured: the «tomador» step is skipped, so the first insured person's step asks. */
    public function test_when_the_holder_is_the_first_insured_person_that_step_asks(): void
    {
        $this->startWizard(firstInsured: true, upTo: 'proposal.first-insured-person');
        $this->get(route('proposal.first-insured-person'))->assertInertia(fn ($page) => $page->where('asksContactConsent', true));

        $this->post(route('proposal.first-insured-person-post'), $this->insuredForm('Diana Primeira', '300000002'))
            ->assertSessionHasErrors(['contact_consent_whatsapp']);
    }

    /** A first insured person who is not the holder is not asked (the holder's step was). */
    public function test_an_insured_person_who_is_not_the_holder_is_not_asked(): void
    {
        $this->startWizard(firstInsured: false, upTo: 'proposal.first-insured-person');
        $this->get(route('proposal.first-insured-person'))->assertInertia(fn ($page) => $page->where('asksContactConsent', false));

        $this->post(route('proposal.first-insured-person-post'), $this->insuredForm('Diana Primeira', '300000002'))
            ->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('contact_consent_whatsapp', session('proposal')['steps']['proposal.first-insured-person']);
    }

    /** Flag off = main: no question, no error, nothing recorded on issue. */
    public function test_with_the_flag_off_nothing_is_asked_or_recorded(): void
    {
        config(['services.insurance_contact_consent.enabled' => false]);
        $this->startWizard(firstInsured: false, upTo: 'proposal.policyholder');
        $this->get(route('proposal.policyholder'))->assertInertia(fn ($page) => $page->where('asksContactConsent', false));

        $this->post(route('proposal.policyholder-post'), $this->person('Tiago Tomador', '300000001') + ['entity_type' => 'singular', 'resides_in_portugal' => 1])
            ->assertSessionHasNoErrors();

        $this->startWizard(firstInsured: false, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, ClientContactConsent::count());
    }

    // ---- issuing the proposal records the answer ---------------------------

    public function test_issuing_records_only_the_whatsapp_answer_and_email_counts_as_authorised(): void
    {
        $this->startWizard(firstInsured: false, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => false]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        $holder = Policyholder::sole();
        $this->assertSame('Tiago Tomador', $holder->name);
        $this->assertSame(['email' => null, 'whatsapp' => false], ClientContactConsent::currentFor($holder));
        $this->assertSame(['email' => true, 'whatsapp' => false], ClientContactConsent::startingAnswersFor($holder));
        $this->assertSame(1, ClientContactConsent::count(), 'one whatsapp row, no email row');
        $this->assertDatabaseHas('client_contact_consents', [
            'consentable_id' => $holder->id,
            'channel' => 'whatsapp',
            'granted' => false,
            'source' => ClientContactConsent::SOURCE_CONSULTANT_DECLARED,
            'consent_text' => 'O cliente aceita receber mensagens da L&F por WhatsApp?',
            'recorded_by' => $this->consultant->id,
        ]);
    }

    public function test_issuing_records_the_answer_when_the_holder_is_the_first_insured_person(): void
    {
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        $holder = Policyholder::sole();
        $this->assertSame('Diana Primeira', $holder->name);
        $this->assertSame(['email' => null, 'whatsapp' => true], ClientContactConsent::currentFor($holder));
        $this->assertSame(1, ClientContactConsent::count(), 'only the holder is recorded, not the other insured people');
    }

    /** A draft saved before LF-1773 has no answer: issued as «por perguntar», nothing invented. */
    public function test_an_old_draft_without_answers_is_issued_as_not_asked(): void
    {
        $this->startWizard(firstInsured: false, upTo: 'proposal.insurance-cc-upload');

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(['email' => null, 'whatsapp' => null], ClientContactConsent::currentFor(Policyholder::sole()));
        $this->assertSame(0, ClientContactConsent::count());
    }

    // ---- on submit: the holder's ONE message (§3) --------------------------

    public function test_the_holder_gets_one_combined_message_and_the_insured_person_the_plain_request(): void
    {
        $this->rgpdOn();
        $this->startWizard(firstInsured: false, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => false]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        $holder = Policyholder::sole();
        $holderConsent = InsuranceRgpdConsent::whereNotNull('policyholder_id')->sole();
        $this->assertNotNull($holderConsent->sent_at, 'the holder card reads «Enviado em …»');
        Notification::assertSentOnDemandTimes(InsuranceProposalReceivedClientNotification::class, 1);
        Notification::assertSentOnDemand(InsuranceProposalReceivedClientNotification::class, function ($n, $channels, $notifiable) use ($holder, $holderConsent) {
            $data = $n->logData();

            return $notifiable->routes['mail'] === $holder->email
                && $data['consent_url'] === route('public.insurance-rgpd.show', ['token' => $holderConsent->token])
                && $data['with_rgpd'] === true
                && $data['first_name'] === 'Tiago'
                && $data['proposal_number'] === 'Nº ' . $holderConsent->proposal_id
                && $n->toMail($notifiable)->subject === 'A tua proposta de seguro foi recebida — falta um passo';
        });
        // The insured person: the plain RGPD request, as before; the holder: never the plain one.
        Notification::assertSentOnDemandTimes(InsuranceRgpdConsentRequestNotification::class, 1);
        Notification::assertSentOnDemand(InsuranceRgpdConsentRequestNotification::class, fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === 'titular.300000002@example.invalid');
    }

    public function test_a_holder_who_is_the_first_insured_person_gets_a_single_message(): void
    {
        $this->rgpdOn();
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        Notification::assertSentOnDemandTimes(InsuranceProposalReceivedClientNotification::class, 1);
        Notification::assertNotSentTo(new \Illuminate\Notifications\AnonymousNotifiable, InsuranceRgpdConsentRequestNotification::class);
        $this->assertSame(1, InsuranceRgpdConsent::count());
    }

    public function test_a_company_holder_gets_the_contact_page_variant(): void
    {
        $this->rgpdOn();
        $this->startWizard(firstInsured: false, upTo: 'proposal.insurance-cc-upload', holderConsent: ['entity_type' => 'company', 'name' => 'Empresa Teste, Lda', 'contact_consent_whatsapp' => false]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        $holder = Policyholder::sole();
        $this->assertSame(64, strlen((string) $holder->contact_preferences_token));
        Notification::assertSentOnDemand(InsuranceProposalReceivedClientNotification::class, function ($n, $channels, $notifiable) use ($holder) {
            $data = $n->logData();
            $html = view('emails.notifications.insurance-proposal-received-client', ['data' => $data, 'relatedModel' => null, 'notifiable' => null])->render();

            return $notifiable->routes['mail'] === $holder->email
                && $data['consent_url'] === route('public.contact-preferences.show', ['token' => $holder->contact_preferences_token])
                && $data['with_rgpd'] === false
                && str_contains($html, 'Escolher como prefiro ser contactado')
                && str_contains($html, 'precisamos que nos digas como preferes ser contactado (email, WhatsApp ou os dois).')
                && ! str_contains($html, 'autorizares o seu tratamento');
        });
        // The insured person still gets the plain request.
        Notification::assertSentOnDemandTimes(InsuranceRgpdConsentRequestNotification::class, 1);
    }

    public function test_with_the_rgpd_flag_off_the_holder_gets_the_contact_page_variant(): void
    {
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(0, InsuranceRgpdConsent::count());
        Notification::assertSentOnDemand(InsuranceProposalReceivedClientNotification::class, fn ($n) => $n->logData()['with_rgpd'] === false
            && str_contains($n->logData()['consent_url'], '/publico/contacto/'));
    }

    /** Flag off = main: the holder gets the plain RGPD request, no new email, no WhatsApp. */
    public function test_with_the_contact_flag_off_the_holder_gets_the_plain_rgpd_request(): void
    {
        $this->rgpdOn();
        $this->whatsAppOn();
        config(['services.insurance_contact_consent.enabled' => false]);
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        Notification::assertSentOnDemandTimes(InsuranceRgpdConsentRequestNotification::class, 1);
        Notification::assertNotSentTo(new \Illuminate\Notifications\AnonymousNotifiable, InsuranceProposalReceivedClientNotification::class);
        Http::assertNothingSent();
        $this->assertNull(Policyholder::sole()->contact_preferences_token);
    }

    public function test_the_whatsapp_goes_with_the_opt_in_from_the_insurance_sender_with_the_link_as_button(): void
    {
        $this->rgpdOn();
        $this->whatsAppOn();
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        $token = InsuranceRgpdConsent::sole()->token;
        $proposalId = InsuranceRgpdConsent::sole()->proposal_id;
        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($token, $proposalId) {
            $components = collect($request['template']['components']);

            return str_contains($request->url(), '/insurance-sender-id/messages')
                && $request['template']['name'] === 'lf_insurance_received'
                && $components->firstWhere('type', 'body')['parameters'] === [
                    ['type' => 'text', 'text' => 'Diana'],
                    ['type' => 'text', 'text' => 'Seguro de Vida Pleno'],
                    ['type' => 'text', 'text' => 'Nº ' . $proposalId],
                    ['type' => 'text', 'text' => 'Consultora Teste'],
                ]
                && $components->firstWhere('type', 'button') === [
                    'type' => 'button', 'sub_type' => 'url', 'index' => '0',
                    'parameters' => [['type' => 'text', 'text' => 'rgpd-seguro/' . $token]],
                ];
        });
        $this->assertSame('sent', WhatsAppMessage::sole()->status);
        $this->assertSame('insurance_proposal_received_client', WhatsAppMessage::sole()->type_key);
        // The history keeps the template text exactly as L&F submits it to Meta.
        $this->assertSame(
            'Olá Diana, a tua proposta de Seguro de Vida Pleno (Nº ' . $proposalId . ') foi submetida pelo teu consultor Consultora Teste. Para avançar, confirma os teus dados e diz-nos como preferes ser contactado.',
            WhatsAppMessage::sole()->body
        );
    }

    /** A relay failure is recorded once, with the relay's message — not a second row saying «type off». */
    public function test_a_relay_failure_on_the_contact_page_variant_is_recorded_once(): void
    {
        Notification::swap(new \Illuminate\Notifications\ChannelManager($this->app));
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function () {
            throw new \RuntimeException('relay recusou a ligação');
        });
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => false]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect();

        $rows = \App\Models\ProposalEmailLog::where('email_type_key', \App\Models\ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)->get()
            ->filter(fn ($r) => ($r->context['attempted_type_key'] ?? null) === 'insurance_proposal_received_client');
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('relay recusou a ligação', $rows->first()->context['error']);
        $this->assertSame(1, $rows->first()->context['attempts']);
    }

    /** Type switched off: nothing recorded by the send, so this code records the reason. */
    public function test_a_type_switched_off_on_the_contact_page_variant_is_recorded_with_its_reason(): void
    {
        \App\Models\EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', 'insurance_proposal_received_client'))
            ->update(['is_enabled' => false]);
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => false]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect();

        $rows = \App\Models\ProposalEmailLog::where('email_type_key', \App\Models\ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)->get()
            ->filter(fn ($r) => ($r->context['attempted_type_key'] ?? null) === 'insurance_proposal_received_client');
        $this->assertCount(1, $rows);
        $this->assertSame(\App\Services\Insurance\ProposalReceivedMessage::TYPE_OFF_REASON, $rows->first()->context['error']);
    }

    public function test_without_the_whatsapp_opt_in_nothing_goes_to_meta(): void
    {
        $this->rgpdOn();
        $this->whatsAppOn();
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => false]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count());
        Notification::assertSentOnDemandTimes(InsuranceProposalReceivedClientNotification::class, 1);
    }

    /** Test environments: the same allow-list as credit (WhatsAppService::resolveRecipient). */
    public function test_on_a_test_environment_a_number_off_the_allowed_list_is_not_delivered(): void
    {
        $this->rgpdOn();
        $this->whatsAppOn();
        config(['services.whatsapp.dev_guard' => true, 'services.whatsapp.dev_allowed_recipients' => '', 'services.whatsapp.dev_override_recipient' => null]);
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        Http::assertNothingSent();
        $row = WhatsAppMessage::sole();
        $this->assertSame(WhatsAppService::STATUS_NOT_SENT_TEST, $row->status);
        $this->assertSame('insurance_proposal_received_client', $row->type_key);
    }

    public function test_reenviar_pedido_on_the_holders_row_resends_the_combined_message(): void
    {
        $this->rgpdOn();
        $this->whatsAppOn();
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $consent = InsuranceRgpdConsent::sole();
        $this->consultant->forceFill(['can_access_insurance' => true])->save();

        $this->actingAs($this->consultant)
            ->postJson(route('proposal.insurance-rgpd.resend', ['id' => $consent->proposal_id, 'type' => 'policyholder', 'personId' => $consent->policyholder_id]))
            ->assertOk();

        Notification::assertSentOnDemandTimes(InsuranceProposalReceivedClientNotification::class, 2);
        Notification::assertNotSentTo(new \Illuminate\Notifications\AnonymousNotifiable, InsuranceRgpdConsentRequestNotification::class);
        Http::assertSentCount(2);
    }

    /** LF-101106 — «Reenviar pedido» after issue: the holder's email is about the policy, not the proposal. */
    public function test_reenviar_pedido_after_issue_sends_the_policy_variant_of_the_holders_email(): void
    {
        $this->rgpdOn();
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => false]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $consent = InsuranceRgpdConsent::sole();
        $this->consultant->forceFill(['can_access_insurance' => true])->save();

        // On submit (no policy): the proposal wording, as before.
        Notification::assertSentOnDemand(InsuranceProposalReceivedClientNotification::class, function ($n, $c, $notifiable) {
            $text = $this->mailText($n, $notifiable);

            return $n->toMail($notifiable)->subject === 'A tua proposta de seguro foi recebida — falta um passo'
                && str_contains($text, 'submeteu a tua proposta de Seguro de Vida Pleno')
                && str_contains($text, 'Quando a apólice estiver ativa, avisamos-te.');
        });

        foreach (['active' => null, 'annulled' => '2026-11-20'] as $case => $cancelDate) {
            DB::table('policies')->delete();
            $this->makePolicyFor($consent->proposal_id, 'RV04/123456');
            DB::table('policies')->update(['cancel_date' => $cancelDate]);
            Notification::fake();

            $this->actingAs($this->consultant)
                ->postJson(route('proposal.insurance-rgpd.resend', ['id' => $consent->proposal_id, 'type' => 'policyholder', 'personId' => $consent->policyholder_id]))
                ->assertOk();

            // Its own type (Admin → Definições de Email), never the «proposta recebida» one.
            Notification::assertNotSentTo(new \Illuminate\Notifications\AnonymousNotifiable, InsuranceProposalReceivedClientNotification::class);
            Notification::assertSentOnDemandTimes(self::POLICY_NOTIFICATION, 1);
            Notification::assertSentOnDemand(self::POLICY_NOTIFICATION, function ($n, $c, $notifiable) use ($consent, $case) {
                $mail = $n->toMail($notifiable);
                $text = $this->mailText($n, $notifiable);
                $this->assertSame('A tua apólice de seguro — falta um passo', $mail->subject, $case);
                $this->assertStringContainsString('A tua apólice de Seguro de Vida Pleno (Nº RV04/123456) já está emitida. Para a gerirmos junto da seguradora, confirma os teus dados e diz-nos como preferes ser contactado.', $text, $case);
                $this->assertStringNotContainsString('Quando a apólice estiver ativa, avisamos-te.', $text, $case);
                $this->assertStringNotContainsString('proposta', $text, $case);
                $this->assertStringContainsString(route('public.insurance-rgpd.show', ['token' => $consent->token]), $text, "{$case}: the same link");

                return $notifiable->routes['mail'] === $consent->client_email;
            });
        }
    }

    /** LF-101106 — the policy variant's own Email Settings row: on, to the client, «Email» only until Meta approves the template. */
    public function test_the_policy_variant_has_its_own_email_settings_row_on_and_email_only(): void
    {
        $type = \App\Models\EmailNotificationType::where('key', self::POLICY_TYPE)->first();
        $this->assertNotNull($type, 'the type exists after the migrations');
        $this->assertTrue((bool) $type->is_active);
        $this->assertSame('Seguros — Apólice Emitida: Falta um Passo (Cliente)', $type->name);
        $this->assertSame('proposals', $type->category);
        $this->assertTrue((bool) $type->setting->is_enabled, 'the resend after issue still goes out by email');
        $this->assertSame('user_related', $type->setting->recipient_type);
        $this->assertSame('form_email', $type->setting->user_related_field);
        $this->assertSame('email', $type->setting->channel);
        $this->assertContains(self::POLICY_TYPE, \App\Models\EmailNotificationType::CLIENT_FACING_KEYS);
        $this->assertSame(self::POLICY_TYPE, config('services.whatsapp.templates.' . self::POLICY_TYPE), 'listed for Meta, mapped by its own name');
    }

    /** LF-101106 — Admin → Definições de Email, «Enviar teste» and the test to an address: the policy row's test email is the policy variant. */
    public function test_the_policy_rows_test_email_renders_the_policy_variant(): void
    {
        Role::findOrCreate('CEO', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('CEO');
        $type = \App\Models\EmailNotificationType::where('key', self::POLICY_TYPE)->sole();
        $proposalType = \App\Models\EmailNotificationType::where('key', 'insurance_proposal_received_client')->sole();
        // «Enviar teste» goes to the row's recipients: a fixed address here (the client's is per send).
        \App\Models\EmailNotificationSetting::whereIn('email_notification_type_id', [$type->id, $proposalType->id])
            ->update(['recipient_type' => 'emails', 'recipient_emails' => json_encode(['admin.teste@example.test'])]);

        $sends = [
            'Enviar teste' => fn ($id) => $this->actingAs($admin)->post(route('admin.email-settings.test', $id)),
            'test to an address' => fn ($id) => $this->actingAs($admin)->post(route('admin.email-settings.test-custom', $id), ['email' => 'admin.teste@example.test']),
        ];
        foreach ($sends as $how => $send) {
            $send($type->id)->assertSessionHas('success');
            $message = $this->lastTestMail();
            $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($message->getHtmlBody()), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $this->assertSame('A tua apólice de seguro — falta um passo', $message->getSubject(), $how);
            $this->assertStringContainsString('Apólice emitida', $text, $how);
            $this->assertMatchesRegularExpression('/A tua apólice de Seguro de Vida \(Nº RV04\/123456\) já está emitida\. Para a gerirmos junto da seguradora, confirma os teus dados e diz-nos como preferes ser contactado\./u', $text, $how);
            $this->assertStringNotContainsString('proposta', $text, $how);
            $this->assertStringNotContainsString('Quando a apólice estiver ativa', $text, $how);

            // The «proposta recebida» row's test email stays as it was.
            $send($proposalType->id)->assertSessionHas('success');
            $message = $this->lastTestMail();
            $this->assertSame('A tua proposta de seguro foi recebida — falta um passo', $message->getSubject(), $how);
            $this->assertStringContainsString('Quando a apólice estiver ativa, avisamos-te.', strip_tags($message->getHtmlBody()), $how);
        }
    }

    /** The last message the array mailer kept (the test sends bypass notifications). */
    private function lastTestMail(): \Symfony\Component\Mime\Email
    {
        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertGreaterThan(0, $messages->count(), 'a test email went out');

        return $messages->last()->getOriginalMessage();
    }

    /** LF-101106 — the resend after issue sends the policy template, from the insurance sender, with the policy number. */
    public function test_reenviar_pedido_after_issue_sends_the_policy_whatsapp_template(): void
    {
        $this->rgpdOn();
        $this->whatsAppOn();
        $this->policyWhatsAppOn();
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $consent = InsuranceRgpdConsent::sole();
        $this->consultant->forceFill(['can_access_insurance' => true])->save();
        $this->makePolicyFor($consent->proposal_id, 'RV04/123456');
        // The faked Meta answers every send with the same id: the submit's row gives it up (ids are unique).
        WhatsAppMessage::query()->update(['wa_message_id' => 'wamid.submit']);

        $this->actingAs($this->consultant)
            ->postJson(route('proposal.insurance-rgpd.resend', ['id' => $consent->proposal_id, 'type' => 'policyholder', 'personId' => $consent->policyholder_id]))
            ->assertOk();

        Http::assertSentCount(2);
        $sent = Http::recorded()->map(fn ($pair) => $pair[0])->last();
        $components = collect($sent['template']['components']);
        $this->assertStringContainsString('/insurance-sender-id/messages', $sent->url());
        $this->assertSame('lf_insurance_policy_issued', $sent['template']['name']);
        $this->assertSame([
            ['type' => 'text', 'text' => 'Diana'],
            ['type' => 'text', 'text' => 'Seguro de Vida Pleno'],
            ['type' => 'text', 'text' => 'Nº RV04/123456'],
        ], $components->firstWhere('type', 'body')['parameters']);
        $this->assertSame([
            'type' => 'button', 'sub_type' => 'url', 'index' => '0',
            'parameters' => [['type' => 'text', 'text' => 'rgpd-seguro/' . $consent->token]],
        ], $components->firstWhere('type', 'button'));

        $row = WhatsAppMessage::latest('id')->first();
        $this->assertSame(self::POLICY_TYPE, $row->type_key);
        $this->assertSame('sent', $row->status);
        // The history keeps the template text exactly as L&F submits it to Meta (the holder email's text).
        $this->assertSame('Olá Diana, a tua apólice de Seguro de Vida Pleno (Nº RV04/123456) já está emitida. Para a gerirmos junto da seguradora, confirma os teus dados e diz-nos como preferes ser contactado.', $row->body);
    }

    /** LF-101106 — until the policy template is approved and routed: no WhatsApp at all (never the proposal one), the email still goes. */
    public function test_while_the_policy_template_is_not_routed_only_the_email_goes(): void
    {
        $this->rgpdOn();
        $this->whatsAppOn(); // «proposta recebida» routed through WhatsApp; the policy row keeps its default «Email»
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $consent = InsuranceRgpdConsent::sole();
        $this->consultant->forceFill(['can_access_insurance' => true])->save();
        $this->makePolicyFor($consent->proposal_id, 'RV04/123456');
        $resend = fn () => $this->actingAs($this->consultant)
            ->postJson(route('proposal.insurance-rgpd.resend', ['id' => $consent->proposal_id, 'type' => 'policyholder', 'personId' => $consent->policyholder_id]))
            ->assertOk();

        $resend();
        Http::assertSentCount(1); // the submit's only
        $this->assertSame(1, WhatsAppMessage::count());
        Notification::assertSentOnDemandTimes(self::POLICY_NOTIFICATION, 1);

        // Routed through WhatsApp but no template mapped: refused before Meta, nothing on the ledger.
        $this->policyWhatsAppOn();
        config(['services.whatsapp.templates.' . self::POLICY_TYPE => null]);
        $resend();
        Http::assertSentCount(1);
        $this->assertSame(1, WhatsAppMessage::count());
        Notification::assertSentOnDemandTimes(self::POLICY_NOTIFICATION, 2);
    }

    /**
     * LF-101106 — the policy row switched off: the resend says the request did not go out, recorded with its own reason.
     * LF-101093: the answer and the row name the type switched off (not «confirme as Configurações»), marked type_off.
     */
    public function test_the_policy_type_switched_off_fails_the_resend_with_its_reason(): void
    {
        $this->rgpdOn();
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => false]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $consent = InsuranceRgpdConsent::sole();
        $this->consultant->forceFill(['can_access_insurance' => true])->save();
        $this->makePolicyFor($consent->proposal_id, 'RV04/123456');
        \App\Models\EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', self::POLICY_TYPE))->update(['is_enabled' => false]);

        $this->actingAs($this->consultant)
            ->postJson(route('proposal.insurance-rgpd.resend', ['id' => $consent->proposal_id, 'type' => 'policyholder', 'personId' => $consent->policyholder_id]))
            ->assertStatus(422)->assertJsonFragment(['message' => 'O pedido não saiu: o tipo de email «Seguros — Apólice Emitida: Falta um Passo (Cliente)» está desligado em Admin → Definições de Email.']);

        $rows = \App\Models\ProposalEmailLog::where('email_type_key', \App\Models\ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)->get()
            ->filter(fn ($r) => ($r->context['attempted_type_key'] ?? null) === self::POLICY_TYPE);
        $this->assertCount(1, $rows);
        $this->assertSame('O tipo de email «Seguros — Apólice Emitida: Falta um Passo (Cliente)» está desligado em Admin → Definições de Email.', $rows->first()->context['error']);
        $this->assertSame(\App\Models\ProposalEmailLog::REASON_TYPE_OFF, $rows->first()->context['reason']);
        $this->assertSame('type_off', $consent->fresh()->state());
    }

    // ---- «Carregar CC» block (§2) -------------------------------------------

    public function test_the_cc_upload_block_announces_the_holder_choice_or_the_contact_email(): void
    {
        $this->rgpdOn();
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload');
        $this->get(route('proposal.insurance-cc-upload'))->assertInertia(fn ($page) => $page
            ->where('rgpdConsent.contact', true)->where('contactPreferencesNotice', false));

        config(['services.insurance_rgpd.consent_enabled' => false]);
        $this->get(route('proposal.insurance-cc-upload'))->assertInertia(fn ($page) => $page
            ->where('rgpdConsent', null)->where('contactPreferencesNotice', true));

        config(['services.insurance_contact_consent.enabled' => false]);
        $this->get(route('proposal.insurance-cc-upload'))->assertInertia(fn ($page) => $page->where('contactPreferencesNotice', false));
    }

    // ---- the holder's RGPD page: «Como prefere ser contactado?» (§4) --------

    public function test_the_holders_rgpd_page_carries_the_contact_section_in_every_state(): void
    {
        $this->rgpdOn();
        $this->startWizard(firstInsured: false, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => false]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $holderToken = InsuranceRgpdConsent::whereNotNull('policyholder_id')->sole()->token;
        $insuredToken = InsuranceRgpdConsent::whereNotNull('insured_person_id')->sole()->token;

        $this->get(route('public.insurance-rgpd.show', ['token' => $holderToken]))->assertOk()->assertInertia(fn ($page) => $page
            ->where('state', 'pending')
            ->where('contact.proposalState', ['cancellable' => true, 'cancelled' => false, 'policy_active' => false])
            ->where('contact.clientAnsweredAt', null)
            ->where('proposalCancelled', false)
            ->where('contact.answers.email', true)
            ->where('contact.answers.whatsapp', false)
            ->where('contact.questions.email', 'Aceita ser contactado(a) por email sobre o seu seguro?')
            ->where('contact.email', fn ($masked) => str_contains((string) $masked, '***')));
        $this->get(route('public.insurance-rgpd.show', ['token' => $insuredToken]))->assertInertia(fn ($page) => $page->where('contact', null));

        // Refused RGPD without a policy (LF-1773 addendum 2): the proposal is
        // cancelled and its data waits for the team's erasure — no section left.
        $this->postRefusal($holderToken)->assertRedirect();
        $this->get(route('public.insurance-rgpd.show', ['token' => $holderToken]))->assertInertia(fn ($page) => $page
            ->where('state', 'rejected')->where('erasurePending', true)->where('contact', null));

        config(['services.insurance_contact_consent.enabled' => false]);
        $this->get(route('public.insurance-rgpd.show', ['token' => $holderToken]))->assertInertia(fn ($page) => $page->where('contact', null));
        $this->post(route('public.insurance-rgpd.contact', ['token' => $holderToken]), ['email' => true, 'whatsapp' => true])->assertNotFound();
    }

    public function test_saving_on_the_rgpd_page_records_client_rows_and_both_no_needs_the_confirmation(): void
    {
        $this->rgpdOn();
        \App\Models\ProposalStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'insurance-cancelled', 'business_sector_id' => 1]);
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => false]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $consent = InsuranceRgpdConsent::sole();
        $holder = Policyholder::sole();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])
            ->post(route('public.insurance-rgpd.contact', ['token' => $consent->token]), ['email' => false, 'whatsapp' => true])
            ->assertRedirect(route('public.insurance-rgpd.show', ['token' => $consent->token]))
            ->assertSessionHas('insurance_rgpd_contact_saved_at');
        $this->assertSame(['email' => false, 'whatsapp' => true], ClientContactConsent::currentFor($holder));
        $this->assertDatabaseHas('client_contact_consents', [
            'consentable_id' => $holder->id, 'channel' => 'email', 'granted' => false, 'source' => 'client_page',
            'consent_text' => 'Aceita ser contactado(a) por email sobre o seu seguro?', 'ip' => '203.0.113.5',
        ]);
        // The RGPD answer is untouched.
        $this->assertTrue($consent->fresh()->isPending());

        $this->postJson(route('public.insurance-rgpd.contact', ['token' => $consent->token]), ['email' => false, 'whatsapp' => false])
            ->assertStatus(422)
            ->assertJsonPath('errors.contact.0', 'Tem de escolher pelo menos uma forma de contacto. Se não escolher nenhuma, a sua proposta de seguro será cancelada.');
        $this->assertFalse(ClientContactConsent::refusedAll($holder));

        // LF-101116: the cancellation without the holder's NIF records nothing.
        $this->postJson(route('public.insurance-rgpd.contact', ['token' => $consent->token]), ['email' => false, 'whatsapp' => false, 'confirm_none' => true])
            ->assertStatus(422)->assertJsonPath('errors.contact_nif.0', \App\Services\Insurance\ContactPreferences::NIF_MESSAGES['formal']['missing']);
        $this->assertFalse(ClientContactConsent::refusedAll($holder));
        $this->post(route('public.insurance-rgpd.contact', ['token' => $consent->token]), ['email' => false, 'whatsapp' => false, 'confirm_none' => true, 'nif' => (string) $holder->taxpayer_number])
            ->assertSessionHas('insurance_rgpd_contact_cancelled', true);
        $this->assertSame('insurance-cancelled', \App\Models\Proposal::find($consent->proposal_id)->status->slug);
        $this->get(route('public.insurance-rgpd.show', ['token' => $consent->token]))->assertInertia(fn ($page) => $page->where('contact.proposalCancelled', true));
        // U8 (19/11): after that confirmation, a cancelled proposal has no contact section.
        $this->get(route('public.insurance-rgpd.show', ['token' => $consent->token]))
            ->assertInertia(fn ($page) => $page->where('proposalCancelled', true)->where('contact', null));
    }

    /** «Aceito» carries the changed contact answers: saved by the same rules, before the RGPD answer. */
    public function test_aceito_also_saves_the_changed_contact_answers(): void
    {
        $this->rgpdOn();
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => false]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $consent = InsuranceRgpdConsent::sole();
        $holder = Policyholder::sole();

        // Both «Não» without the confirmation: refused, and nothing is submitted (no signature either).
        $this->postJson(route('public.insurance-rgpd.accept', ['token' => $consent->token]), ['terms_accepted' => true, 'contact' => ['email' => false, 'whatsapp' => false]])
            ->assertStatus(422)->assertJsonValidationErrors('contact');
        $this->assertTrue($consent->fresh()->isPending());
        $this->assertSame(1, ClientContactConsent::count());

        $this->post(route('public.insurance-rgpd.accept', ['token' => $consent->token]), ['terms_accepted' => true, 'contact' => ['email' => true, 'whatsapp' => true]])
            ->assertRedirect(route('public.insurance-rgpd.show', ['token' => $consent->token]));

        $this->assertTrue($consent->fresh()->isSigned());
        $this->assertSame(['email' => true, 'whatsapp' => true], ClientContactConsent::currentFor($holder));
        $this->assertDatabaseHas('client_contact_consents', ['consentable_id' => $holder->id, 'channel' => 'whatsapp', 'granted' => true, 'source' => 'client_page', 'consent_text' => 'Aceita ser contactado(a) por WhatsApp?']);
    }

    /**
     * LF-101108 × LF-101116 — «Aceito» continued from the both-«Não» warning (the warning sits in the
     * answer form): a missing or wrong NIF records nothing and signs nothing; the right one cancels the
     * proposal, and the consent is not signed on a cancelled proposal.
     */
    public function test_aceito_with_both_no_needs_the_holders_nif_and_never_signs(): void
    {
        $this->rgpdOn();
        \App\Models\ProposalStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'insurance-cancelled', 'business_sector_id' => 1]);
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => false]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $consent = InsuranceRgpdConsent::sole();
        $holder = Policyholder::sole();
        $rows = ClientContactConsent::count();
        $none = ['email' => false, 'whatsapp' => false, 'confirm_none' => true];

        foreach (['missing' => [], 'mismatch' => ['nif' => '999999990']] as $outcome => $nif) {
            $this->postJson(route('public.insurance-rgpd.accept', ['token' => $consent->token]), ['terms_accepted' => true, 'contact' => $none + $nif])
                ->assertStatus(422)->assertJsonPath('errors.contact_nif.0', \App\Services\Insurance\ContactPreferences::NIF_MESSAGES['formal'][$outcome]);
            $this->assertTrue($consent->fresh()->isPending(), "{$outcome}: nothing signed");
            $this->assertSame($rows, ClientContactConsent::count(), "{$outcome}: nothing recorded");
            $this->assertFalse(\App\Services\Insurance\ContactPreferences::isCancelled(\App\Models\Proposal::find($consent->proposal_id)), "{$outcome}: not cancelled");
        }

        $this->post(route('public.insurance-rgpd.accept', ['token' => $consent->token]), ['terms_accepted' => true, 'contact' => $none + ['nif' => (string) $holder->taxpayer_number]])
            ->assertRedirect(route('public.insurance-rgpd.show', ['token' => $consent->token]));
        $this->assertTrue(\App\Services\Insurance\ContactPreferences::isCancelled(\App\Models\Proposal::find($consent->proposal_id)), 'the right NIF cancels the proposal');
        $this->assertFalse($consent->fresh()->isSigned(), 'and signs nothing on the cancelled proposal');
    }

    /**
     * LF-1923 — «Aceito» with the section untouched sends the starting answers:
     * they are recorded as the client's own, and the proposal card stops saying
     * «Sem resposta do cliente».
     */
    public function test_aceito_with_the_starting_contact_answers_records_the_clients_confirmation(): void
    {
        $this->rgpdOn();
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $consent = InsuranceRgpdConsent::sole();
        $holder = Policyholder::sole();
        // The proposal page: shown to who may see insurance proposals, and it lists the sector's statuses by slug.
        $this->consultant->forceFill(['can_access_insurance' => true])->save();
        DB::table('business_sectors')->where('id', 1)->update(['slug' => 'insurances']);
        $card = fn () => $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $consent->proposal_id]));

        $card()->assertInertia(fn ($page) => $page
            ->where('contactConsent.client_answered', false)
            ->where('contactConsent.origin', fn ($origin) => str_starts_with((string) $origin, 'Declarado pelo consultor')));
        $starting = ClientContactConsent::startingAnswersFor($holder);
        $this->assertSame(['email' => true, 'whatsapp' => true], $starting);

        auth()->logout();
        $this->post(route('public.insurance-rgpd.accept', ['token' => $consent->token]), ['terms_accepted' => true, 'contact' => $starting + ['unchanged' => true]])
            ->assertRedirect(route('public.insurance-rgpd.show', ['token' => $consent->token]))
            ->assertSessionHas('insurance_rgpd_contact_saved_at');

        $this->assertTrue($consent->fresh()->isSigned());
        foreach (['email', 'whatsapp'] as $channel) {
            $this->assertDatabaseHas('client_contact_consents', ['consentable_id' => $holder->id, 'channel' => $channel, 'granted' => true, 'source' => ClientContactConsent::SOURCE_CLIENT_PAGE]);
        }
        $card()->assertInertia(fn ($page) => $page
            ->where('contactConsent.client_answered', true)
            ->where('contactConsent.email', true)->where('contactConsent.whatsapp', true)
            ->where('contactConsent.email_by_default', false)
            ->where('contactConsent.origin', fn ($origin) => str_starts_with((string) $origin, 'Confirmado pelo cliente na página · ')));
    }

    /**
     * LF-1923 — a stale page (another tab, the back button) sends the answers it
     * started from: they must not overwrite a newer answer of the client's.
     */
    public function test_an_unchanged_aceito_from_a_stale_page_keeps_the_clients_newer_answer(): void
    {
        [$consent, $holder] = $this->issuedHolderConsent(whatsapp: true);
        // Tab B: the client saves WhatsApp «Não».
        $this->post(route('public.insurance-rgpd.contact', ['token' => $consent->token]), ['email' => true, 'whatsapp' => false])->assertRedirect();
        $this->flushSession();

        // Tab A, opened before, still shows Sim/Sim: «Aceito» untouched.
        $response = $this->post(route('public.insurance-rgpd.accept', ['token' => $consent->token]), ['terms_accepted' => true, 'contact' => ['email' => true, 'whatsapp' => true, 'unchanged' => true]])
            ->assertRedirect(route('public.insurance-rgpd.show', ['token' => $consent->token]));

        $this->assertSame(['email' => true, 'whatsapp' => false], ClientContactConsent::currentFor($holder), 'the client\'s newer «Não» stays in force');
        $this->assertSame(2, $this->clientPageRows($holder), 'only the two rows of tab B');
        $this->assertTrue($consent->fresh()->isSigned(), 'the RGPD answer goes on');
        $response->assertSessionMissing('insurance_rgpd_contact_saved_at');
    }

    /** LF-1923 — the back button after accepting: the refused accept records no contact row either. */
    public function test_an_unchanged_aceito_on_an_already_signed_consent_records_nothing(): void
    {
        [$consent, $holder] = $this->issuedHolderConsent(whatsapp: true);
        $this->post(route('public.insurance-rgpd.accept', ['token' => $consent->token]), ['terms_accepted' => true])->assertRedirect();
        $this->assertTrue($consent->fresh()->isSigned());

        $response = $this->post(route('public.insurance-rgpd.accept', ['token' => $consent->token]), ['terms_accepted' => true, 'contact' => ['email' => true, 'whatsapp' => true, 'unchanged' => true]])
            ->assertRedirect();

        $this->assertSame(0, $this->clientPageRows($holder), 'no contact row from a refused accept');
        $response->assertSessionMissing('insurance_rgpd_contact_saved_at');
    }

    /**
     * LF-1923 (Ricardo, 20/11) — the team «Alterar»ed after the client's answer;
     * the client then accepts untouched: that confirms the team's values as theirs.
     */
    public function test_an_unchanged_aceito_after_the_teams_change_counts_as_the_clients_confirmation(): void
    {
        [$consent, $holder] = $this->issuedHolderConsent(whatsapp: true);
        $this->post(route('public.insurance-rgpd.contact', ['token' => $consent->token]), ['email' => true, 'whatsapp' => false])->assertRedirect();
        $this->consultant->forceFill(['can_access_insurance' => true])->save();
        $this->actingAs($this->consultant)
            ->post(route('proposal.insurance-contact-consent', ['id' => $consent->proposal_id]), ['email' => true, 'whatsapp' => true, 'note' => 'cliente pediu ao telefone'])
            ->assertRedirect();
        $this->assertSame(ClientContactConsent::SOURCE_CONSULTANT_CHANGED, ClientContactConsent::latestRowsFor($holder)['whatsapp']->source);
        auth()->logout();
        $this->flushSession();

        $this->post(route('public.insurance-rgpd.accept', ['token' => $consent->token]), ['terms_accepted' => true, 'contact' => ['email' => true, 'whatsapp' => true, 'unchanged' => true]])
            ->assertRedirect()
            ->assertSessionHas('insurance_rgpd_contact_saved_at');

        $this->assertSame(4, $this->clientPageRows($holder));
        $latest = ClientContactConsent::latestRowsFor($holder);
        $this->assertSame(ClientContactConsent::SOURCE_CLIENT_PAGE, $latest['whatsapp']->source);
        $this->assertTrue($latest['whatsapp']->granted);
    }

    /**
     * LF-101104 — `clientAnsweredAt` (the RGPD page's «Preferências registadas
     * em …») is the date of the client's answer while it is the latest one, in
     * Lisbon time; after a later team «Alterar» it is empty again.
     */
    public function test_client_answered_at_shows_the_clients_latest_answer_and_clears_after_a_team_change(): void
    {
        // Summer time: Lisbon is UTC+1. The app already runs on Lisbon time, so this
        // pins today's shown value (10:30); it does not test the timezone() call.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-07-15 09:30:00', 'UTC'));
        [$consent, $holder] = $this->issuedHolderConsent(whatsapp: true);
        $show = fn () => $this->get(route('public.insurance-rgpd.show', ['token' => $consent->token]));
        $show()->assertInertia(fn ($page) => $page->where('contact.clientAnsweredAt', null));

        $this->post(route('public.insurance-rgpd.contact', ['token' => $consent->token]), ['email' => true, 'whatsapp' => false])->assertRedirect();
        $this->flushSession();
        $show()->assertInertia(fn ($page) => $page->where('contact.clientAnsweredAt', '15/07/2027 10:30'));

        $this->travel(5)->minutes();
        $this->consultant->forceFill(['can_access_insurance' => true])->save();
        $this->actingAs($this->consultant)
            ->post(route('proposal.insurance-contact-consent', ['id' => $consent->proposal_id]), ['email' => true, 'whatsapp' => true, 'note' => 'cliente pediu ao telefone'])
            ->assertRedirect();
        $this->assertSame(ClientContactConsent::SOURCE_CONSULTANT_CHANGED, ClientContactConsent::latestRowsFor($holder)['whatsapp']->source);
        auth()->logout();
        $this->flushSession();

        $show()->assertInertia(fn ($page) => $page
            ->where('contact.clientAnsweredAt', null)
            ->where('contact.answers.email', true)->where('contact.answers.whatsapp', true));
    }

    /** @return array{0: InsuranceRgpdConsent, 1: Policyholder} */
    private function issuedHolderConsent(bool $whatsapp): array
    {
        $this->rgpdOn();
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => $whatsapp]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();

        return [InsuranceRgpdConsent::sole(), Policyholder::sole()];
    }

    private function clientPageRows(Policyholder $holder): int
    {
        return ClientContactConsent::where('consentable_id', $holder->id)->where('source', ClientContactConsent::SOURCE_CLIENT_PAGE)->count();
    }

    public function test_nao_aceito_also_saves_the_changed_contact_answers(): void
    {
        $this->rgpdOn();
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $consent = InsuranceRgpdConsent::sole();
        // With a policy the refusal erases nothing (LF-1773 addendum 2), so the answers stay readable.
        \App\Models\Policy::unguard();
        DB::table('policy_statuses')->insertOrIgnore(['id' => 1, 'name' => 'Ativa', 'slug' => 'active-lf1773w']);
        \App\Models\Policy::create(['proposal_id' => $consent->proposal_id, 'number' => 'LF1773-W', 'user_id' => auth()->id() ?? \App\Models\User::first()->id,
            'start_date' => now()->toDateString(), 'base_api' => 0, 'complementary_api' => 0, 'taxpayer_number' => '100000001', 'insurance_type_id' => 4, 'policy_status_id' => 1]);
        \App\Models\Policy::reguard();

        $this->postRefusal($consent->token, ['contact' => ['email' => false, 'whatsapp' => true]])->assertRedirect();

        $this->assertTrue($consent->fresh()->isRejected());
        $this->assertSame(['email' => false, 'whatsapp' => true], ClientContactConsent::currentFor(Policyholder::sole()));
    }

    /** Review F1: both «Não» sent with «Não aceito» cancel the proposal, and the refusal is still recorded with its erasure requested. */
    public function test_a_refusal_whose_contact_answers_cancel_the_proposal_is_still_recorded(): void
    {
        $this->rgpdOn();
        $cancelled = \App\Models\ProposalStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'insurance-cancelled', 'business_sector_id' => 1]);
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $consent = InsuranceRgpdConsent::sole();

        $this->postRefusal($consent->token, ['contact' => ['email' => false, 'whatsapp' => false, 'confirm_none' => true, 'nif' => (string) Policyholder::sole()->taxpayer_number]])->assertRedirect();

        $this->assertSame($cancelled->id, \App\Models\Proposal::find($consent->proposal_id)->proposal_status_id);
        $this->assertTrue($consent->fresh()->isRejected(), 'the refusal is recorded in the same request');
        $this->assertNotNull(DB::table('insurance_proposals')->where('proposal_id', $consent->proposal_id)->value('rgpd_erasure_requested_at'));
    }

    /** MED-1 (20/11): a wrong NIF with both «Não» writes no contact answer and cancels nothing. */
    public function test_a_refusal_with_a_wrong_nif_saves_no_contact_answers_and_cancels_nothing(): void
    {
        $this->rgpdOn();
        $cancelled = \App\Models\ProposalStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'insurance-cancelled', 'business_sector_id' => 1]);
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $consent = InsuranceRgpdConsent::sole();
        $holder = Policyholder::sole();
        $rows = ClientContactConsent::count();
        $answers = ClientContactConsent::currentFor($holder);
        Notification::fake();

        $this->post(route('public.insurance-rgpd.reject', ['token' => $consent->token]), ['nif' => '999999990', 'contact' => ['email' => false, 'whatsapp' => false, 'confirm_none' => true]])
            ->assertRedirect()->assertSessionHasErrors(['nif' => 'O NIF não confere com o da pessoa deste consentimento.']);

        $this->assertSame($rows, ClientContactConsent::count(), 'no contact answer written');
        $this->assertSame($answers, ClientContactConsent::currentFor($holder));
        $this->assertNotSame($cancelled->id, (int) \App\Models\Proposal::find($consent->proposal_id)->proposal_status_id, 'not cancelled');
        $this->assertFalse($consent->fresh()->isRejected());
        $this->assertNull(DB::table('insurance_proposals')->where('proposal_id', $consent->proposal_id)->value('rgpd_erasure_requested_at'));
        Notification::assertNothingSent();
    }

    /** A cancelled proposal: no one needs to answer — holder and insured pages; «Aceito» does nothing. */
    public function test_a_cancelled_proposal_asks_nobody_to_answer(): void
    {
        $this->rgpdOn();
        $cancelled = \App\Models\ProposalStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'insurance-cancelled', 'business_sector_id' => 1]);
        $this->startWizard(firstInsured: false, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $holderConsent = InsuranceRgpdConsent::whereNotNull('policyholder_id')->sole();
        $insuredConsent = InsuranceRgpdConsent::whereNotNull('insured_person_id')->sole();
        \App\Models\Proposal::whereKey($holderConsent->proposal_id)->update(['proposal_status_id' => $cancelled->id]);

        foreach ([$holderConsent, $insuredConsent] as $consent) {
            $this->get(route('public.insurance-rgpd.show', ['token' => $consent->token]))->assertInertia(fn ($page) => $page->where('proposalCancelled', true));
        }
        $this->post(route('public.insurance-rgpd.accept', ['token' => $insuredConsent->token]), ['terms_accepted' => true])->assertRedirect();
        $this->assertTrue($insuredConsent->fresh()->isPending());

        config(['services.insurance_contact_consent.enabled' => false]);
        $this->get(route('public.insurance-rgpd.show', ['token' => $insuredConsent->token]))->assertInertia(fn ($page) => $page->where('proposalCancelled', false));
    }

    // ---- W5 (19/11): a cancelled proposal still takes a refusal, which requests the erasure ----

    /** Submitted proposal (holder ≠ 1st insured), then cancelled by the holder's both «Não». */
    private function contactCancelledProposal(): array
    {
        $this->rgpdOn();
        \App\Models\ProposalStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'insurance-cancelled', 'business_sector_id' => 1]);
        $this->startWizard(firstInsured: false, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_whatsapp' => true]);
        $this->post(route('proposal.insurance-submit'))->assertRedirect();
        $holder = InsuranceRgpdConsent::whereNotNull('policyholder_id')->sole();
        $insured = InsuranceRgpdConsent::whereNotNull('insured_person_id')->sole();

        return [$holder, $insured];
    }

    private function cancelByContact(InsuranceRgpdConsent $holder): void
    {
        $this->post(route('public.insurance-rgpd.contact', ['token' => $holder->token]), ['email' => false, 'whatsapp' => false, 'confirm_none' => true, 'nif' => (string) Policyholder::find($holder->policyholder_id)->taxpayer_number])->assertRedirect();
        $this->assertTrue(\App\Services\Insurance\ContactPreferences::isCancelled(\App\Models\Proposal::find($holder->proposal_id)), 'premise: cancelled by the contact rule');
    }

    private function assertErasureRequestedOnce(int $proposalId, string $line): void
    {
        $this->assertNotNull(DB::table('insurance_proposals')->where('proposal_id', $proposalId)->value('rgpd_erasure_requested_at'));
        $this->assertDatabaseHas('proposal_status_histories', ['proposal_id' => $proposalId, 'description' => $line]);
        $this->assertSame(1, DB::table('proposal_status_histories')->where('proposal_id', $proposalId)->where('description', 'like', 'Cancelada automaticamente%')->count(), 'not cancelled again');
        \Illuminate\Support\Facades\Notification::assertSentTimes(\App\Notifications\InsuranceRgpdConsentRejectedNotification::class, 1);
    }

    public function test_after_a_contact_cancel_the_holder_can_still_refuse_and_the_erasure_is_requested(): void
    {
        [$holder] = $this->contactCancelledProposal();
        $this->cancelByContact($holder);
        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token])); // the confirmation of the cancelling answer
        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))
            // U8: no contact preferences to set on a cancelled proposal.
            ->assertInertia(fn ($page) => $page->where('state', 'pending')->where('proposalCancelled', true)->where('erased', false)->where('contact', null));

        $this->postRefusal($holder->token)->assertRedirect();

        $this->assertTrue($holder->fresh()->isRejected());
        $this->assertErasureRequestedOnce($holder->proposal_id, 'Tomador recusou o consentimento RGPD');
    }

    public function test_after_a_contact_cancel_an_insured_person_can_still_refuse(): void
    {
        [$holder, $insured] = $this->contactCancelledProposal();
        $this->cancelByContact($holder);

        $this->postRefusal($insured->token)->assertRedirect();

        $this->assertTrue($insured->fresh()->isRejected());
        $this->assertErasureRequestedOnce($holder->proposal_id, '1.ª pessoa segura recusou o consentimento RGPD');
    }

    public function test_a_signed_person_can_withdraw_on_a_cancelled_proposal_and_an_erased_one_takes_nothing(): void
    {
        [$holder, $insured] = $this->contactCancelledProposal();
        $this->post(route('public.insurance-rgpd.accept', ['token' => $insured->token]), ['terms_accepted' => true])->assertRedirect();
        $this->cancelByContact($holder);

        // R2: the signed person is offered the withdrawal (the page shows the withdraw-oriented notice).
        $this->get(route('public.insurance-rgpd.show', ['token' => $insured->token]))
            ->assertInertia(fn ($page) => $page->where('state', 'accepted')->where('proposalCancelled', true)->where('refusalErases', true)->where('erased', false));
        // The NIF check stays.
        $this->post(route('public.insurance-rgpd.withdraw', ['token' => $insured->token]), ['nif' => '000000000'])->assertSessionHasErrors('nif');
        $nif = \App\Models\InsuredPerson::sole()->taxpayer_number;
        $this->post(route('public.insurance-rgpd.withdraw', ['token' => $insured->token]), ['nif' => $nif])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('withdrawn', $insured->fresh()->state());
        $this->assertErasureRequestedOnce($holder->proposal_id, '1.ª pessoa segura retirou o consentimento RGPD');

        // Erased: no action left for the holder's pending link.
        \Spatie\Permission\Models\Role::findOrCreate('CEO', 'web');
        $ceo = \App\Models\User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');
        $this->actingAs($ceo)->postJson(route('proposal.insurance-rgpd.erase', ['id' => $holder->proposal_id]), ['choice' => 'not_sent'])->assertOk();
        auth()->logout();
        $this->postRefusal($holder->token)->assertRedirect();
        $this->assertTrue($holder->fresh()->isPending());
        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))
            ->assertInertia(fn ($page) => $page->where('erased', true)->where('proposalCancelled', true));
    }

    public function test_the_combined_email_says_both_things_and_the_button_label(): void
    {
        $html = view('emails.notifications.insurance-proposal-received-client', ['data' => [
            'first_name' => 'Ana', 'consultant_name' => 'Rui', 'insurance_type' => 'Seguro de Vida', 'proposal_number' => 'Nº 12',
            'with_rgpd' => true, 'consent_url' => 'https://lf.test/publico/rgpd-seguro/abc',
        ], 'relatedModel' => null, 'notifiable' => null])->render();

        $this->assertStringContainsString('Olá, Ana.', $html);
        $this->assertStringContainsString('O teu consultor Rui submeteu a tua proposta de <strong>Seguro de Vida</strong> (Nº 12).', $html);
        $this->assertStringContainsString('confirmares os teus dados e autorizares o seu tratamento, e dizeres-nos como preferes ser contactado (email, WhatsApp ou os dois).', $html);
        $this->assertStringNotContainsString('hoje', $html, '«Reenviar pedido» reuses this email days later');
        $this->assertStringContainsString('Confirmar e autorizar', $html);
        $this->assertStringContainsString('Quando a apólice estiver ativa, avisamos-te.', $html);
        $this->assertStringContainsString('https://lf.test/publico/rgpd-seguro/abc', $html);
    }

    private function rgpdOn(): void
    {
        config(['services.insurance_rgpd.consent_enabled' => true]);
    }

    /** LF-101106 — the policy variant's template mapped and its row routed through WhatsApp. */
    private function policyWhatsAppOn(): void
    {
        config(['services.whatsapp.templates.' . self::POLICY_TYPE => 'lf_insurance_policy_issued']);
        \App\Models\EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', self::POLICY_TYPE))
            ->update(['channel' => 'both']);
    }

    /** WhatsApp on, the type routed through it, Meta faked; the insurance sender is its own id. */
    private function whatsAppOn(): void
    {
        \App\Models\GeneralSetting::updateOrCreate(['key' => 'whatsapp_enabled'], ['value' => 'true', 'type' => 'boolean']);
        config([
            'services.whatsapp.phone_number_id' => 'default-sender-id',
            'services.whatsapp.insurance_phone_number_id' => 'insurance-sender-id',
            'services.whatsapp.token' => 'EAAtest',
            'services.whatsapp.templates.insurance_proposal_received_client' => 'lf_insurance_received',
        ]);
        \App\Models\EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', 'insurance_proposal_received_client'))
            ->update(['channel' => 'both']);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.X']]], 200)]);
    }

    // ---- helpers -----------------------------------------------------------

    private function makePolicyFor(int $proposalId, string $number): void
    {
        DB::table('policy_statuses')->insertOrIgnore(['id' => 1, 'name' => 'Ativa', 'slug' => 'active-lf101106']);
        DB::table('policies')->insert([
            'proposal_id' => $proposalId, 'number' => $number, 'user_id' => $this->consultant->id,
            'start_date' => now()->toDateString(), 'base_api' => 0, 'complementary_api' => 0,
            'taxpayer_number' => '300000002', 'insurance_type_id' => 4, 'policy_status_id' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The rendered email as one line of text (tags dropped, spaces collapsed). */
    private function mailText($notification, $notifiable): string
    {
        $html = (string) $notification->toMail($notifiable)->render();

        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private function person(string $name, string $nif): array
    {
        return [
            'name' => $name,
            'taxpayer_number' => $nif,
            'email' => "titular.{$nif}@example.invalid",
            'phone_number' => '910000000',
            'address' => 'Rua de Teste 1',
            'zip_code' => '1000-001',
            'identity_document_type' => 'cc',
            'citizen_card' => "1{$nif}",
            'citizen_card_expiration' => '2030-01-01',
            'birth_date' => '1980-01-01',
            'place_of_birth' => 'Lisboa',
            'citizenship' => 'Portuguesa',
            'gender' => 1,
            'marital_status' => 'Solteiro',
            'profession' => 'Teste',
        ];
    }

    private function insuredForm(string $name, string $nif): array
    {
        return $this->person($name, $nif) + [
            'resides_in_portugal' => 1,
            'weight' => 70,
            'height' => 170,
            'health_issues' => 'Nenhum',
            'add_new_insured_person' => 0,
        ];
    }

    /**
     * The wizard's session as the earlier steps leave it, stopped before
     * $upTo. $holderConsent goes on the holder's own step.
     */
    private function startWizard(bool $firstInsured, string $upTo, array $holderConsent = []): void
    {
        $holderStep = $firstInsured ? 'proposal.first-insured-person' : 'proposal.policyholder';
        $all = [
            'proposal.business-sector' => ['business_sector' => 1],
            'proposal.insurance-type' => ['insurance' => 4],
            'proposal.policyholder-question' => ['is_first_insured' => $firstInsured],
        ];
        if (! $firstInsured) {
            $all['proposal.policyholder'] = $this->person('Tiago Tomador', '300000001') + ['entity_type' => 'singular'];
        }
        $all['proposal.first-insured-person'] = $this->person('Diana Primeira', '300000002');
        $all['proposal.full-life-insurance-step-1'] = [
            'iban' => 'PT50000000000000000000000',
            'payment_splitting' => 1,
            'start_date' => '2026-11-01',
            'insured_amount' => 50000,
            'selected_coverages' => [],
        ];
        $all[$holderStep] = $holderConsent + $all[$holderStep];

        $order = array_keys($all);
        $cut = array_search($upTo, $order, true);
        $steps = $cut === false ? $all : array_slice($all, 0, $cut, true);

        $this->actingAs($this->consultant)->withSession(['proposal' => [
            'steps' => $steps,
            'current_route' => $upTo,
            'previous_route' => $cut === false ? 'proposal.full-life-insurance-step-1' : ($order[$cut - 1] ?? 'proposal.policyholder-question'),
        ]]);

        if ($cut !== false) {
            $this->get(route($upTo))->assertOk();
        }
    }

    /**
     * MED-1 (20/11): the refusal asks for the NIF of the consent's person, as
     * the withdrawal does. Posts the refusal with that person's NIF.
     */
    private function postRefusal(string $token, array $body = [])
    {
        $consent = \App\Models\InsuranceRgpdConsent::where('token', $token)->first();
        $person = $consent?->policyholder_id
            ? \App\Models\Policyholder::find($consent->policyholder_id)
            : ($consent?->insured_person_id ? \App\Models\InsuredPerson::find($consent->insured_person_id) : null);

        return $this->post(route('public.insurance-rgpd.reject', ['token' => $token]), $body + ['nif' => (string) $person?->taxpayer_number]);
    }
}
