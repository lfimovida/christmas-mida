<?php

namespace Tests\Feature;

use App\Models\InsuranceRgpdConsent;
use App\Models\InsuredPerson;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-101093 — an insurance RGPD request that does not go out for a reason
 * other than an invalid address (the relay refuses it, the template breaks)
 * is a failure the team sees: the staff card reads «not sent» with the
 * relay's reason and offers «Reenviar pedido» (never «Por enviar»), the
 * proposal's creator gets one bell, and the failure reaches the error
 * tracker. A switched-off type reads as such, not as a failure. Internal
 * notices that fail are reported too. Changing a person's email and resending
 * supersedes the pending request: the old link stops working.
 *
 * Real notification channels (no Notification::fake): the mail transport is
 * `array`, and a MessageSending listener refuses the addresses in $failures
 * the way the relay does.
 */
class InsuranceRgpdSendFailureTest extends TestCase
{
    use RefreshDatabase;

    private const BELL = 'App\\Notifications\\InsuranceRgpdRequestFailedNotification';

    private const RELAY = 'Expected response code "250" but got code "550", with message "550 5.1.1 Recipient address rejected: User unknown".';

    // UX review (23/11): what staff read — never the transport's raw text.
    private const SAY_RECIPIENT = 'O servidor de email recusou o endereço do cliente. Confirme o email e reenvie.';

    private const SAY_SERVER = 'O servidor de email não respondeu. Tente reenviar mais tarde; se continuar, avise a equipa técnica.';

    private const SAY_AUTH = 'O servidor de email recusou o envio (autenticação). Avise a equipa técnica.';

    private const SAY_OTHER = 'O email não saiu por um erro técnico. Tente reenviar; se continuar, avise a equipa técnica.';

    private User $consultant;

    /** @var array<string, \Throwable> address => what the relay throws for it */
    private array $failures = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('private');

        foreach (['Consultant', 'CEO', 'CreditManager', 'AdministrativeCoordinator', 'TeamDirector', 'Coordinator', 'NorthCoordinator'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->consultant = User::factory()->create(['can_access_insurance' => true, 'name' => 'Consultora Teste']);
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances']);
        DB::table('proposal_statuses')->insert(['name' => 'Pendente de validação', 'slug' => 'insurance-pending-validation', 'business_sector_id' => 1]);
        DB::table('insurance_types')->insertOrIgnore(['id' => 4, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'vida-pleno-lf101093', 'rv_code' => 'RV04']);
        DB::table('genders')->insertOrIgnore(['id' => 1, 'name' => 'Feminino']);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);
        \App\Models\GeneralSetting::setValue('cc_upload_mandatory', false);

        config([
            'services.insurance_rgpd.consent_enabled' => true,
            'services.insurance_rgpd.person_edit_enabled' => true,
            // The plain RGPD request for everyone (the holder's combined
            // message is InsuranceProposalReceivedTest's).
            'services.insurance_contact_consent.enabled' => false,
        ]);

        Event::listen(MessageSending::class, function (MessageSending $event) {
            foreach ($event->message->getTo() as $address) {
                if ($failure = $this->failures[mb_strtolower($address->getAddress())] ?? null) {
                    throw $failure;
                }
            }
        });
    }

