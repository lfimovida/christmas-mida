<?php

namespace Tests\Feature;

use App\Models\ClientContactConsent;
use App\Models\InsuranceRgpdConsent;
use App\Models\InsuredPerson;
use App\Models\MidaConversation;
use App\Models\Policyholder;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\InsuranceRgpdConsentRejectedNotification;
use App\Services\Insurance\InsuranceRgpdErasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1773 addendum 2 (Ricardo, 19/11/2026) — a refusal or withdrawal of the
 * insurance RGPD consent, on a proposal without a policy, cancels it and
 * erases its personal data (the insurance mirror of credit's withdrawal);
 * with a policy, today's behaviour. Synthetic data; no email leaves.
 */
class InsuranceRgpdErasureTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    private int $cancelledStatusId;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('private');
        Storage::fake('public');
        Notification::fake();

        foreach (['Consultant', 'CEO', 'CreditManager', 'AdministrativeCoordinator', 'TeamDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->consultant = User::factory()->create(['can_access_insurance' => true, 'name' => 'Rui Consultor']);
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances']);
        DB::table('proposal_statuses')->insert(['name' => 'Pendente de validação', 'slug' => 'insurance-pending-validation', 'business_sector_id' => 1]);
        $this->cancelledStatusId = (int) ProposalStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'insurance-cancelled', 'business_sector_id' => 1])->id;
        DB::table('insurance_types')->insertOrIgnore(['id' => 4, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'vida-pleno-lf1773', 'rv_code' => 'RV04']);
        DB::table('genders')->insertOrIgnore(['id' => 1, 'name' => 'Feminino']);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);
        \App\Models\GeneralSetting::setValue('cc_upload_mandatory', false);

        config([
            'services.insurance_rgpd.consent_enabled' => true,
            'services.insurance_rgpd.person_edit_enabled' => true,
            'services.insurance_contact_consent.enabled' => false,
        ]);
    }

    private function person(string $name, string $nif): array
    {
        return [
            'name' => $name, 'taxpayer_number' => $nif, 'email' => "pessoa.{$nif}@example.invalid",
            'phone_number' => '910000'.substr($nif, -3), 'address' => 'Rua de Teste 1', 'zip_code' => '1000-001',
            'identity_document_type' => 'cc', 'citizen_card' => "1{$nif}", 'citizen_card_expiration' => '2030-01-01',
            'birth_date' => '1980-01-01', 'place_of_birth' => 'Lisboa', 'citizenship' => 'Portuguesa', 'gender' => 1,
            'marital_status' => 'Solteiro', 'profession' => 'Teste',
        ];
    }

    /** Holder ≠ 1st insured, two insured people. */
    private function threePeople(): Proposal
    {
        $this->actingAs($this->consultant)
            ->withSession(['proposal' => [
                'steps' => [
                    'proposal.business-sector' => ['business_sector' => 1],
                    'proposal.insurance-type' => ['insurance' => 4],
                    'proposal.policyholder-question' => ['is_first_insured' => false],
                    'proposal.policyholder' => $this->person('Tiago Tomador', '200000001') + ['entity_type' => 'singular'],
                    'proposal.first-insured-person' => $this->person('Diana Primeira', '200000002'),
                    'proposal.second-insured-person' => $this->person('Eduardo Segundo', '200000003'),
                    'proposal.full-life-insurance-step-1' => [
                        'iban' => 'PT50000000000000000000000', 'payment_splitting' => 1, 'start_date' => '2026-11-01',
                        'insured_amount' => 50000, 'selected_coverages' => [],
                    ],
                ],
                'cc_documents' => [],
                'current_route' => 'proposal.insurance-cc-upload',
                'previous_route' => 'proposal.full-life-insurance-step-1',
            ]])
            ->post(route('proposal.insurance-submit'));
        auth()->logout();

        return Proposal::query()->latest('id')->firstOrFail();
    }

    /** The team's confirmation on the card (A, 19/11): the erasure runs on this click. */
    private function erase(Proposal $proposal, string $choice = 'not_sent', ?User $as = null)
    {
        $response = $this->actingAs($as ?? $this->consultant)->postJson(route('proposal.insurance-rgpd.erase', ['id' => $proposal->id]), ['choice' => $choice]);
        auth()->logout();

        return $response;
    }

    private function consentOf(Proposal $proposal, string $name): InsuranceRgpdConsent
    {
        return InsuranceRgpdConsent::where('proposal_id', $proposal->id)->where('client_name', $name)->firstOrFail();
    }

    private function sign(InsuranceRgpdConsent $consent): void
    {
        $this->post(route('public.insurance-rgpd.accept', ['token' => $consent->token]), ['terms_accepted' => true])->assertRedirect();
    }

    /** A CC image on the private disk with its `documents` row; returns the row id. */
    private function document(Proposal $proposal, string $path): int
    {
        Storage::disk('private')->put($path, 'encrypted-cc-bytes');

        return (int) DB::table('documents')->insertGetId([
            'name' => 'CC Tiago Tomador.jpg', 'path' => $path, 'size' => 10, 'proposal_id' => $proposal->id,
            'policyholder_id' => Policyholder::firstOrFail()->id, 'document_type' => 'cc', 'is_sensitive' => true,
            'encrypted' => true, 'review_note' => 'CC do Tiago caducado', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** What a proposal holds beyond the wizard: free text, edits, contact answers, a lead, the email log, a bell. */
    private function seedRecords(Proposal $proposal): array
    {
        $holder = Policyholder::firstOrFail();
        DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->update(['notes' => 'O Tiago prefere manhãs']);
        DB::table('proposals')->where('id', $proposal->id)->update(['process_notes' => 'Tiago Tomador, NIF 200000001']);
        DB::table('insurance_person_edits')->insert(['proposal_id' => $proposal->id, 'person_type' => 'policyholder', 'person_id' => $holder->id, 'user_id' => $this->consultant->id, 'field' => 'name', 'old_value' => 'Tiago Tomadr', 'new_value' => 'Tiago Tomador', 'source' => 'manual', 'reason' => 'gralha no nome do Tiago', 'created_at' => now()]);
        ClientContactConsent::record($holder, [ClientContactConsent::CHANNEL_WHATSAPP => true], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::CONSULTANT_QUESTIONS, $this->consultant, '10.0.0.1', 'UA');
        DB::table('proposal_status_histories')->insert([
            ['proposal_id' => $proposal->id, 'proposal_status_id' => $proposal->proposal_status_id, 'user_id' => $this->consultant->id, 'description' => 'Falta o IRS do Tiago Tomador', 'created_at' => now(), 'updated_at' => now()],
            ['proposal_id' => $proposal->id, 'proposal_status_id' => $proposal->proposal_status_id, 'user_id' => $this->consultant->id, 'description' => 'Pedido de consentimento RGPD reenviado: Tomador', 'created_at' => now(), 'updated_at' => now()],
            // LF-100389: the first request of a person reads «enviado».
            ['proposal_id' => $proposal->id, 'proposal_status_id' => $proposal->proposal_status_id, 'user_id' => $this->consultant->id, 'description' => 'Pedido de consentimento RGPD enviado: 2.ª pessoa segura', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $leadId = DB::table('leads')->insertGetId(['name' => 'Tiago Tomador', 'email' => 'pessoa.200000001@example.invalid', 'phone' => '910000001', 'notes' => 'quer vida', 'source' => 'manual', 'interest' => 'seguro', 'status' => 'novo', 'proposal_id' => $proposal->id, 'created_at' => now(), 'updated_at' => now()]);
        $clientLog = DB::table('proposal_email_logs')->insertGetId(['proposal_id' => $proposal->id, 'email_type_key' => 'insurance_rgpd_consent_request', 'recipient_email' => 'pessoa.200000001@example.invalid', 'recipient_name' => 'Tiago Tomador', 'subject' => 'Consentimento — Tiago Tomador', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $staffLog = DB::table('proposal_email_logs')->insertGetId(['proposal_id' => $proposal->id, 'email_type_key' => 'insurance_proposal_submitted', 'recipient_email' => 'equipa@lf.test', 'recipient_name' => 'Equipa', 'subject' => 'Nova proposta de Tiago Tomador', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('notifications')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'x', 'notifiable_type' => User::class, 'notifiable_id' => $this->consultant->id, 'data' => json_encode(['related_model_type' => Proposal::class, 'related_model_id' => $proposal->id, 'client_name' => 'Tiago Tomador']), 'created_at' => now(), 'updated_at' => now()]);

        return compact('leadId', 'clientLog', 'staffLog');
    }

    public function test_the_holders_refusal_cancels_the_proposal_and_erases_its_data_keeping_the_accountability_rows(): void
    {
        $proposal = $this->threePeople();
        $docId = $this->document($proposal, 'documents/cc/front-tiago.jpg');
        $seeded = $this->seedRecords($proposal);
        $holder = $this->consentOf($proposal, 'Tiago Tomador');
        $this->assertTrue(Storage::disk('private')->exists('documents/cc/front-tiago.jpg'), 'premise: the file is on disk');

        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('refusalErases', true)->where('erased', false));

        $this->postRefusal($holder->token)->assertRedirect();

        // A (19/11): cancelled at once, the data kept until the team confirms on the card.
        $this->assertNotNull(DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('rgpd_erasure_requested_at'));
        $this->assertTrue(Storage::disk('private')->exists('documents/cc/front-tiago.jpg'));
        $this->assertSame('Tiago Tomador', Policyholder::firstOrFail()->name);
        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'rejected')->where('erasurePending', true)->where('erased', false)->where('refusalErases', false));
        $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('insuranceRgpd.erasure', ['role' => 'Tomador', 'withdrawn' => false, 'date' => now()->timezone('Europe/Lisbon')->format('d/m/Y'), 'can_confirm' => true]));
        auth()->logout();

        $this->erase($proposal, 'insurer_withdrew')->assertOk()->assertJsonPath('message', 'Dados apagados.');
        $this->assertDatabaseHas('proposal_status_histories', ['proposal_id' => $proposal->id, 'user_id' => $this->consultant->id, 'description' => 'Dados apagados (RGPD): A Real Vida retirou a proposta — confirmado por Consultor']);

        // Cancelled by the system actor, with the role (never the name).
        $this->assertSame($this->cancelledStatusId, (int) $proposal->fresh()->proposal_status_id);
        $this->assertDatabaseHas('proposal_status_histories', ['proposal_id' => $proposal->id, 'user_id' => null, 'proposal_status_id' => $this->cancelledStatusId, 'description' => 'Cancelada automaticamente: Tomador recusou o consentimento RGPD']);

        // The file is gone from the disk; its row stays, blanked, with the purged date.
        $this->assertFalse(Storage::disk('private')->exists('documents/cc/front-tiago.jpg'));
        $doc = DB::table('documents')->find($docId);
        $this->assertSame('Removido', $doc->name);
        $this->assertNull($doc->path);
        $this->assertNull($doc->review_note);
        $this->assertNotNull($doc->purged_at);

        // Every person: rows kept, identity gone.
        foreach (Policyholder::all()->concat(InsuredPerson::all()) as $person) {
            $this->assertSame('Removido', $person->name);
            $this->assertSame('removido@removido.local', $person->email);
            $this->assertSame('', $person->taxpayer_number);
            $this->assertSame('', $person->address);
            $this->assertEmpty($person->citizen_card);
            $this->assertEmpty($person->birth_date);
        }
        $this->assertSame(3, Policyholder::count() + InsuredPerson::count());
        $this->assertNull(DB::table('policyholders')->value('contact_preferences_token'));

        // Consent rows: the proof stays (dates, IP, token), the identity goes.
        foreach (InsuranceRgpdConsent::where('proposal_id', $proposal->id)->get() as $consent) {
            $this->assertSame('Removido', $consent->client_name);
            $this->assertSame('Removido', $consent->client_email);
            $this->assertNotNull($consent->token);
        }
        $holder->refresh();
        $this->assertNotNull($holder->rejected_at);
        $this->assertNotNull($holder->rejected_ip);
        $this->assertNull($holder->rejected_user_agent);

        // Free text, IBAN, corrections, contact answers.
        $this->assertSame('', DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('iban'));
        $this->assertSame('Removido', DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('notes'));
        $this->assertSame('Removido', DB::table('proposals')->where('id', $proposal->id)->value('process_notes'));
        $edit = DB::table('insurance_person_edits')->where('proposal_id', $proposal->id)->first();
        $this->assertSame(['Removido', 'Removido', 'Removido', 'name'], [$edit->old_value, $edit->new_value, $edit->reason, $edit->field]);
        $this->assertSame(0, ClientContactConsent::count());

        // History: what the team typed goes; the platform's lines stay.
        $lines = DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->pluck('description');
        $this->assertNotContains('Falta o IRS do Tiago Tomador', $lines);
        $this->assertContains(InsuranceRgpdErasure::PURGED_HISTORY_NOTE, $lines);
        $this->assertContains('Pedido de consentimento RGPD reenviado: Tomador', $lines);
        $this->assertContains('Pedido de consentimento RGPD enviado: 2.ª pessoa segura', $lines);
        $this->assertContains('Submetida para validação', $lines);

        // Lead, email log (client row loses the recipient, staff row keeps it), bell.
        $lead = DB::table('leads')->find($seeded['leadId']);
        $this->assertSame(['Removido', null, null], [$lead->name, $lead->email, $lead->phone]);
        $client = DB::table('proposal_email_logs')->find($seeded['clientLog']);
        $this->assertSame(['Removido', 'Removido', 'Removido'], [$client->recipient_email, $client->recipient_name, $client->subject]);
        $staff = DB::table('proposal_email_logs')->find($seeded['staffLog']);
        $this->assertSame(['equipa@lf.test', 'Removido'], [$staff->recipient_email, $staff->subject]);
        $this->assertFalse(DB::table('notifications')->where('data', 'like', '%Tiago Tomador%')->exists());

        // Nothing with a name is left anywhere on this proposal.
        foreach (['Tiago Tomador', 'Diana Primeira', 'Eduardo Segundo', '200000001'] as $needle) {
            foreach (['policyholders', 'insured_people', 'insurance_rgpd_consents', 'insurance_person_edits', 'proposal_status_histories', 'proposal_email_logs', 'documents', 'leads'] as $table) {
                $rows = json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE);
                $this->assertStringNotContainsString($needle, $rows, "$needle in $table");
            }
        }

        // The team is told at the refusal — by role, with the cancellation and what to confirm on the card.
        Notification::assertSentTo($this->consultant, InsuranceRgpdConsentRejectedNotification::class, function ($notification) use ($proposal) {
            $this->assertSame('Seguros: Tomador recusou o consentimento RGPD — Proposta '.($proposal->number ?: 'Nº '.$proposal->id), $notification->logSubject());
            $html = view('emails.notifications.insurance-rgpd-consent-rejected', ['data' => $notification->logData(), 'relatedModel' => null, 'notifiable' => null])->render();
            $this->assertStringContainsString('A proposta foi cancelada automaticamente.', $html);
            $this->assertStringContainsString('Os dados ficam guardados até confirmarem no cartão da proposta se já foi enviada à Real Vida. Se foi, peçam a anulação à seguradora antes de confirmar.', $html);
            $this->assertStringNotContainsString('nada foi apagado', $html);
            // LF-100389 (tabs): the link opens «Pessoas e RGPD».
            $this->assertSame(route('proposal.review-insurance-specific', ['id' => $proposal->id, 'tab' => 'pessoas']), $notification->logData()['detail_url']);

            return true;
        });

        // The person's page: answer recorded, data erased, no data travels.
        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'rejected')->where('erased', true)
                ->where('refusalErases', false)->where('data', null)->where('clientName', null)->where('proposalCancelled', false));
    }

    /**
     * LF-100389 phase 2 (review fix 4): the proposal's Comunicações meetings and
     * the client's recording consent are reached too — the link and the browser
     * go, the consent's dates and IP stay as the proof (as the RGPD consents).
     */
    public function test_the_erasure_reaches_the_proposals_meetings_and_recording_consent(): void
    {
        $proposal = $this->threePeople();
        $meeting = \App\Models\TeamMeeting::create(['team' => 'seguros', 'subject_type' => 'proposal', 'subject_id' => $proposal->id, 'platform' => 'meet',
            'join_url' => 'https://meet.google.com/tiago-tomador', 'starts_at' => now()->addDay(), 'with_mida' => true,
            'created_by' => $this->consultant->id, 'invite_email' => 'pessoa.200000001@example.invalid']);
        $consent = \App\Models\TeamRecordingConsent::create(['subject_type' => 'proposal', 'subject_id' => $proposal->id, 'token' => str_repeat('t', 64)]);
        $consent->forceFill(['requested_at' => now(), 'accepted_at' => now(), 'accepted_ip' => '10.0.0.9', 'accepted_user_agent' => 'Firefox do Tiago'])->save();

        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();
        $this->erase($proposal)->assertOk();

        $meeting = $meeting->fresh();
        $this->assertNotNull($meeting, 'the meeting row stays (that it existed, when)');
        $this->assertStringNotContainsString('tiago', strtolower((string) $meeting->join_url));
        $this->assertNull($meeting->invite_email);
        $consent = $consent->fresh();
        $this->assertNull($consent->accepted_user_agent);
        $this->assertSame('10.0.0.9', $consent->accepted_ip, 'the proof of the consent stays');
        $this->assertNotNull($consent->accepted_at);
    }

    /**
     * LF-100389 (R2): what the RGPD block needs from THIS viewer, counted on
     * the server from the same rule as its buttons: a request still to send
     * counts only with «Enviar/Reenviar»; an erasure only for who confirms it.
     */
    public function test_the_pending_actions_count_only_what_this_viewer_can_do(): void
    {
        $proposal = $this->threePeople();
        // One request that never went out («Por enviar»).
        $second = InsuranceRgpdConsent::where('proposal_id', $proposal->id)->where('client_name', 'Eduardo Segundo')->firstOrFail();
        $second->forceFill(['sent_at' => null])->save();
        $actions = fn (User $u) => $this->actingAs($u)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertOk()->viewData('page')['props']['insuranceRgpd']['pending_actions'];

        $this->assertSame(['unsent' => 1, 'erasure' => false, 'erasure_to_confirm' => false, 'count' => 1], $actions($this->consultant));
        auth()->logout();

        // The holder refuses: the erasure waits; nobody may resend any more, so the «Por enviar» stops counting.
        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();
        $this->assertSame(['unsent' => 0, 'erasure' => true, 'erasure_to_confirm' => true, 'count' => 1], $actions($this->consultant));
        // The Financial Director sees the block but confirms nothing: informed, no count.
        // As on every real install: the page's role rules name these.
        foreach (['JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'FinancialDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $reader = User::factory()->create(['can_access_insurance' => true]);
        $reader->assignRole('FinancialDirector');
        $this->assertSame(['unsent' => 0, 'erasure' => true, 'erasure_to_confirm' => false, 'count' => 0], $actions($reader));
    }

    public function test_an_insured_persons_refusal_also_cancels_and_erases_and_the_others_links_show_the_cancelled_proposal(): void
    {
        $proposal = $this->threePeople();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $this->sign($diana);
        $holder = $this->consentOf($proposal, 'Tiago Tomador');
        $eduardo = $this->consentOf($proposal, 'Eduardo Segundo');

        $this->postRefusal($eduardo->token)->assertRedirect();
        // While the erasure waits, the other links already show the cancelled proposal.
        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'pending')->where('proposalCancelled', true)->where('erased', false));
        $this->erase($proposal)->assertOk();

        $this->assertSame($this->cancelledStatusId, (int) $proposal->fresh()->proposal_status_id);
        $this->assertDatabaseHas('proposal_status_histories', ['proposal_id' => $proposal->id, 'description' => 'Cancelada automaticamente: 2.ª pessoa segura recusou o consentimento RGPD']);
        $this->assertSame(0, Policyholder::where('name', 'Tiago Tomador')->count() + InsuredPerson::where('name', '!=', 'Removido')->count());

        // A pending person: nothing to answer; «Aceito» records nothing.
        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'pending')->where('proposalCancelled', true)->where('erased', true)->where('data', null));
        $this->post(route('public.insurance-rgpd.accept', ['token' => $holder->token]), ['terms_accepted' => true])->assertRedirect();
        $this->assertNull($holder->fresh()->signed_at);

        // A signed person: the cancelled proposal, no withdraw form, and a withdrawal posts nothing.
        $this->get(route('public.insurance-rgpd.show', ['token' => $diana->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'accepted')->where('proposalCancelled', true)->where('erased', true));
        $this->post(route('public.insurance-rgpd.withdraw', ['token' => $diana->token]), ['nif' => '200000002'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($diana->fresh()->rejected_at);
        // Only Eduardo's refusal told the team.
        $this->assertCount(1, Notification::sent($this->consultant, InsuranceRgpdConsentRejectedNotification::class));
    }

    public function test_a_withdrawal_after_signing_cancels_and_erases_and_a_second_click_does_not_notify_again(): void
    {
        $proposal = $this->threePeople();
        $holder = $this->consentOf($proposal, 'Tiago Tomador');
        $this->sign($holder);

        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'accepted')->where('refusalErases', true));
        $this->post(route('public.insurance-rgpd.withdraw', ['token' => $holder->token]), ['nif' => '200000001'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('withdrawn', $holder->fresh()->state());
        $this->assertSame($this->cancelledStatusId, (int) $proposal->fresh()->proposal_status_id);
        $this->assertDatabaseHas('proposal_status_histories', ['proposal_id' => $proposal->id, 'description' => 'Cancelada automaticamente: Tomador retirou o consentimento RGPD']);
        $this->assertSame('Tiago Tomador', Policyholder::firstOrFail()->name, 'kept until the team confirms');
        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'withdrawn')->where('erasurePending', true));
        $this->erase($proposal)->assertOk();
        $this->assertSame('Removido', Policyholder::firstOrFail()->name);
        $sent = Notification::sent($this->consultant, InsuranceRgpdConsentRejectedNotification::class)->count();

        // Again (the NIF is gone): no error, no second notice, no second cancellation line.
        $this->post(route('public.insurance-rgpd.withdraw', ['token' => $holder->token]), ['nif' => '200000001'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($sent, Notification::sent($this->consultant, InsuranceRgpdConsentRejectedNotification::class)->count());
        $this->assertSame(1, DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->where('description', 'like', 'Cancelada automaticamente:%')->count());
        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'withdrawn')->where('erased', true)->where('data', null));
    }

    public function test_the_erasure_runs_once_on_a_double_click_or_while_another_user_holds_it(): void
    {
        $proposal = $this->threePeople();
        $holder = $this->consentOf($proposal, 'Tiago Tomador');
        $this->postRefusal($holder->token)->assertRedirect();
        $count = Notification::sent($this->consultant, InsuranceRgpdConsentRejectedNotification::class)->count();
        // A second refusal click: nothing new, nothing erased.
        $this->postRefusal($holder->token)->assertRedirect();
        $this->assertSame($count, Notification::sent($this->consultant, InsuranceRgpdConsentRejectedNotification::class)->count());
        $this->assertSame('Tiago Tomador', Policyholder::firstOrFail()->name);

        // Another user is erasing right now (the lock is held): this click waits its turn and erases nothing.
        $lock = \Illuminate\Support\Facades\Cache::lock('insurance-rgpd-erasure:'.$proposal->id, 300);
        $this->assertTrue($lock->get());
        $this->erase($proposal)->assertStatus(409);
        $this->assertSame('Tiago Tomador', Policyholder::firstOrFail()->name);
        $lock->release();

        $this->erase($proposal)->assertOk()->assertJsonPath('message', 'Dados apagados.');
        $this->erase($proposal, 'insurer_withdrew')->assertOk()->assertJsonPath('message', 'Os dados desta proposta já foram apagados.');
        $this->assertSame(1, DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->where('description', 'like', 'Dados apagados (RGPD):%')->count());
        $this->assertSame(1, DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->where('description', 'like', 'Cancelada automaticamente:%')->count());
    }

    public function test_only_who_manages_the_proposal_can_confirm_the_erasure(): void
    {
        $proposal = $this->threePeople();
        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();

        $other = User::factory()->create(['can_access_insurance' => true]);
        $other->assignRole('Consultant');
        Role::findOrCreate('Coordinator', 'web');
        $coordinator = User::factory()->create(['can_access_insurance' => true]);
        $coordinator->assignRole('Coordinator');
        // Another consultant (not the creator) and the National Coordinator: 403.
        $this->erase($proposal, 'not_sent', $other)->assertForbidden();
        $this->erase($proposal, 'not_sent', $coordinator)->assertForbidden();
        $this->assertSame('Tiago Tomador', Policyholder::firstOrFail()->name);
        $this->erase($proposal, 'invalid')->assertStatus(422);

        // The National Coordinator sees the block by role and no buttons.
        $this->actingAs($coordinator)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('insuranceRgpd.erasure.role', 'Tomador')->where('insuranceRgpd.erasure.can_confirm', false));
        auth()->logout();

        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');
        $this->erase($proposal, 'not_sent', $ceo)->assertOk();
        $this->assertSame('Removido', Policyholder::firstOrFail()->name);
    }

    public function test_one_reminder_at_day_seven_only_once_and_never_after_the_erasure(): void
    {
        (new \Database\Seeders\EmailNotificationTypesSeeder)->run();
        $assigned = User::factory()->create(['can_access_insurance' => true]);
        $assigned->assignRole('Consultant');
        $proposal = $this->threePeople();
        $proposal->forceFill(['assigned_id' => $assigned->id])->save();
        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();
        $reminder = \App\Notifications\InsuranceRgpdErasureReminderNotification::class;

        $this->travel(6)->days();
        $this->artisan('insurance:remind-rgpd-erasures')->assertSuccessful();
        Notification::assertNotSentTo($this->consultant, $reminder);

        $this->travel(1)->days();
        $this->artisan('insurance:remind-rgpd-erasures')->assertSuccessful();
        foreach ([$this->consultant, $assigned] as $user) {
            Notification::assertSentTo($user, $reminder, function ($n) use ($proposal) {
                $html = view('emails.notifications.insurance-rgpd-erasure-reminder', ['data' => $n->logData(), 'relatedModel' => null, 'notifiable' => null])->render();
                $this->assertStringContainsString('O prazo do RGPD está a correr', $html);
                // LF-100389 (tabs): the link opens «Pessoas e RGPD».
                $this->assertStringContainsString(route('proposal.review-insurance-specific', ['id' => $proposal->id, 'tab' => 'pessoas']), $html);

                return true;
            });
        }
        $this->assertNotNull(DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('rgpd_erasure_reminded_at'));

        $this->travel(1)->days();
        $this->artisan('insurance:remind-rgpd-erasures')->assertSuccessful();
        $this->assertCount(1, Notification::sent($this->consultant, $reminder));

        // A second proposal erased before day 7: no reminder at all.
        Notification::fake();
        $other = $this->threePeople();
        $this->postRefusal(InsuranceRgpdConsent::where('proposal_id', $other->id)->whereNotNull('policyholder_id')->firstOrFail()->token)->assertRedirect();
        $this->erase($other)->assertOk();
        $this->travel(8)->days();
        $this->artisan('insurance:remind-rgpd-erasures')->assertSuccessful();
        Notification::assertSentTimes($reminder, 0);
    }

    public function test_with_a_policy_a_refusal_changes_nothing_but_records_and_notifies_as_today(): void
    {
        $proposal = $this->threePeople();
        $this->makePolicyFor($proposal);
        $docId = $this->document($proposal, 'documents/cc/front-policy.jpg');
        $holder = $this->consentOf($proposal, 'Tiago Tomador');
        $status = $proposal->proposal_status_id;

        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('refusalErases', false)->where('hasPolicy', true));
        $this->postRefusal($holder->token)->assertRedirect();

        $this->assertNotNull($holder->fresh()->rejected_at);
        $this->assertSame($status, $proposal->fresh()->proposal_status_id);
        $this->assertNull(DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('rgpd_erasure_requested_at'));
        $this->assertTrue(Storage::disk('private')->exists('documents/cc/front-policy.jpg'));
        $this->assertNull(DB::table('documents')->find($docId)->purged_at);
        $this->assertSame('Tiago Tomador', Policyholder::firstOrFail()->name);
        $this->assertSame('Tiago Tomador', $holder->fresh()->client_name);
        $this->assertDatabaseHas('proposal_status_histories', ['proposal_id' => $proposal->id, 'description' => 'Tomador recusou o consentimento RGPD']);
        Notification::assertSentTo($this->consultant, InsuranceRgpdConsentRejectedNotification::class, function ($notification) {
            $this->assertStringStartsWith('Seguros: Tiago Tomador recusou', $notification->logSubject());
            $html = view('emails.notifications.insurance-rgpd-consent-rejected', ['data' => $notification->logData(), 'relatedModel' => null, 'notifiable' => null])->render();
            $this->assertStringContainsString('nada foi apagado', $html);

            return true;
        });
    }

    public function test_with_the_rgpd_flag_off_the_page_and_its_actions_do_not_exist_and_nothing_is_erased(): void
    {
        $proposal = $this->threePeople();
        $holder = $this->consentOf($proposal, 'Tiago Tomador');
        config(['services.insurance_rgpd.consent_enabled' => false]);

        $this->postRefusal($holder->token)->assertNotFound();
        $this->erase($proposal)->assertNotFound();
        $this->artisan('insurance:remind-rgpd-erasures')->assertSuccessful();
        Notification::assertSentTimes(\App\Notifications\InsuranceRgpdErasureReminderNotification::class, 0);

        $this->assertFalse(InsuranceRgpdErasure::applies($proposal));
        $this->assertNull($holder->fresh()->rejected_at);
        $this->assertSame('Tiago Tomador', Policyholder::firstOrFail()->name);
        $this->assertNotSame($this->cancelledStatusId, (int) $proposal->fresh()->proposal_status_id);
    }

    public function test_the_team_can_no_longer_resend_or_correct_on_an_erased_proposal(): void
    {
        $proposal = $this->threePeople();
        $this->postRefusal($this->consentOf($proposal, 'Eduardo Segundo')->token)->assertRedirect();
        Notification::fake();
        $holder = Policyholder::firstOrFail();
        // Waiting for the erasure: no resend either.
        $this->actingAs($this->consultant)
            ->postJson(route('proposal.insurance-rgpd.resend', ['id' => $proposal->id, 'type' => 'policyholder', 'personId' => $holder->id]))
            ->assertStatus(422);
        auth()->logout();
        $this->erase($proposal)->assertOk();

        $this->actingAs($this->consultant)
            ->postJson(route('proposal.insurance-rgpd.resend', ['id' => $proposal->id, 'type' => 'policyholder', 'personId' => $holder->id]))
            ->assertStatus(422);
        Notification::assertNothingSent();

        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');
        $this->actingAs($ceo)->postJson(route('proposal.insurance-person.edit', ['id' => $proposal->id, 'type' => 'policyholder', 'personId' => $holder->id]), ['name' => 'Tiago Tomador', 'reason' => 'repor'])
            ->assertForbidden();
        $this->assertSame('Removido', $holder->fresh()->name);
    }

    public function test_mida_tool_arguments_naming_a_person_of_the_proposal_are_erased_and_no_real_model_is_called(): void
    {
        $proposal = $this->threePeople();
        $chat = MidaConversation::create(['user_id' => $this->consultant->id, 'title' => 'Nova conversa']);
        $receipt = Crypt::encryptString(json_encode(['tool' => 'start_insurance_proposal', 'kind' => 'preview', 'owner' => $this->consultant->id,
            'args' => ['name' => 'Tiago Tomador', 'taxpayer_number' => '200000001'], 'process_ids' => [], 'lead_ids' => []]));
        $message = $chat->messages()->create(['role' => 'assistant', 'content' => 'Proposta iniciada para Tiago Tomador.', 'tool_calls' => ['tool_evidence' => [$receipt]]]);
        $other = $chat->messages()->create(['role' => 'assistant', 'content' => 'Outra pessoa.', 'tool_calls' => ['tool_evidence' => [Crypt::encryptString(json_encode(['tool' => 'start_insurance_proposal', 'args' => ['name' => 'Joana Outra'], 'process_ids' => [], 'lead_ids' => []]))]]]);

        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();
        $this->assertSame('Proposta iniciada para Tiago Tomador.', DB::table('mida_messages')->where('id', $message->id)->value('content'), 'nothing before the click');
        $this->erase($proposal)->assertOk();

        $this->assertSame('Removido', DB::table('mida_messages')->where('id', $message->id)->value('content'));
        $this->assertNull(DB::table('mida_messages')->where('id', $message->id)->value('tool_calls'));
        $this->assertSame('Outra pessoa.', DB::table('mida_messages')->where('id', $other->id)->value('content'));
    }

    /** LF-101119: another client with the same name (their own NIF) keeps their Mida tool calls. */
    public function test_a_namesakes_mida_tool_call_is_not_erased(): void
    {
        $proposal = $this->threePeople();
        $chat = MidaConversation::create(['user_id' => $this->consultant->id, 'title' => 'Nova conversa']);
        $receipt = fn (string $nif) => Crypt::encryptString(json_encode(['tool' => 'start_insurance_proposal', 'kind' => 'preview', 'owner' => $this->consultant->id,
            'args' => ['name' => 'Tiago Tomador', 'taxpayer_number' => $nif], 'process_ids' => [], 'lead_ids' => []]));
        $own = $chat->messages()->create(['role' => 'assistant', 'content' => 'Deste cliente.', 'tool_calls' => ['tool_evidence' => [$receipt('200000001')]]]);
        $namesake = $chat->messages()->create(['role' => 'assistant', 'content' => 'De um homónimo.', 'tool_calls' => ['tool_evidence' => [$receipt('299999999')]]]);

        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();
        $this->erase($proposal)->assertOk();

        $this->assertSame('Removido', DB::table('mida_messages')->where('id', $own->id)->value('content'));
        $this->assertSame('De um homónimo.', DB::table('mida_messages')->where('id', $namesake->id)->value('content'));
        $this->assertNotNull(DB::table('mida_messages')->where('id', $namesake->id)->value('tool_calls'));
    }

    /** LF-101144: with no NIF on the client's record, another NIF in a named call proves nothing — erased. */
    public function test_a_named_call_is_erased_when_the_clients_nif_is_not_on_file(): void
    {
        $proposal = $this->threePeople();
        $chat = MidaConversation::create(['user_id' => $this->consultant->id, 'title' => 'Nova conversa']);
        $receipt = Crypt::encryptString(json_encode(['tool' => 'start_insurance_proposal', 'kind' => 'preview', 'owner' => $this->consultant->id,
            'args' => ['name' => 'Tiago Tomador', 'taxpayer_number' => '299999999'], 'process_ids' => [], 'lead_ids' => []]));
        $call = $chat->messages()->create(['role' => 'assistant', 'content' => 'Talvez dele.', 'tool_calls' => ['tool_evidence' => [$receipt]]]);

        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();
        // No NIF on the record when the erasure reads it (the plan is taken on the click).
        $this->assertSame(1, \App\Models\Policyholder::where('name', 'Tiago Tomador')->update(['taxpayer_number' => '']));
        $this->erase($proposal)->assertOk();

        $this->assertSame('Removido', DB::table('mida_messages')->where('id', $call->id)->value('content'));
        $this->assertNull(DB::table('mida_messages')->where('id', $call->id)->value('tool_calls'));
    }

    /** LF-101144 (a2 t41) — a consent name that matches no person on the proposal is a person without a NIF: no proof. */
    public function test_a_consent_name_matching_no_person_leaves_the_namesake_unproven(): void
    {
        $proposal = $this->threePeople();
        $chat = MidaConversation::create(['user_id' => $this->consultant->id, 'title' => 'Nova conversa']);
        $receipt = Crypt::encryptString(json_encode(['tool' => 'start_insurance_proposal', 'kind' => 'preview', 'owner' => $this->consultant->id,
            'args' => ['name' => 'Tiago Tomador', 'taxpayer_number' => '299999999'], 'process_ids' => [], 'lead_ids' => []]));
        $call = $chat->messages()->create(['role' => 'assistant', 'content' => 'Talvez dele.', 'tool_calls' => ['tool_evidence' => [$receipt]]]);

        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();
        // The record was renamed since the consent: the consent's name is nobody's now.
        $this->assertSame(1, \App\Models\Policyholder::where('name', 'Tiago Tomador')->update(['name' => 'Tiago Renomeado']));
        $this->erase($proposal)->assertOk();

        $this->assertSame('Removido', DB::table('mida_messages')->where('id', $call->id)->value('content'));
    }

    /** LF-1953: the real tool's answer and its receipt, as the chat stores them. */
    private function midaInsuranceList(): array
    {
        $args = ['period' => 'tudo', 'status' => 'todas'];
        $result = app(\App\Services\Mida\MidaToolRegistry::class)->execute('list_insurance_proposals', $args, $this->consultant);
        $this->assertTrue($result['ok'] ?? false, json_encode($result));
        $receipt = app(\App\Services\Mida\MidaToolEvidence::class)->capture('list_insurance_proposals', $args, $result, $this->consultant);
        $this->assertNotNull($receipt, 'the list leaves a source receipt');

        return [$result, $receipt];
    }

    /**
     * LF-1953 (Francisco on #1643, HIGH): «as propostas que estamos a emitir»
     * names each policyholder, but no tool argument names them, so the erasure
     * never found the conversation and the name survived in mida_messages.
     */
    public function test_a_mida_insurance_list_that_named_the_holder_is_erased(): void
    {
        $proposal = $this->threePeople();
        [$result, $receipt] = $this->midaInsuranceList();
        $this->assertStringContainsString('Tiago Tomador', $result['content']);
        $this->assertSame([(int) $proposal->id], $result['insurance_proposal_ids']);
        $this->assertStringNotContainsString('insurance_proposal_ids', $result['content'], 'server metadata, never sent to the model');

        $chat = MidaConversation::create(['user_id' => $this->consultant->id, 'title' => 'Propostas a emitir']);
        $listed = $chat->messages()->create(['role' => 'assistant', 'content' => 'Tem 1 proposta: Tiago Tomador, pendente de validação.', 'tool_calls' => ['tool_evidence' => [$receipt]]]);
        $elsewhere = MidaConversation::create(['user_id' => $this->consultant->id, 'title' => 'Outra conversa'])
            ->messages()->create(['role' => 'user', 'content' => 'Um Tiago Tomador homónimo noutro assunto.']);

        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();
        $this->erase($proposal)->assertOk();

        $this->assertSame('Removido', DB::table('mida_messages')->where('id', $listed->id)->value('content'));
        $this->assertSame('Um Tiago Tomador homónimo noutro assunto.', DB::table('mida_messages')->where('id', $elsewhere->id)->value('content'), 'outside the scoped conversations');
    }

    /**
     * LF-1953: the list's receipt survives status churn (no LF-1954 history
     * loss) but not a renamed/anonymised holder or a proposal the user no
     * longer sees.
     */
    public function test_a_mida_insurance_list_receipt_follows_visibility_and_holder_not_status(): void
    {
        $proposal = $this->threePeople();
        [, $receipt] = $this->midaInsuranceList();
        $evidence = app(\App\Services\Mida\MidaToolEvidence::class);
        $this->assertTrue($evidence->valid([$receipt], $this->consultant));

        DB::table('proposals')->where('id', $proposal->id)->update(['proposal_status_id' => $this->cancelledStatusId, 'updated_at' => now()->addMinute()]);
        $this->assertTrue($evidence->valid([$receipt], $this->consultant), 'a status change keeps the answer');

        $insuranceId = DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('id');
        DB::table('policyholders')->where('insurance_proposal_id', $insuranceId)->update(['name' => 'Removido']);
        $this->assertFalse($evidence->valid([$receipt], $this->consultant), 'an anonymised holder removes it');
        DB::table('policyholders')->where('insurance_proposal_id', $insuranceId)->update(['name' => 'Tiago Tomador']);
        $this->assertTrue($evidence->valid([$receipt], $this->consultant));

        DB::table('proposals')->where('id', $proposal->id)->update(['creator_id' => User::factory()->create()->id]);
        $this->assertFalse($evidence->valid([$receipt], $this->consultant), 'a proposal the user no longer sees removes it');
    }

    /** LF-1953: a search by policy number names the holder too; its receipt carries the proposal behind the policy. */
    public function test_a_mida_policy_holder_search_receipt_names_the_proposal_behind_the_policy(): void
    {
        $proposal = $this->threePeople();
        $this->makePolicyFor($proposal);
        DB::table('rvs_snapshot_receipts')->insert(['report' => 'overdue', 'policy_number' => 'LF1773-TEST', 'owner_user_id' => $this->consultant->id,
            'holder_name' => 'Tiago Tomador', 'taxpayer_number' => '200000001', 'premium_total' => 10, 'days_overdue' => 40, 'created_at' => now(), 'updated_at' => now()]);

        $args = ['query' => 'LF1773-TEST'];
        $result = app(\App\Services\Mida\MidaToolRegistry::class)->execute('search_policy_holder', $args, $this->consultant);
        $this->assertTrue($result['ok'] ?? false, json_encode($result));
        $this->assertStringContainsString('Tiago Tomador', $result['content']);
        $this->assertSame([(int) $proposal->id], $result['insurance_proposal_ids']);
        $receipt = app(\App\Services\Mida\MidaToolEvidence::class)->capture('search_policy_holder', $args, $result, $this->consultant);
        $message = MidaConversation::create(['user_id' => $this->consultant->id, 'title' => 'Pesquisa'])
            ->messages()->create(['role' => 'assistant', 'content' => 'É do Tiago Tomador.', 'tool_calls' => ['tool_evidence' => [$receipt]]]);

        $this->assertSame([(int) $message->id], app(\App\Services\Mida\MidaToolEvidence::class)->messageIdsForInsuranceProposal((int) $proposal->id));
    }

    private function makePolicyFor(Proposal $proposal): void
    {
        \App\Models\Policy::unguard();
        DB::table('policy_statuses')->insertOrIgnore(['id' => 1, 'name' => 'Ativa', 'slug' => 'active-lf1773']);
        \App\Models\Policy::create([
            'proposal_id' => $proposal->id, 'number' => 'LF1773-TEST', 'user_id' => $this->consultant->id,
            'start_date' => now()->toDateString(), 'base_api' => 0, 'complementary_api' => 0,
            'taxpayer_number' => '200000001', 'insurance_type_id' => 4, 'policy_status_id' => 1,
        ]);
        \App\Models\Policy::reguard();
    }

    // ---- review round (F2, F4, F6–F9) ----

    public function test_a_failed_step_leaves_the_erasure_pending_and_a_retry_completes_it(): void
    {
        $proposal = $this->threePeople();
        // A path the disk cannot delete (a directory): the file delete returns false.
        Storage::disk('private')->makeDirectory('documents/cc/stuck.jpg');
        Storage::disk('private')->put('documents/cc/stuck.jpg/inside', 'x');
        $docId = (int) DB::table('documents')->insertGetId(['name' => 'cc.jpg', 'path' => 'documents/cc/stuck.jpg', 'size' => 1, 'proposal_id' => $proposal->id, 'document_type' => 'cc', 'created_at' => now(), 'updated_at' => now()]);
        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();

        $this->erase($proposal)->assertStatus(500)
            ->assertJsonPath('message', 'Não foi possível apagar todos os dados. Tente de novo; se o erro continuar, contacte o suporte.');
        $this->assertNull(DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('rgpd_erasure_completed_at'));
        $this->assertNotNull(DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('rgpd_erasure_plan'));
        $this->assertSame(0, DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->where('description', 'like', 'Dados apagados (RGPD):%')->count());
        $this->assertTrue(InsuranceRgpdErasure::pending($proposal), 'the card still offers it');
        $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('insuranceRgpd.erasure.can_confirm', true));
        auth()->logout();

        // The reminder still goes: the click did not complete anything.
        (new \Database\Seeders\EmailNotificationTypesSeeder)->run();
        $this->travel(8)->days();
        $this->artisan('insurance:remind-rgpd-erasures')->assertSuccessful();
        Notification::assertSentTo($this->consultant, \App\Notifications\InsuranceRgpdErasureReminderNotification::class);

        // The disk lets go: the retry (people already anonymised) reaches everything from the kept plan.
        Storage::disk('private')->deleteDirectory('documents/cc/stuck.jpg');
        Storage::disk('private')->put('documents/cc/stuck.jpg', 'x');
        DB::table('whatsapp_unmatched_messages')->insert(['phone' => '+351910000001', 'body' => 'sou o Tiago', 'wa_message_id' => 'wamid.lf1773', 'created_at' => now(), 'updated_at' => now()]);
        $this->erase($proposal)->assertOk()->assertJsonPath('message', 'Dados apagados.');
        $this->assertFalse(Storage::disk('private')->exists('documents/cc/stuck.jpg'));
        $this->assertNotNull(DB::table('documents')->find($docId)->purged_at);
        $this->assertSame('Removido', DB::table('whatsapp_unmatched_messages')->value('body'), 'the retry still knows the phones');
        $this->assertNull(DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('rgpd_erasure_plan'));
        $this->assertSame(1, DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->where('description', 'like', 'Dados apagados (RGPD):%')->count());
    }

    public function test_the_assigned_consultant_who_gets_the_reminder_can_confirm(): void
    {
        $assigned = User::factory()->create(['can_access_insurance' => true]);
        $assigned->assignRole('Consultant');
        $proposal = $this->threePeople();
        $proposal->forceFill(['assigned_id' => $assigned->id])->save();
        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();

        $this->erase($proposal, 'not_sent', $assigned)->assertOk();
        $this->assertTrue(InsuranceRgpdErasure::erased($proposal));
    }

    public function test_a_proposal_cancelled_by_an_rgpd_refusal_cannot_be_reactivated(): void
    {
        $proposal = $this->threePeople();
        $this->postRefusal($this->consentOf($proposal, 'Eduardo Segundo')->token)->assertRedirect();
        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');

        $this->actingAs($ceo)->postJson(route('proposal.reactivate', ['id' => $proposal->id]))
            ->assertStatus(422)->assertJsonPath('message', 'Não é possível reativar: 2.ª pessoa segura recusou o consentimento RGPD.');
        $this->assertSame($this->cancelledStatusId, (int) $proposal->fresh()->proposal_status_id);
        auth()->logout();

        $this->erase($proposal)->assertOk();
        $this->actingAs($ceo)->postJson(route('proposal.reactivate', ['id' => $proposal->id]))->assertStatus(422);
    }

    /** a2 F1 (20/11): approving would create the policy and make the erasure fail for good. */
    public function test_the_status_of_a_proposal_cancelled_by_an_rgpd_refusal_cannot_be_changed_on_the_review_page(): void
    {
        $approved = (int) ProposalStatus::forceCreate(['name' => 'Aprovada', 'slug' => 'insurance-approved', 'business_sector_id' => 1])->id;
        $pendingId = (int) DB::table('proposal_statuses')->where('slug', 'insurance-pending-validation')->value('id');
        DB::table('policy_statuses')->insertOrIgnore(['name' => 'Ativa', 'slug' => 'active']);
        DB::table('payment_splittings')->insertOrIgnore(['id' => 1, 'name' => 'Mensal']);
        $proposal = $this->threePeople();
        $this->postRefusal($this->consentOf($proposal, 'Eduardo Segundo')->token)->assertRedirect();
        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');
        $approve = fn () => $this->actingAs($ceo)->postJson(route('proposal.review-insurance-specific-post', ['id' => $proposal->id]), [
            'new_status' => $approved, 'base_api' => 100, 'complementary_api' => 0, 'number' => 'RV-F1-1773', 'notes' => null,
        ]);

        $approve()->assertStatus(422)->assertJsonPath('message', 'Não é possível alterar o estado: 2.ª pessoa segura recusou o consentimento RGPD.');
        $this->actingAs($ceo)->postJson(route('proposal.review-insurance-specific-post', ['id' => $proposal->id]), ['new_status' => $pendingId])
            ->assertStatus(422);
        $this->assertSame($this->cancelledStatusId, (int) $proposal->fresh()->proposal_status_id);
        $this->assertFalse(\App\Models\Policy::where('proposal_id', $proposal->id)->exists(), 'no policy while the erasure waits');
        $this->assertTrue(InsuranceRgpdErasure::applies($proposal));
        auth()->logout();

        $this->erase($proposal)->assertOk();
        $approve()->assertStatus(422);
        $this->assertFalse(\App\Models\Policy::where('proposal_id', $proposal->id)->exists());
    }

    public function test_marketing_consents_mida_text_and_memories_and_the_mortgage_numbers_go_too(): void
    {
        $proposal = $this->threePeople();
        $marketing = fn (array $row) => DB::table('marketing_consents')->insertGetId($row + ['source' => 'teste', 'consented' => true, 'consent_text' => 'Aceito',  'created_at' => now(), 'updated_at' => now()]);
        $byEmail = $marketing(['email' => 'pessoa.200000002@example.invalid', 'name' => 'Diana Primeira']);
        $other = $marketing(['email' => 'outra@example.invalid', 'name' => 'Outra Pessoa']);

        $chat = MidaConversation::create(['user_id' => $this->consultant->id, 'title' => 'Proposta do Tiago Tomador']);
        $chat->messages()->create(['role' => 'assistant', 'content' => 'Feito.', 'tool_calls' => ['tool_evidence' => [Crypt::encryptString(json_encode(['tool' => 'start_insurance_proposal', 'args' => ['name' => 'Tiago Tomador'], 'process_ids' => [], 'lead_ids' => []]))]]]);
        $said = $chat->messages()->create(['role' => 'user', 'content' => 'O Tiago Tomador prefere manhãs.']);
        $elsewhere = MidaConversation::create(['user_id' => $this->consultant->id, 'title' => 'Outra conversa'])
            ->messages()->create(['role' => 'user', 'content' => 'Um Tiago Tomador homónimo noutro assunto.']);
        $memory = DB::table('mida_memories')->insertGetId(['user_id' => $this->consultant->id, 'key' => 'k', 'value' => 'Tiago Tomador liga depois das 18h', 'source' => 'user', 'created_at' => now(), 'updated_at' => now()]);

        $insuranceId = DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('id');
        DB::table('home_life_insurance_types')->insertOrIgnore(['id' => 1, 'name' => 'Habitação']);
        $homeLife = DB::table('home_life_proposals')->insertGetId(['insurance_proposal_id' => $insuranceId, 'type_id' => 1, 'loan_deadline' => 30, 'credit_amount' => 100000, 'creditor_bank' => 'Banco X', 'credits_number' => 'CH-123', 'policies_number' => 'AP-9', 'created_at' => now(), 'updated_at' => now()]);

        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();
        $this->erase($proposal)->assertOk();

        $this->assertNull(DB::table('marketing_consents')->find($byEmail));
        $this->assertNotNull(DB::table('marketing_consents')->find($other));
        $this->assertSame('Removido', DB::table('mida_messages')->where('id', $said->id)->value('content'));
        $this->assertSame('Removido', DB::table('mida_conversations')->where('id', $chat->id)->value('title'));
        $this->assertSame('Um Tiago Tomador homónimo noutro assunto.', DB::table('mida_messages')->where('id', $elsewhere->id)->value('content'), 'outside the scoped conversations');
        $this->assertNull(DB::table('mida_memories')->find($memory));
        $row = DB::table('home_life_proposals')->find($homeLife);
        $this->assertSame([null, null, 'Banco X'], [$row->credits_number, $row->policies_number, $row->creditor_bank]);
    }

    // ---- browser walk (W1–W4) ----

    public function test_after_the_erasure_the_card_shows_removed_files_no_actions_and_no_contact_answers(): void
    {
        $proposal = $this->threePeople();
        $holderId = Policyholder::firstOrFail()->id;
        $front = $this->document($proposal, 'documents/cc/front-w2.jpg');
        DB::table('documents')->where('id', $front)->update(['cc_side' => 'front', 'identity_document_type' => 'cc']);
        Storage::disk('private')->put('documents/important.pdf', 'x');
        DB::table('documents')->insert(['name' => 'importante.pdf', 'path' => 'documents/important.pdf', 'size' => 5, 'proposal_id' => $proposal->id, 'document_type' => 'important', 'created_at' => now(), 'updated_at' => now()]);
        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();

        // W3: while the erasure waits, no resend and no correction.
        $page = fn () => $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]));
        $page()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('insuranceRgpd.people.0.can_resend', false)->where('insuranceRgpd.people.1.can_resend', false)
            ->where('insuranceRgpd.people.0.can_edit', false)->where('ccPurgedLocked', true)
            // U4: no uploads while pending.
            ->where('canEditCC', false)->where('insuranceRgpd.erased_on', null));
        auth()->logout();

        $this->erase($proposal)->assertOk();
        config(['services.insurance_contact_consent.enabled' => true]);
        $today = now()->timezone('Europe/Lisbon')->format('d/m/Y');
        $page()->assertInertia(fn (AssertableInertia $p) => $p
            // W2: removed, the date only — no name, size or links.
            ->where('titularsForCC.0.front', ['id' => $front, 'purged' => $today])
            ->where('importantDocuments.0.purged', $today)
            ->where('ccPurgedLocked', true)
            ->where('insuranceRgpd.people.0.can_resend', false)
            // W4: the contact answers were deleted, the card says so.
            ->where('contactConsent.erased', true)->where('contactConsent.can_edit', false)
            // U4: one summary line on the RGPD card.
            ->where('insuranceRgpd.erased_on', $today));
    }

    public function test_identity_uploads_are_refused_while_the_erasure_is_pending_and_once_it_is_done(): void
    {
        $proposal = $this->threePeople();
        $holderId = Policyholder::firstOrFail()->id;
        $upload = fn (string $name) => $this->actingAs($this->consultant)->postJson(route('proposals.cc-documents.upload', ['proposalId' => $proposal->id]), [
            'file' => \Illuminate\Http\UploadedFile::fake()->create($name, 20, 'image/jpeg'),
            'titular_type' => 'policyholder', 'titular_id' => $holderId, 'document_type' => 'cc', 'side' => 'front',
        ]);
        $count = fn () => DB::table('documents')->where('proposal_id', $proposal->id)->count();

        // Active proposal: the upload goes through.
        $upload('antes.jpg')->assertSuccessful();
        $this->assertSame(1, $count());
        auth()->logout();

        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();
        $this->assertTrue(InsuranceRgpdErasure::pending($proposal));
        $upload('pendente.jpg')->assertForbidden();
        $this->assertSame(0, DB::table('documents')->where('proposal_id', $proposal->id)->where('name', 'pendente.jpg')->count());
        auth()->logout();

        $this->erase($proposal)->assertOk();
        $upload('depois.jpg')->assertForbidden();
        $this->assertSame(1, $count(), 'no new row after the erasure');
        $this->assertNull(DB::table('documents')->where('proposal_id', $proposal->id)->value('path'), 'the purged row stays without a file');
    }

    // ---- a1 re-review of e866f509d (MED-2) ----

    public function test_the_team_cannot_change_the_contact_authorisation_while_the_erasure_is_pending_or_once_it_is_done(): void
    {
        config(['services.insurance_contact_consent.enabled' => true]);
        $proposal = $this->threePeople();
        $holderId = Policyholder::firstOrFail()->id;
        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');
        $rows = fn () => DB::table('client_contact_consents')->where('consentable_id', $holderId)->where('note', 'like', '%Maria Telefone%')->count();
        $change = fn () => $this->actingAs($ceo)->post(route('proposal.insurance-contact-consent', ['id' => $proposal->id]), [
            'email' => '1', 'whatsapp' => '0', 'note' => 'Pedido por telefone da Maria Telefone, 912000000',
        ]);

        $this->postRefusal($this->consentOf($proposal, 'Tiago Tomador')->token)->assertRedirect();
        $this->assertTrue(InsuranceRgpdErasure::pending($proposal));
        $change()->assertForbidden();
        $this->assertSame(0, $rows(), 'nothing written while the erasure waits for the team');
        $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('contactConsent.can_edit', false));
        auth()->logout();
        auth()->logout();

        $this->erase($proposal)->assertOk();
        $change()->assertForbidden();
        $this->assertSame(0, $rows(), 'no personal data comes back after the erasure');
        $this->assertSame(0, DB::table('client_contact_consents')->where('consentable_id', $holderId)->count());

        // A policy issued on that proposal anyway: its «Alterar» is refused too.
        $this->makePolicyFor($proposal);
        $policyId = (int) DB::table('policies')->where('proposal_id', $proposal->id)->value('id');
        $this->actingAs($ceo)->post(route('proposal.policy-contact-consent', ['id' => $policyId]), ['email' => '1', 'whatsapp' => '0', 'note' => 'Maria Telefone'])
            ->assertForbidden();
        $this->assertSame(0, DB::table('client_contact_consents')->where('consentable_id', $holderId)->count());
    }

    /** MED-1 (20/11): the refusal cancels and erases, so the link alone is not enough — no NIF, nothing recorded. */
    public function test_a_refusal_without_the_nif_records_nothing(): void
    {
        $proposal = $this->threePeople();
        $holder = $this->consentOf($proposal, 'Tiago Tomador');
        $status = (int) $proposal->proposal_status_id;
        Notification::fake(); // the requests the submission sent are not under test

        $this->post(route('public.insurance-rgpd.reject', ['token' => $holder->token]))
            ->assertRedirect()->assertSessionHasErrors(['nif' => 'Indique o seu NIF para confirmar que não aceita.']);
        $this->post(route('public.insurance-rgpd.reject', ['token' => $holder->token]), ['nif' => '   '])
            ->assertSessionHasErrors(['nif' => 'Indique o seu NIF para confirmar que não aceita.']);

        $this->assertRefusalRecordedNothing($proposal, $holder, $status);
    }

    /** MED-1: another person's NIF (here the 1st insured's) does not refuse for the holder. */
    public function test_a_refusal_with_a_wrong_nif_records_nothing(): void
    {
        $proposal = $this->threePeople();
        $holder = $this->consentOf($proposal, 'Tiago Tomador');
        $status = (int) $proposal->proposal_status_id;
        Notification::fake(); // the requests the submission sent are not under test

        foreach (['200000002', '000000000', 'abc'] as $nif) {
            $this->post(route('public.insurance-rgpd.reject', ['token' => $holder->token]), ['nif' => $nif])
                ->assertRedirect()->assertSessionHasErrors(['nif' => 'O NIF não confere com o da pessoa deste consentimento.']);
        }

        $this->assertRefusalRecordedNothing($proposal, $holder, $status);
    }

    /** MED-1: the right NIF, typed with spaces and dots, refuses as before (cancelled, erasure requested, team told). */
    public function test_a_refusal_with_the_right_nif_typed_loosely_is_recorded(): void
    {
        $proposal = $this->threePeople();
        $holder = $this->consentOf($proposal, 'Tiago Tomador');

        $this->post(route('public.insurance-rgpd.reject', ['token' => $holder->token]), ['nif' => ' 200.000 001 '])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($holder->fresh()->isRejected());
        $this->assertNotNull(DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('rgpd_erasure_requested_at'));
        Notification::assertSentTimes(InsuranceRgpdConsentRejectedNotification::class, 1);
    }

    private function assertRefusalRecordedNothing(Proposal $proposal, InsuranceRgpdConsent $consent, int $status): void
    {
        $fresh = $consent->fresh();
        $this->assertNull($fresh->rejected_at, 'not refused');
        $this->assertFalse($fresh->isRejected());
        $this->assertSame($status, (int) $proposal->fresh()->proposal_status_id, 'not cancelled');
        $this->assertNull(DB::table('insurance_proposals')->where('proposal_id', $proposal->id)->value('rgpd_erasure_requested_at'), 'no erasure requested');
        $this->assertSame('Tiago Tomador', Policyholder::firstOrFail()->name, 'nothing erased');
        Notification::assertNothingSent();
        $this->get(route('public.insurance-rgpd.show', ['token' => $consent->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'pending')->where('erasurePending', false));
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
