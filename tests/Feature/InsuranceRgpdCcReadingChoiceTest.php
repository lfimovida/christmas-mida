<?php

namespace Tests\Feature;

use App\Models\InsuranceRgpdConsent;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1925 (Ricardo 20/11/2026) — «Aceito» on the insurance RGPD page covers the
 * automatic CC reading: the optional box of LF-1773 (B) is gone, the accept
 * endpoint ignores a posted `cc_reading`, and the column `cc_reading_accepted`
 * is no longer written nor read (rows signed with the box unticked read like
 * any other). Only contesting the emission wizard's reading blocks it (LF-1773 D).
 * Synthetic data; the model is never called.
 */
class InsuranceRgpdCcReadingChoiceTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('private');
        Notification::fake();
        Http::preventStrayRequests();

        foreach (['Consultant', 'CEO', 'CreditManager', 'AdministrativeCoordinator', 'TeamDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->consultant = User::factory()->create(['can_access_insurance' => true]);
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances']);
        DB::table('proposal_statuses')->insert(['name' => 'Pendente de validação', 'slug' => 'insurance-pending-validation', 'business_sector_id' => 1]);
        DB::table('insurance_types')->insertOrIgnore(['id' => 4, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'vida-pleno-lf1773b', 'rv_code' => 'RV04']);
        DB::table('genders')->insertOrIgnore(['id' => 1, 'name' => 'Feminino']);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);
        \App\Models\GeneralSetting::setValue('cc_upload_mandatory', false);

        config([
            'services.insurance_rgpd.consent_enabled' => true,
            'services.insurance_rgpd.person_edit_enabled' => true,
            'services.insurance_contact_consent.enabled' => false,
            'services.citizen_card.enabled' => true,
            'services.citizen_card.legal_approved' => true,
            'services.citizen_card.provider_approved' => true,
            'services.mida.azure.endpoint' => 'https://synthetic.invalid',
            'services.mida.azure.api_key' => 'synthetic-not-a-secret',
            'services.mida.azure.deployment' => 'synthetic',
        ]);
    }

    private function person(string $name, string $nif): array
    {
        return [
            'name' => $name, 'taxpayer_number' => $nif, 'email' => "pessoa.{$nif}@example.invalid", 'phone_number' => '910000000',
            'address' => 'Rua de Teste 1', 'zip_code' => '1000-001', 'identity_document_type' => 'cc', 'citizen_card' => "1{$nif}",
            'citizen_card_expiration' => '2030-01-01', 'birth_date' => '1980-01-01', 'place_of_birth' => 'Lisboa',
            'citizenship' => 'Portuguesa', 'gender' => 1, 'marital_status' => 'Solteiro', 'profession' => 'Teste',
        ];
    }

    /** Holder (not insured) + one insured person. */
    private function proposal(): Proposal
    {
        $this->actingAs($this->consultant)->withSession(['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 1],
                'proposal.insurance-type' => ['insurance' => 4],
                'proposal.policyholder-question' => ['is_first_insured' => false],
                'proposal.policyholder' => $this->person('Tiago Tomador', '200000001') + ['entity_type' => 'singular'],
                'proposal.first-insured-person' => $this->person('Diana Primeira', '200000002'),
                'proposal.full-life-insurance-step-1' => ['iban' => 'PT50000000000000000000000', 'payment_splitting' => 1, 'start_date' => '2026-11-01', 'insured_amount' => 50000, 'selected_coverages' => []],
            ],
            'cc_documents' => [], 'current_route' => 'proposal.insurance-cc-upload', 'previous_route' => 'proposal.full-life-insurance-step-1',
        ]])->post(route('proposal.insurance-submit'));
        auth()->logout();

        return Proposal::query()->latest('id')->firstOrFail();
    }

    private function consentOf(Proposal $proposal, string $name): InsuranceRgpdConsent
    {
        return InsuranceRgpdConsent::where('proposal_id', $proposal->id)->where('client_name', $name)->firstOrFail();
    }

    private function ccDocument(Proposal $proposal, InsuranceRgpdConsent $consent): \App\Models\Document
    {
        $path = 'cc/'.$proposal->id.'-'.$consent->id.'.jpg';
        Storage::disk('private')->put($path, 'x');

        return \App\Models\Document::create([
            'proposal_id' => $proposal->id, 'insured_person_id' => $consent->insured_person_id, 'policyholder_id' => $consent->policyholder_id,
            'name' => 'cc.jpg', 'path' => $path, 'size' => 1, 'document_type' => 'cc', 'identity_document_type' => 'cc', 'document_side' => 'front', 'is_sensitive' => true,
        ]);
    }

    private function extract(Proposal $proposal, InsuranceRgpdConsent $consent, \App\Models\Document $document)
    {
        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');

        return $this->actingAs($ceo)->postJson(route('proposal.insurance-cc-ocr.extract', [
            'id' => $proposal->id, 'type' => 'insured_person', 'personId' => $consent->insured_person_id, 'documentId' => $document->id,
        ]));
    }

    /** The staff card's row of one person (people.0 = Tiago, the holder; people.1 = Diana). */
    private function staffRow(Proposal $proposal, int $index): array
    {
        $row = null;
        $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertInertia(function (AssertableInertia $page) use ($index, &$row) {
                $row = $page->toArray()['props']['insuranceRgpd']['people'][$index];
            });
        auth()->logout();

        return $row;
    }

    public function test_accepting_the_required_purpose_allows_the_automatic_cc_reading_for_that_person(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $document = $this->ccDocument($proposal, $diana);
        $status = $proposal->proposal_status_id;

        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true])->assertRedirect()->assertSessionHasNoErrors();

        $diana->refresh();
        $this->assertNotNull($diana->signed_at);
        $this->assertNull($diana->cc_reading_accepted, 'the old box column is no longer written');
        $this->assertSame($status, $proposal->fresh()->proposal_status_id);
        $this->assertTrue(Storage::disk('private')->exists($document->path));
        $this->assertNull(InsuranceRgpdConsent::ocrRefusal($proposal, 'insured_person', (int) $diana->insured_person_id));

        $this->get(route('public.insurance-rgpd.show', ['token' => $diana->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'accepted')->missing('ccReadingDeclined'));

        $row = $this->staffRow($proposal, 1);
        $this->assertSame($document->id, $row['cc_document_id']);
        $this->assertTrue($row['can_read_cc'], '«Ler dados do CC» available');
        $this->assertNull($row['cc_reading_block']);
        $this->assertArrayNotHasKey('new_reads', $row, 'the «Novas leituras automáticas» line is gone');
        $this->assertArrayNotHasKey('cc_reading_declined', $row);
    }

    public function test_a_row_signed_earlier_with_the_box_unticked_reads_like_any_signed_person(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $this->ccDocument($proposal, $diana);
        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true])->assertRedirect();

        // Signed through the LF-1773 (B) page with the optional box unticked (DEV / local rows).
        $diana->forceFill(['cc_reading_accepted' => false])->save();

        $this->assertNull(InsuranceRgpdConsent::ocrRefusal($proposal, 'insured_person', (int) $diana->insured_person_id));
        $this->assertNull($diana->fresh()->ownCcReadingRefusal());
        $row = $this->staffRow($proposal, 1);
        $this->assertTrue($row['can_read_cc']);
        $this->assertNull($row['cc_reading_block']);
        $this->get(route('public.insurance-rgpd.show', ['token' => $diana->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'accepted')->missing('ccReadingDeclined'));
    }

    public function test_the_accept_endpoint_ignores_a_posted_cc_reading(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $tiago = $this->consentOf($proposal, 'Tiago Tomador');
        $this->ccDocument($proposal, $diana);

        // «No» from a stale page does not block the reading, and is not stored.
        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true, 'cc_reading' => '0'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($diana->fresh()->signed_at);
        $this->assertNull($diana->fresh()->cc_reading_accepted);
        $this->assertTrue($this->staffRow($proposal, 1)['can_read_cc']);

        // No longer validated either: a value that was not a boolean signs as well.
        $this->post(route('public.insurance-rgpd.accept', ['token' => $tiago->token]), ['terms_accepted' => true, 'cc_reading' => 'talvez'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($tiago->fresh()->signed_at);
        $this->assertNull($tiago->fresh()->cc_reading_accepted);
    }

    public function test_the_required_purpose_is_still_required(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');

        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['cc_reading' => true])->assertSessionHasErrors('terms_accepted');
        $this->assertNull($diana->fresh()->signed_at);
    }

    /** LF-1925: the page names the person's own identity document; the CC notice is for a CC only. */
    public function test_the_page_names_the_persons_identity_document_and_flags_the_cc_notice_only_for_a_cc(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $tiago = $this->consentOf($proposal, 'Tiago Tomador');
        $page = fn (InsuranceRgpdConsent $consent, string $documents, bool $readable) => $this->get(route('public.insurance-rgpd.show', ['token' => $consent->token]))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('data.documents', $documents)->where('ccReadable', $readable));
        $setType = fn (?string $type) => DB::table('insured_people')->where('id', $diana->insured_person_id)->update(['identity_document_type' => $type]);

        $page($diana, 'Cartão de Cidadão', true);
        $setType('passport');
        $page($diana, 'Passaporte', false);
        $setType('titulo_residencia');
        $page($diana, 'Título de Residência', false);
        $setType('other');
        $page($diana, 'Documento de identificação', false);
        // Nothing recorded: the CC, the flow's default document.
        $setType(null);
        $page($diana, 'Cartão de Cidadão', true);

        // The holder's own record, not the insured person's.
        DB::table('policyholders')->where('id', $tiago->policyholder_id)->update(['identity_document_type' => 'passport']);
        $page($tiago, 'Passaporte', false);
        $page($diana, 'Cartão de Cidadão', true);

        // A wizard reading means the document was a CC: the notice stays.
        $this->markCcRead($tiago, User::factory()->create());
        $this->get(route('public.insurance-rgpd.show', ['token' => $tiago->token]))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('ccReadable', true)->whereNot('ccRead', null));
    }

    public function test_the_required_purpose_names_the_health_data_only_for_an_insured_person(): void
    {
        $proposal = $this->proposal();

        $this->get(route('public.insurance-rgpd.show', ['token' => $this->consentOf($proposal, 'Diana Primeira')->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('healthData', true)->missing('ccReadingDeclined'));
        $this->get(route('public.insurance-rgpd.show', ['token' => $this->consentOf($proposal, 'Tiago Tomador')->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('healthData', false));
    }

    // ---- D: the person contests the emission wizard's CC reading ----

    private function markCcRead(InsuranceRgpdConsent $consent, User $declarer): void
    {
        $consent->forceFill(['emission_cc_read_at' => \Carbon\Carbon::create(2026, 11, 19, 10, 0, 0, 'Europe/Lisbon'), 'emission_cc_read_by' => $declarer->id])->save();
    }

    private function seedContestEmailType(): void
    {
        (new \Database\Seeders\EmailNotificationTypesSeeder)->run();
    }

    public function test_contesting_purges_only_that_persons_cc_copies_and_tells_the_declarer_and_the_assigned_user(): void
    {
        $this->seedContestEmailType();
        $declarer = User::factory()->create(['can_access_insurance' => true, 'name' => 'Rui Declarante']);
        $declarer->assignRole('Consultant');
        $assigned = User::factory()->create(['can_access_insurance' => true]);
        $assigned->assignRole('Consultant');
        $proposal = $this->proposal();
        $proposal->forceFill(['assigned_id' => $assigned->id])->save();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $tiago = $this->consentOf($proposal, 'Tiago Tomador');
        $this->markCcRead($diana, $declarer);
        $dianaCc = $this->ccDocument($proposal, $diana);
        $tiagoCc = $this->ccDocument($proposal, $tiago);
        $status = $proposal->proposal_status_id;

        $this->get(route('public.insurance-rgpd.show', ['token' => $diana->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('ccRead.date', '19/11/2026')->where('ccRead.copyKept', true));
        // The answer is required once there was a reading.
        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true])->assertSessionHasErrors('cc_read_answer');
        $this->assertNull($diana->fresh()->signed_at);

        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true, 'cc_read_answer' => 'contest'])->assertRedirect()->assertSessionHasNoErrors();

        $diana->refresh();
        $this->assertNotNull($diana->signed_at);
        $this->assertNotNull($diana->emission_cc_read_contested_at);
        $this->assertNull($diana->cc_reading_accepted);
        // Only Diana's copy: gone from disk, row blanked with the purged date.
        $this->assertFalse(Storage::disk('private')->exists($dianaCc->path));
        $row = DB::table('documents')->find($dianaCc->id);
        $this->assertSame(['Removido', null], [$row->name, $row->path]);
        $this->assertNotNull($row->purged_at);
        $this->assertTrue(Storage::disk('private')->exists($tiagoCc->path));
        $this->assertNull(DB::table('documents')->find($tiagoCc->id)->purged_at);
        // The proposal goes on; no new status.
        $this->assertSame($status, $proposal->fresh()->proposal_status_id);
        $this->assertSame('Diana Primeira', $diana->client_name);
        $this->assertDatabaseHas('proposal_status_histories', ['proposal_id' => $proposal->id, 'user_id' => null, 'description' => '1.ª pessoa segura diz que não autorizou a leitura do CC feita na emissão']);
        // Reading blocked for her, with its own reason.
        $this->assertSame(InsuranceRgpdConsent::CC_READ_CONTESTED, InsuranceRgpdConsent::ocrRefusal($proposal, 'insured_person', (int) $diana->insured_person_id));

        $alert = 'Diana Primeira diz que não autorizou a leitura do Cartão de Cidadão declarada por Rui Declarante a 19/11/2026. A cópia do CC foi apagada — peçam de novo o documento de identificação.';
        foreach ([$declarer, $assigned] as $user) {
            Notification::assertSentTo($user, \App\Notifications\InsuranceCcReadContestedNotification::class, function ($n) use ($alert, $proposal) {
                $html = view('emails.notifications.insurance-cc-read-contested', ['data' => $n->logData(), 'relatedModel' => null, 'notifiable' => null])->render();
                $this->assertStringContainsString($alert, html_entity_decode($html));
                // LF-100389 (tabs): the link opens «Pessoas e RGPD».
                $this->assertSame(route('proposal.review-insurance-specific', ['id' => $proposal->id, 'tab' => 'pessoas']), $n->logData()['detail_url']);

                return true;
            });
        }
        Notification::assertNotSentTo($this->consultant, \App\Notifications\InsuranceCcReadContestedNotification::class);

        // The card: the red alert (names for the team, the role for the National Coordinator).
        $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('insuranceRgpd.people.1.cc_read_contested_alert', $alert)
                ->where('insuranceRgpd.people.0.cc_read_contested_alert', null));
        Role::findOrCreate('Coordinator', 'web');
        $coordinator = User::factory()->create(['can_access_insurance' => true]);
        $coordinator->assignRole('Coordinator');
        $this->actingAs($coordinator)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('insuranceRgpd.people.1.cc_read_contested_alert',
                '1.ª pessoa segura diz que não autorizou a leitura do Cartão de Cidadão declarada pelo consultor. A cópia do CC foi apagada — peçam de novo o documento de identificação.'));
        auth()->logout();

        // The client's result; a second «Aceito» changes and sends nothing.
        $this->get(route('public.insurance-rgpd.show', ['token' => $diana->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'accepted')->where('ccReadContested', 'deleted'));
        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true, 'cc_read_answer' => 'contest'])->assertRedirect();
        $this->assertCount(1, Notification::sent($declarer, \App\Notifications\InsuranceCcReadContestedNotification::class));
        $this->assertSame(1, DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->where('description', 'like', '%não autorizou a leitura do CC%')->count());
    }

    public function test_confirming_the_reading_purges_nothing_and_allows_further_reading(): void
    {
        $declarer = User::factory()->create(['can_access_insurance' => true]);
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $this->markCcRead($diana, $declarer);
        $doc = $this->ccDocument($proposal, $diana);

        // LF-1925: «Confirmo» alone (no box any more) allows further reading.
        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true, 'cc_read_answer' => 'confirm'])->assertRedirect()->assertSessionHasNoErrors();

        $diana->refresh();
        $this->assertNull($diana->emission_cc_read_contested_at);
        $this->assertNull($diana->cc_reading_accepted);
        $this->assertTrue(Storage::disk('private')->exists($doc->path));
        $this->assertNull(InsuranceRgpdConsent::ocrRefusal($proposal, 'insured_person', (int) $diana->insured_person_id));
        Notification::assertNothingSentTo($declarer);
        $row = $this->staffRow($proposal, 1);
        $this->assertSame('confirmed', $row['emission_read']);
        $this->assertTrue($row['can_read_cc']);
        $this->assertNull($row['cc_reading_block']);
    }

    public function test_without_a_reading_there_is_no_confirm_or_contest_answer(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');

        $this->get(route('public.insurance-rgpd.show', ['token' => $diana->token]))->assertInertia(fn (AssertableInertia $page) => $page->where('ccRead', null));
        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true, 'cc_read_answer' => 'contest'])->assertSessionHasErrors('cc_read_answer');
        $this->assertNull($diana->fresh()->signed_at);
    }

    public function test_a_contested_wizard_reading_blocks_the_reading_and_nothing_else_does(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $doc = $this->ccDocument($proposal, $diana);
        // Contested, the copy still there (a purge refused by the disk): the contest alone blocks.
        $diana->forceFill(['signed_at' => now(), 'emission_cc_read_at' => now(), 'emission_cc_read_contested_at' => now()])->save();

        $this->extract($proposal, $diana, $doc)->assertStatus(409)->assertJsonPath('reason', 'rgpd_consent');
        $this->assertSame(InsuranceRgpdConsent::CC_READ_CONTESTED, InsuranceRgpdConsent::ocrRefusal($proposal, 'insured_person', (int) $diana->insured_person_id));
        $row = $this->staffRow($proposal, 1);
        $this->assertSame($doc->id, $row['cc_document_id']);
        $this->assertFalse($row['can_read_cc']);
        $this->assertSame('contested', $row['emission_read']);
        $this->assertSame(InsuranceRgpdConsent::CC_READ_CONTESTED, $row['cc_reading_block']);

        // The same row not contested, even with the old box unticked: available.
        $diana->forceFill(['emission_cc_read_contested_at' => null, 'cc_reading_accepted' => false])->save();
        $this->assertNull(InsuranceRgpdConsent::ocrRefusal($proposal, 'insured_person', (int) $diana->insured_person_id));
        $row = $this->staffRow($proposal, 1);
        $this->assertTrue($row['can_read_cc']);
        $this->assertSame('confirmed', $row['emission_read']);
        $this->assertNull($row['cc_reading_block']);
    }

    // ---- «Confirmo» alone allows further reading; «Não autorizei» blocks it, whatever is posted ----

    public function test_confirming_allows_further_reading_and_contesting_blocks_it_whatever_cc_reading_says(): void
    {
        $declarer = User::factory()->create(['can_access_insurance' => true]);
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $tiago = $this->consentOf($proposal, 'Tiago Tomador');
        $this->markCcRead($diana, $declarer);
        $this->markCcRead($tiago, $declarer);
        $this->ccDocument($proposal, $diana);

        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true, 'cc_read_answer' => 'confirm', 'cc_reading' => '0'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($diana->fresh()->cc_reading_accepted);
        $this->assertNull($diana->fresh()->emission_cc_read_contested_at);
        $row = $this->staffRow($proposal, 1);
        $this->assertSame('confirmed', $row['emission_read']);
        $this->assertTrue($row['can_read_cc']);
        $this->assertArrayNotHasKey('new_reads', $row);

        $this->post(route('public.insurance-rgpd.accept', ['token' => $tiago->token]), ['terms_accepted' => true, 'cc_read_answer' => 'contest', 'cc_reading' => true])->assertRedirect();
        $this->assertNull($tiago->fresh()->cc_reading_accepted);
        $this->assertNotNull($tiago->fresh()->emission_cc_read_contested_at);
        $this->assertSame(InsuranceRgpdConsent::CC_READ_CONTESTED, InsuranceRgpdConsent::ocrRefusal($proposal, 'policyholder', (int) $tiago->policyholder_id));
        $row = $this->staffRow($proposal, 0);
        $this->assertSame('contested', $row['emission_read']);
        $this->assertSame(InsuranceRgpdConsent::CC_READ_CONTESTED, $row['cc_reading_block']);
    }

    // ---- F3: the contest texts say only what happened to the copy; a refused delete is retried ----

    public function test_a_contest_without_a_copy_says_nothing_was_deleted(): void
    {
        $declarer = User::factory()->create(['can_access_insurance' => true, 'name' => 'Rui Declarante']);
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $this->markCcRead($diana, $declarer);

        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true, 'cc_read_answer' => 'contest'])->assertRedirect();

        $this->get(route('public.insurance-rgpd.show', ['token' => $diana->token]))->assertInertia(fn (AssertableInertia $page) => $page->where('ccReadContested', 'none'));
        $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('insuranceRgpd.people.1.cc_read_contested_alert',
                'Diana Primeira diz que não autorizou a leitura do Cartão de Cidadão declarada por Rui Declarante a 19/11/2026. Peçam de novo o documento de identificação.'));
    }

    public function test_a_refused_copy_delete_says_it_will_be_deleted_and_the_daily_command_retries_it(): void
    {
        $declarer = User::factory()->create(['can_access_insurance' => true]);
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $this->markCcRead($diana, $declarer);
        // A path the disk cannot delete (a directory).
        Storage::disk('private')->makeDirectory('cc/stuck.jpg');
        Storage::disk('private')->put('cc/stuck.jpg/inside', 'x');
        $doc = \App\Models\Document::create(['proposal_id' => $proposal->id, 'insured_person_id' => $diana->insured_person_id, 'name' => 'cc.jpg', 'path' => 'cc/stuck.jpg', 'size' => 1, 'document_type' => 'cc', 'identity_document_type' => 'cc', 'document_side' => 'front']);

        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true, 'cc_read_answer' => 'contest'])->assertRedirect();

        $this->assertNull($doc->fresh()->purged_at);
        $this->assertSame('pending', $diana->fresh()->contestCopyState());
        $this->get(route('public.insurance-rgpd.show', ['token' => $diana->token]))->assertInertia(fn (AssertableInertia $page) => $page->where('ccReadContested', 'pending'));

        Storage::disk('private')->deleteDirectory('cc/stuck.jpg');
        Storage::disk('private')->put('cc/stuck.jpg', 'x');
        $this->artisan('insurance:remind-rgpd-erasures')->assertSuccessful();

        $this->assertFalse(Storage::disk('private')->exists('cc/stuck.jpg'));
        $this->assertNotNull($doc->fresh()->purged_at);
        $this->assertSame('deleted', $diana->fresh()->contestCopyState());
    }

    // ---- browser walk W2: a contested copy shows as removed; the proposal is active, so a new upload stays possible ----

    public function test_a_contested_copy_shows_as_removed_on_an_active_proposal(): void
    {
        $declarer = User::factory()->create(['can_access_insurance' => true]);
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $this->markCcRead($diana, $declarer);
        $doc = $this->ccDocument($proposal, $diana);
        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true, 'cc_read_answer' => 'contest'])->assertRedirect();

        $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('titularsForCC.1.front', ['id' => $doc->id, 'purged' => now()->timezone('Europe/Lisbon')->format('d/m/Y')])
                ->where('ccPurgedLocked', false));
    }

    // ---- re-walk R1: after a contest the team uploads a new copy, which is live ----

    public function test_a_new_upload_in_a_purged_slot_is_a_live_document_with_its_file_on_disk(): void
    {
        $declarer = User::factory()->create(['can_access_insurance' => true]);
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $this->markCcRead($diana, $declarer);
        $doc = $this->ccDocument($proposal, $diana);
        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true, 'cc_read_answer' => 'contest'])->assertRedirect();
        $this->assertNotNull($doc->fresh()->purged_at, 'premise: purged by the contest');

        $this->actingAs($this->consultant)->post(route('proposals.cc-documents.upload', ['proposalId' => $proposal->id]), [
            'file' => \Illuminate\Http\UploadedFile::fake()->create('novo-cc.jpg', 20, 'image/jpeg'),
            'titular_type' => 'insured_person', 'titular_id' => $diana->insured_person_id, 'document_type' => 'cc', 'side' => 'front',
        ])->assertSessionHasNoErrors();

        $live = \App\Models\Document::where('proposal_id', $proposal->id)->where('insured_person_id', $diana->insured_person_id)->whereNull('purged_at')->sole();
        $this->assertSame('novo-cc.jpg', $live->name);
        $this->assertTrue(Storage::disk('private')->exists($live->path));
        $this->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('titularsForCC.1.front.id', $live->id)
                ->where('titularsForCC.1.front.view_url', route('documents.cc.view', $live->id))
                ->missing('titularsForCC.1.front.purged'));
    }

    // ---- U1: the daily retry removes only the contested copy, never the team's new upload ----

    public function test_the_retry_deletes_only_the_contested_copy_and_never_a_later_upload(): void
    {
        $declarer = User::factory()->create(['can_access_insurance' => true]);
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $this->markCcRead($diana, $declarer);
        Storage::disk('private')->makeDirectory('cc/contested.jpg');
        Storage::disk('private')->put('cc/contested.jpg/inside', 'x');
        $doc = \App\Models\Document::create(['proposal_id' => $proposal->id, 'insured_person_id' => $diana->insured_person_id, 'name' => 'cc.jpg', 'path' => 'cc/contested.jpg', 'size' => 1, 'document_type' => 'cc', 'identity_document_type' => 'cc', 'document_side' => 'front', 'cc_side' => 'front', 'is_sensitive' => true]);

        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true, 'cc_read_answer' => 'contest'])->assertRedirect();
        $this->assertSame('pending', $diana->fresh()->contestCopyState(), 'premise: the disk refused');

        // The team uploads a new front: the uploader replaces that row.
        $this->actingAs($this->consultant)->post(route('proposals.cc-documents.upload', ['proposalId' => $proposal->id]), [
            'file' => \Illuminate\Http\UploadedFile::fake()->create('novo.jpg', 20, 'image/jpeg'),
            'titular_type' => 'insured_person', 'titular_id' => $diana->insured_person_id, 'document_type' => 'cc', 'side' => 'front',
        ])->assertSessionHasNoErrors();
        $new = \App\Models\Document::findOrFail($doc->id);
        $this->assertNotSame('cc/contested.jpg', $new->path);
        $this->assertTrue(Storage::disk('private')->exists($new->path));

        // The disk lets go of the old file; the daily run.
        Storage::disk('private')->deleteDirectory('cc/contested.jpg');
        Storage::disk('private')->put('cc/contested.jpg', 'old');
        $this->artisan('insurance:remind-rgpd-erasures')->assertSuccessful();
        $this->artisan('insurance:remind-rgpd-erasures')->assertSuccessful();

        $this->assertFalse(Storage::disk('private')->exists('cc/contested.jpg'), 'the contested file is gone by its path');
        $this->assertTrue(Storage::disk('private')->exists($new->path), 'the new upload survives');
        $this->assertNull($new->fresh()->purged_at);
        $this->assertSame($new->path, $new->fresh()->path);
        $this->assertSame('deleted', $diana->fresh()->contestCopyState());
        $this->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('titularsForCC.1.front.tag', 'Carregado depois da contestação'));
    }
}