    private function person(string $name, string $nif): array
    {
        return [
            'name' => $name,
            'taxpayer_number' => $nif,
            'email' => "pessoa.{$nif}@example.invalid",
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

    /** Holder ≠ 1st insured: Tiago (holder), Diana (1st insured). */
    private function twoPeople(array $holderExtra = []): Proposal
    {
        $this->submitTwoPeople($holderExtra);

        return Proposal::query()->latest('id')->first() ?? $this->fail('A proposta não foi criada.');
    }

    private function submitTwoPeople(array $holderExtra = [])
    {
        $steps = [
            'proposal.business-sector' => ['business_sector' => 1],
            'proposal.insurance-type' => ['insurance' => 4],
            'proposal.policyholder-question' => ['is_first_insured' => false],
            'proposal.policyholder' => $holderExtra + $this->person('Tiago Tomador', '200000001') + ['entity_type' => 'singular'],
            'proposal.first-insured-person' => $this->person('Diana Primeira', '200000002'),
            'proposal.full-life-insurance-step-1' => [
                'iban' => 'PT50000000000000000000000',
                'payment_splitting' => 1,
                'start_date' => '2026-11-01',
                'insured_amount' => 50000,
                'selected_coverages' => [],
            ],
        ];

        return $this->actingAs($this->consultant)
            ->withSession(['proposal' => [
                'steps' => $steps,
                'cc_documents' => [],
                'current_route' => 'proposal.insurance-cc-upload',
                'previous_route' => 'proposal.full-life-insurance-step-1',
            ]])
            ->post(route('proposal.insurance-submit'));
    }

    private function diana(Proposal $proposal): InsuranceRgpdConsent
    {
        return InsuranceRgpdConsent::where('proposal_id', $proposal->id)->whereNotNull('insured_person_id')->whereNull('superseded_at')->latest('id')->firstOrFail();
    }

    private function failDiana(): void
    {
        $this->failures['pessoa.200000002@example.invalid'] = new \RuntimeException(self::RELAY);
    }

    /** @return \Illuminate\Support\Collection<int, ProposalEmailLog> */
    private function failedRows(Proposal $proposal, string $key = 'insurance_rgpd_consent_request')
    {
        return ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)->get()
            ->filter(fn ($r) => ($r->context['attempted_type_key'] ?? null) === $key)->values();
    }

    private function bells(User $user): int
    {
        return DB::table('notifications')->where('notifiable_id', $user->id)->where('type', self::BELL)->count();
    }

    private function resend(Proposal $proposal, InsuranceRgpdConsent $consent, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->consultant)->postJson(route('proposal.insurance-rgpd.resend', [
            'id' => $proposal->id, 'type' => 'insured_person', 'personId' => $consent->insured_person_id,
        ]));
    }

    private function detail(Proposal $proposal, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))->assertOk();
    }

    public function test_a_relay_failure_reads_failed_with_the_relays_reason_never_por_enviar(): void
    {
        Exceptions::fake();
        $this->failDiana();

        $proposal = $this->twoPeople();
        $diana = $this->diana($proposal);

        $this->assertNull($diana->sent_at);
        $this->assertSame('send_failed', $diana->state(), 'a valid address whose send failed is not «pending»');

        // One log row, with the relay's own reason, attempts 1 — not overwritten by «tipo desligado».
        $rows = $this->failedRows($proposal);
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('550 5.1.1 Recipient address rejected', $rows[0]->context['error']);
        $this->assertSame(1, $rows[0]->context['attempts']);
        $this->assertArrayNotHasKey('reason', $rows[0]->context);

        $this->detail($proposal)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('insuranceRgpd.people.1.state', 'send_failed')
            ->where('insuranceRgpd.people.1.send_failure', self::SAY_RECIPIENT)
            ->where('insuranceRgpd.people.1.can_resend', true)
            ->where('insuranceRgpd.people.0.state', 'sent')
            ->where('insuranceRgpd.people.0.send_failure', null));

        // The coordinator (anonymised) sees the state, never the reason (it may quote the address).
        $coordinator = User::factory()->create(['can_access_insurance' => true]);
        $coordinator->assignRole('Coordinator');
        $this->detail($proposal, $coordinator)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('insuranceRgpd.people.1.state', 'send_failed')
            ->where('insuranceRgpd.people.1.send_failure', null));

        // The error tracker gets it, without personal data.
        Exceptions::assertReported(fn (\RuntimeException $e) => str_contains($e->getMessage(), 'consent '.$diana->id)
            && ! str_contains($e->getMessage(), '@'));
    }

    /** The holder's combined «proposta recebida» message (LF-1773): the same rule, its own type. */
    public function test_a_relay_failure_of_the_holders_message_keeps_the_relays_reason(): void
    {
        config(['services.insurance_contact_consent.enabled' => true]);
        $this->failures['pessoa.200000001@example.invalid'] = new \RuntimeException(self::RELAY);

        $proposal = $this->twoPeople(['contact_consent_whatsapp' => false]);
        $tiago = InsuranceRgpdConsent::where('proposal_id', $proposal->id)->whereNotNull('policyholder_id')->sole();

        $this->assertSame('send_failed', $tiago->state());
        $rows = $this->failedRows($proposal, 'insurance_proposal_received_client');
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('550 5.1.1 Recipient address rejected', $rows[0]->context['error']);
        $this->assertSame(1, $rows[0]->context['attempts']);
        $this->assertSame(1, $this->bells($this->consultant));
        $this->assertSame('sent', $this->diana($proposal)->state());
    }

    public function test_the_creator_gets_one_bell_per_failed_request_and_none_on_success(): void
    {
        $this->failDiana();
        $proposal = $this->twoPeople();
        $diana = $this->diana($proposal);

        // Tiago's request went out: no bell for him; Diana's failed: one.
        $this->assertSame(1, $this->bells($this->consultant));
        $bell = json_decode(DB::table('notifications')->where('type', self::BELL)->value('data'), true);
        $this->assertSame($proposal->id, $bell['data']['proposal_id']);
        $this->assertSame('1.ª pessoa segura', $bell['data']['role']);
        $this->assertSame(self::SAY_RECIPIENT, $bell['data']['reason'], 'the bell says why, in words staff act on');
        $this->assertStringNotContainsString('Diana', json_encode($bell), 'the bell names the role, never the person');

        // A second failure of the same request does not ring again; the answer names the reason.
        $this->resend($proposal, $diana)->assertStatus(422)
            ->assertJsonPath('message', 'O pedido não saiu. Motivo: '.self::SAY_RECIPIENT);
        $this->assertSame(1, $this->bells($this->consultant));
        $this->assertSame(2, $this->failedRows($proposal)[0]->context['attempts']);

        // The relay takes it now: sent, nothing more rung, the failure gone from the card.
        $this->failures = [];
        $this->resend($proposal, $diana)->assertOk();
        $this->assertSame('sent', $this->diana($proposal)->state());
        $this->assertSame(1, $this->bells($this->consultant));
        $this->detail($proposal)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('insuranceRgpd.people.1.state', 'sent')
            ->where('insuranceRgpd.people.1.send_failure', null));
    }

    public function test_a_switched_off_type_reads_not_sent_type_off_not_a_failure(): void
    {
        Exceptions::fake();
        DB::table('email_notification_settings')
            ->whereIn('email_notification_type_id', DB::table('email_notification_types')->where('key', 'insurance_rgpd_consent_request')->pluck('id'))
            ->update(['is_enabled' => false]);

        $proposal = $this->twoPeople();
        $diana = $this->diana($proposal);

        $this->assertSame('type_off', $diana->state());
        $rows = $this->failedRows($proposal)->where('recipient_email', 'pessoa.200000002@example.invalid')->values();
        $this->assertCount(1, $rows);
        $this->assertSame(ProposalEmailLog::REASON_TYPE_OFF, $rows[0]->context['reason']);
        $this->assertSame(1, $rows[0]->context['attempts']);
        $this->assertSame(0, $this->bells($this->consultant), 'a type switched off on purpose rings nobody');
        Exceptions::assertNothingReported();

        $this->detail($proposal)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('insuranceRgpd.people.1.state', 'type_off')
            ->where('insuranceRgpd.people.1.send_failure', null)
            ->where('insuranceRgpd.people.1.can_resend', true));

        $this->resend($proposal, $diana)->assertStatus(422)
            ->assertJsonPath('message', 'O pedido não saiu: o tipo de email «Seguros — Pedido de Consentimento RGPD à Pessoa» está desligado em Admin → Definições de Email.');
    }

    public function test_an_internal_refusal_notice_that_fails_is_reported_and_the_bell_stays(): void
    {
        $proposal = $this->twoPeople();
        $diana = $this->diana($proposal);
        Exceptions::fake();
        $this->failures[mb_strtolower($this->consultant->email)] = new \RuntimeException('550 internal mailbox unavailable');

        $this->post(route('public.insurance-rgpd.reject', ['token' => $diana->token]), ['nif' => '200000002'])->assertRedirect();

        $this->assertNotNull($diana->fresh()->rejected_at);
        $this->assertTrue(DB::table('notifications')->where('notifiable_id', $this->consultant->id)
            ->where('type', \App\Notifications\InsuranceRgpdConsentRejectedNotification::class)->exists(), 'the bell is written before the email');
        Exceptions::assertReported(fn (\RuntimeException $e) => str_contains($e->getMessage(), 'insurance_rgpd_consent_rejected')
            && str_contains($e->getMessage(), 'consent '.$diana->id));
    }

    public function test_a_failed_cc_read_contested_notice_is_reported(): void
    {
        (new \Database\Seeders\EmailNotificationTypesSeeder)->run();
        $proposal = $this->twoPeople();
        $diana = $this->diana($proposal);
        $diana->forceFill(['emission_cc_read_at' => now(), 'emission_cc_read_by' => $this->consultant->id])->save();
        Exceptions::fake();
        $this->failures[mb_strtolower($this->consultant->email)] = new \RuntimeException('550 internal mailbox unavailable');

        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true, 'cc_read_answer' => 'contest'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNotNull($diana->fresh()->emission_cc_read_contested_at);
        Exceptions::assertReported(fn (\RuntimeException $e) => str_contains($e->getMessage(), 'insurance_cc_read_contested')
            && str_contains($e->getMessage(), 'consent '.$diana->id));
    }

    public function test_changing_the_email_and_resending_supersedes_the_old_link(): void
    {
        $proposal = $this->twoPeople();
        $old = $this->diana($proposal);
        $old->forceFill(['emission_cc_read_at' => now()->subHour(), 'emission_cc_read_by' => $this->consultant->id])->save();

        // Same address: the same request (same token) goes again.
        $this->resend($proposal, $old)->assertOk();
        $this->assertSame($old->token, $this->diana($proposal)->token);
        $this->assertNull($old->fresh()->superseded_at);

        InsuredPerson::whereKey($old->insured_person_id)->update(['email' => 'diana.nova@example.invalid']);
        $this->resend($proposal, $old)->assertOk();

        $new = $this->diana($proposal);
        $this->assertNotSame($old->id, $new->id);
        $this->assertNotSame($old->token, $new->token);
        $this->assertSame('diana.nova@example.invalid', $new->client_email);
        $this->assertNotNull($new->sent_at);
        $this->assertNotNull($old->fresh()->superseded_at);
        // The wizard's CC reading is a fact about the person: it follows the request.
        $this->assertNotNull($new->emission_cc_read_at);
        $this->assertSame($this->consultant->id, (int) $new->emission_cc_read_by);
        $this->assertSame(1, InsuranceRgpdConsent::where('proposal_id', $proposal->id)->whereNotNull('insured_person_id')->whereNull('superseded_at')->count());

        // The link sent to the old address is no longer valid; the new one is.
        $this->get(route('public.insurance-rgpd.show', ['token' => $old->token]))->assertNotFound();
        $this->post(route('public.insurance-rgpd.accept', ['token' => $old->token]), ['terms_accepted' => true])->assertNotFound();
        $this->get(route('public.insurance-rgpd.show', ['token' => $new->token]))->assertOk();

        $this->detail($proposal)->assertInertia(fn (AssertableInertia $page) => $page
            ->has('insuranceRgpd.people', 2)
            ->where('insuranceRgpd.people.1.state', 'sent'));
    }

    /** Review #1 — the person signs on the old link while staff change the email and resend. */
    public function test_a_request_answered_between_the_read_and_the_supersede_is_not_superseded(): void
    {
        $proposal = $this->twoPeople();
        $old = $this->diana($proposal);
        InsuredPerson::whereKey($old->insured_person_id)->update(['email' => 'diana.nova@example.invalid']);

        // Right after dispatchForPerson reads the active row (inside its
        // transaction, after the proposal lock), the person's «Aceito» lands.
        $locked = false;
        $signed = false;
        DB::listen(function ($query) use (&$locked, &$signed, $old) {
            if (str_contains($query->sql, 'from `proposals`') && str_contains($query->sql, 'for update')) {
                $locked = true;
            } elseif ($locked && ! $signed && str_contains($query->sql, 'from `insurance_rgpd_consents`')) {
                $signed = true;
                DB::table('insurance_rgpd_consents')->where('id', $old->id)->update(['signed_at' => now()]);
            }
        });

        $response = $this->resend($proposal, $old);

        $this->assertTrue($signed, 'the signature landed mid-dispatch');
        $this->assertNull($old->fresh()->superseded_at, 'a just-given signature is never superseded');
        $this->assertSame('signed', $old->fresh()->state());
        $this->assertSame(1, InsuranceRgpdConsent::where('proposal_id', $proposal->id)->whereNotNull('insured_person_id')->count(), 'no new request to someone who answered');
        $response->assertStatus(422)
            ->assertJsonPath('message', 'Esta pessoa já respondeu ao pedido de consentimento: não é possível reenviar.');
    }

    /** Review #2 — the holder's message breaking before the mailer keeps its own reason. */
    public function test_an_exception_in_the_holders_send_is_recorded_with_its_message(): void
    {
        config(['services.insurance_contact_consent.enabled' => true]);
        // An \Error escapes EmailNotificationService's catch (\Exception), as a template bug would.
        $this->failures['pessoa.200000001@example.invalid'] = new \Error('template variable broke');

        $proposal = $this->twoPeople(['contact_consent_whatsapp' => false]);
        $tiago = InsuranceRgpdConsent::where('proposal_id', $proposal->id)->whereNotNull('policyholder_id')->sole();

        $this->assertSame('send_failed', $tiago->state());
        $this->assertSame('template variable broke', $tiago->sendFailureRow()->context['error'], 'the raw message stays on the log row');
        $this->assertSame(self::SAY_OTHER, $tiago->sendFailureReason());
    }

    /** Review #3 + #4 — a coordinator creator sees the client anonymised: no relay text to them, the assignee is rung. */
    public function test_an_anonymised_creator_gets_no_reason_and_the_assignee_gets_the_bell(): void
    {
        $proposal = $this->twoPeople();
        $diana = $this->diana($proposal);
        $assignee = User::factory()->create(['can_access_insurance' => true]);
        $assignee->assignRole('Consultant');
        $proposal->forceFill(['assigned_id' => $assignee->id])->save();
        $this->consultant->syncRoles(['Coordinator']);
        $this->failDiana();

        $this->resend($proposal, $diana)->assertStatus(422)
            ->assertJsonPath('message', 'O pedido não saiu. Peça a quem acompanha a proposta para confirmar o motivo.');

        $this->assertSame(0, $this->bells($this->consultant), 'the anonymised creator cannot see the reason nor resend');
        $this->assertSame(1, $this->bells($assignee));
        // The assignee's own resend answer carries the reason.
        $this->resend($proposal, $diana, $assignee)->assertStatus(422)
            ->assertJsonPath('message', 'O pedido não saiu. Motivo: '.self::SAY_RECIPIENT);
    }

    public function test_a_creator_who_cannot_open_the_proposal_is_not_rung(): void
    {
        $proposal = $this->twoPeople();
        $diana = $this->diana($proposal);
        $this->consultant->syncRoles(['NorthCoordinator']);
        $this->failDiana();
        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');

        $this->resend($proposal, $diana, $ceo)->assertStatus(422);

        $this->assertSame(0, $this->bells($this->consultant), 'the bell link would 404 for them');
        $this->assertSame(0, DB::table('notifications')->where('type', self::BELL)->count(), 'no assignee: nobody');
    }

    public function test_without_a_creator_the_assignee_is_rung(): void
    {
        $proposal = $this->twoPeople();
        $diana = $this->diana($proposal);
        $assignee = User::factory()->create(['can_access_insurance' => true]);
        $assignee->assignRole('Consultant');
        $proposal->forceFill(['assigned_id' => $assignee->id, 'creator_id' => null])->save();
        $this->failDiana();

        $this->resend($proposal, $diana, $assignee)->assertStatus(422);

        $this->assertSame(1, $this->bells($assignee));
    }

    public static function transportFailures(): array
    {
        $te = fn (string $m, int $code = 0) => new \Symfony\Component\Mailer\Exception\TransportException($m, $code);

        return [
            'server unreachable' => [fn () => $te('Connection could not be established with host "127.0.0.1:1": stream_socket_client(): Unable to connect to 127.0.0.1:1 (Connection refused)'), self::SAY_SERVER],
            'timeout' => [fn () => $te('Connection to "mail.example.invalid:587" timed out.'), self::SAY_SERVER],
            'circuit breaker open' => [fn () => new \App\Mail\Transport\MailServerUnavailable(now()->addMinute()->toIso8601String()), self::SAY_SERVER],
            'breaker on refused credentials' => [fn () => new \App\Mail\Transport\MailServerUnavailable(null, \App\Support\MailCircuitBreaker::REASON_AUTH), self::SAY_AUTH],
            'authentication refused' => [fn () => $te('Failed to authenticate on SMTP server with username "x" using the following authenticators: "LOGIN". Authenticator "LOGIN" returned "Expected response code "235" but got code "535", with message "535 5.7.8 Error: authentication failed".".', 535), self::SAY_AUTH],
            'recipient refused' => [fn () => new \RuntimeException(self::RELAY), self::SAY_RECIPIENT],
            'sender refused' => [fn () => new \RuntimeException('Expected response code "250" but got code "550", with message "550 Verification failed for <gc@example.invalid> 550 Sender verify failed".'), self::SAY_OTHER],
        ];
    }

    /** UX review #1 — the card, the resend answer and the bell read one pt-PT sentence; the raw text stays on the log row. */
    #[\PHPUnit\Framework\Attributes\DataProvider('transportFailures')]
    public function test_staff_read_a_plain_reason_for_each_kind_of_transport_failure(\Closure $failure, string $sentence): void
    {
        $this->failures['pessoa.200000002@example.invalid'] = $failure();

        $proposal = $this->twoPeople();
        $diana = $this->diana($proposal);

        $this->assertSame($sentence, $diana->sendFailureReason());
        $this->assertSame($this->failures['pessoa.200000002@example.invalid']->getMessage(), $diana->sendFailureRow()->context['error']);
        $this->resend($proposal, $diana)->assertStatus(422)->assertJsonPath('message', 'O pedido não saiu. Motivo: '.$sentence);
    }

    /** UX review #2 — the submit does not say only «sucesso» when a request did not go out. */
    public function test_the_submit_warns_when_an_rgpd_request_did_not_go_out(): void
    {
        $this->failDiana();

        $this->submitTwoPeople()->assertSessionHas('warning', 'O pedido de consentimento RGPD NÃO foi enviado (1.ª pessoa segura). Abra a proposta para ver o motivo e reenviar.');
    }

    public function test_the_submit_warns_for_every_request_switched_off(): void
    {
        DB::table('email_notification_settings')
            ->whereIn('email_notification_type_id', DB::table('email_notification_types')->where('key', 'insurance_rgpd_consent_request')->pluck('id'))
            ->update(['is_enabled' => false]);

        $this->submitTwoPeople()->assertSessionHas('warning', 'Os pedidos de consentimento RGPD NÃO foram enviados (Tomador, 1.ª pessoa segura). Abra a proposta para ver o motivo e reenviar.');
    }

    public function test_the_submit_does_not_warn_when_every_request_went_out(): void
    {
        $this->submitTwoPeople()->assertSessionMissing('warning');
    }
}
