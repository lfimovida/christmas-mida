<?php

namespace Tests\Feature;

use App\Models\InsuranceRgpdConsent;
use App\Models\InsuredPerson;
use App\Models\Policyholder;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\InsuranceRgpdConsentRejectedNotification;
use App\Notifications\InsuranceRgpdConsentRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1113 fase 1b — consentimento RGPD por pessoa nas propostas de SEGURO,
 * correção de nome / data de nascimento depois de submetida e o gate do leitor
 * do CC. Cobre os cenários T1–T13 da spec (T14 são os testes de inventário e
 * paridade que já existem). Dados sintéticos; nenhum email sai (Notification
 * fake).
 */
class InsuranceRgpdConsentTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('private');
        Notification::fake();

        foreach (['Consultant', 'CEO', 'CreditManager', 'AdministrativeCoordinator', 'TeamDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->consultant = User::factory()->create(['can_access_insurance' => true]);
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances']);
        DB::table('proposal_statuses')->insert(['name' => 'Pendente de validação', 'slug' => 'insurance-pending-validation', 'business_sector_id' => 1]);
        DB::table('insurance_types')->insertOrIgnore(['id' => 4, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'vida-pleno-lf1113', 'rv_code' => 'RV04']);
        DB::table('genders')->insertOrIgnore(['id' => 1, 'name' => 'Feminino']);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);

        // O envio exige os documentos de identificação quando o CC é obrigatório
        // (2af0d6b47); estes testes são do consentimento, não do upload do CC.
        \App\Models\GeneralSetting::setValue('cc_upload_mandatory', false);

        config([
            'services.insurance_rgpd.consent_enabled' => true,
            'services.insurance_rgpd.person_edit_enabled' => true,
            // LF-1113 alone: with LF-1773 on, the holder's request becomes the
            // «proposta recebida» message (InsuranceProposalReceivedTest).
            'services.insurance_contact_consent.enabled' => false,
        ]);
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

    /** Submete uma proposta de seguro com os passos dados; devolve a proposta. */
    private function submit(array $steps, array $rgpd = []): Proposal
    {
        $steps = [
            'proposal.business-sector' => ['business_sector' => 1],
            'proposal.insurance-type' => ['insurance' => 4],
        ] + $steps + [
            'proposal.full-life-insurance-step-1' => [
                'iban' => 'PT50000000000000000000000',
                'payment_splitting' => 1,
                'start_date' => '2026-11-01',
                'insured_amount' => 50000,
                'selected_coverages' => [],
            ],
        ];

        $response = $this->actingAs($this->consultant)
            ->withSession(['proposal' => [
                'steps' => $steps,
                'cc_documents' => [],
                'current_route' => 'proposal.insurance-cc-upload',
                'previous_route' => 'proposal.full-life-insurance-step-1',
            ]])
            ->post(route('proposal.insurance-submit'), $rgpd === [] ? [] : ['rgpd' => $rgpd]);

        return Proposal::query()->latest('id')->first() ?? $this->fail('A proposta não foi criada: '.$response->getStatusCode());
    }

    /** Tomador ≠ 1.ª pessoa segura e 2 pessoas seguras. */
    private function threePeople(array $rgpd = []): Proposal
    {
        return $this->submit([
            'proposal.policyholder-question' => ['is_first_insured' => false],
            'proposal.policyholder' => $this->person('Tiago Tomador', '200000001') + ['entity_type' => 'singular'],
            'proposal.first-insured-person' => $this->person('Diana Primeira', '200000002'),
            'proposal.second-insured-person' => $this->person('Eduardo Segundo', '200000003'),
        ], $rgpd);
    }

    private function onePersonIsHolderAndInsured(): Proposal
    {
        return $this->submit([
            'proposal.policyholder-question' => ['is_first_insured' => true],
            'proposal.first-insured-person' => $this->person('Ana Tomadora', '100000001'),
        ]);
    }

    private function consentOf(Proposal $proposal, string $name): InsuranceRgpdConsent
    {
        return InsuranceRgpdConsent::where('proposal_id', $proposal->id)->where('client_name', $name)->firstOrFail();
    }

    private function sign(InsuranceRgpdConsent $consent): void
    {
        // LF-1925: «Aceito» covers the automatic CC reading (InsuranceRgpdCcReadingChoiceTest).
        $this->post(route('public.insurance-rgpd.accept', ['token' => $consent->token]), ['terms_accepted' => true])
            ->assertRedirect(route('public.insurance-rgpd.show', ['token' => $consent->token]));
    }

    // T1
    public function test_submit_creates_one_consent_and_one_email_per_distinct_person(): void
    {
        $proposal = $this->threePeople();

        $this->assertSame(3, InsuranceRgpdConsent::where('proposal_id', $proposal->id)->count());
        $this->assertSame(['Diana Primeira', 'Eduardo Segundo', 'Tiago Tomador'], InsuranceRgpdConsent::orderBy('client_name')->pluck('client_name')->all());
        InsuranceRgpdConsent::all()->each(fn ($c) => $this->assertNotNull($c->sent_at));
        Notification::assertSentOnDemandTimes(InsuranceRgpdConsentRequestNotification::class, 3);
    }

    // T2
    public function test_policyholder_who_is_the_first_insured_person_gets_a_single_consent(): void
    {
        $proposal = $this->onePersonIsHolderAndInsured();

        $consent = InsuranceRgpdConsent::where('proposal_id', $proposal->id)->sole();
        $this->assertNotNull($consent->policyholder_id);
        $this->assertNull($consent->insured_person_id);
        Notification::assertSentOnDemandTimes(InsuranceRgpdConsentRequestNotification::class, 1);
    }

    // T3
    public function test_with_the_flag_off_nothing_is_created_or_sent(): void
    {
        config(['services.insurance_rgpd.consent_enabled' => false, 'services.insurance_rgpd.person_edit_enabled' => false]);

        $proposal = $this->threePeople();

        $this->assertSame(0, InsuranceRgpdConsent::count());
        Notification::assertNotSentTo(new \Illuminate\Notifications\AnonymousNotifiable, InsuranceRgpdConsentRequestNotification::class);

        $detail = $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]));
        $detail->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('insuranceRgpd', null));
        $this->get(route('public.insurance-rgpd.show', ['token' => str_repeat('a', 64)]))->assertNotFound();
    }

    // T3 (assistente)
    public function test_the_wizard_block_only_exists_with_the_flag_on(): void
    {
        $steps = [
            'proposal.business-sector' => ['business_sector' => 1],
            'proposal.insurance-type' => ['insurance' => 4],
            'proposal.policyholder-question' => ['is_first_insured' => true],
            'proposal.first-insured-person' => $this->person('Ana Tomadora', '100000001'),
        ];
        $visit = fn () => $this->actingAs($this->consultant)
            ->withSession(['proposal' => ['steps' => $steps, 'current_route' => 'proposal.full-life-insurance-step-1']])
            ->get(route('proposal.insurance-cc-upload'));

        $visit()->assertInertia(fn (AssertableInertia $page) => $page->has('rgpdConsent.people', 1)->where('rgpdConsent.people.0.role', 'Tomador e 1.ª pessoa segura')
            ->where('rgpdConsent.contact', false)->where('contactPreferencesNotice', false));

        config(['services.insurance_rgpd.consent_enabled' => false]);
        $visit()->assertInertia(fn (AssertableInertia $page) => $page->where('rgpdConsent', null));
    }

    // LF-1773 (19/11): the request always goes out — a «não enviar» in the payload is ignored.
    public function test_a_request_turned_off_in_the_payload_is_sent_anyway(): void
    {
        $steps = [
            'proposal.policyholder-question' => ['is_first_insured' => false],
            'proposal.policyholder' => $this->person('Tiago Tomador', '200000001') + ['entity_type' => 'singular'],
            'proposal.first-insured-person' => $this->person('Diana Primeira', '200000002'),
        ];

        $proposal = $this->submit($steps, [0 => ['send' => false, 'reason' => ''], 1 => ['send' => false, 'reason' => 'assina na loja']]);

        $this->assertSame(2, InsuranceRgpdConsent::where('proposal_id', $proposal->id)->whereNotNull('sent_at')->count());
        Notification::assertSentOnDemandTimes(InsuranceRgpdConsentRequestNotification::class, 2);
        $this->assertFalse(DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->where('description', 'like', '%não enviado%')->exists());
    }

    // T4
    public function test_a_disabled_email_type_sends_nothing_and_leaves_sent_at_null(): void
    {
        DB::table('email_notification_settings')
            ->whereIn('email_notification_type_id', DB::table('email_notification_types')->where('key', 'insurance_rgpd_consent_request')->pluck('id'))
            ->update(['is_enabled' => false]);

        $proposal = $this->onePersonIsHolderAndInsured();

        $consent = InsuranceRgpdConsent::where('proposal_id', $proposal->id)->sole();
        $this->assertNull($consent->sent_at);
        Notification::assertNothingSent();
        $this->assertTrue(DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)->exists(), 'a falha fica registada no histórico de emails');
    }

    // T5
    public function test_the_client_accepts_refuses_and_withdraws_with_proof_and_an_internal_notice(): void
    {
        $proposal = $this->threePeople();
        // LF-1773: with a policy a refusal keeps today's behaviour (no cancellation, no erasure: InsuranceRgpdErasureTest).
        $this->makePolicyFor($proposal);
        $accepts = $this->consentOf($proposal, 'Diana Primeira');
        $refuses = $this->consentOf($proposal, 'Eduardo Segundo');
        $withdraws = $this->consentOf($proposal, 'Tiago Tomador');

        $this->get(route('public.insurance-rgpd.show', ['token' => $accepts->token]))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('Public/InsuranceRgpdConsent')->where('state', 'pending'));

        $this->sign($accepts);
        $accepts->refresh();
        $this->assertNotNull($accepts->signed_at);
        $this->assertNotNull($accepts->signed_ip);

        $this->postRefusal($refuses->token)->assertRedirect();
        $refuses->refresh();
        $this->assertNotNull($refuses->rejected_at);
        $this->assertNotNull($refuses->rejected_ip);
        $this->assertNull($refuses->signed_at);

        $this->sign($withdraws);
        // sem NIF, ou com o NIF de outra pessoa, não retira (como no crédito, LF-252)
        $this->post(route('public.insurance-rgpd.withdraw', ['token' => $withdraws->token]))->assertSessionHasErrors('nif');
        $this->post(route('public.insurance-rgpd.withdraw', ['token' => $withdraws->token]), ['nif' => '200000002'])->assertSessionHasErrors('nif');
        $this->assertNull($withdraws->fresh()->rejected_at);
        $this->post(route('public.insurance-rgpd.withdraw', ['token' => $withdraws->token]), ['nif' => '200 000 001'])->assertRedirect()->assertSessionHasNoErrors();
        $withdraws->refresh();
        $this->assertNotNull($withdraws->signed_at);
        $this->assertNotNull($withdraws->rejected_at);
        $this->assertSame('withdrawn', $withdraws->state());

        // P3: só avisa; o estado da proposta fica e nada é apagado.
        Notification::assertSentTimes(InsuranceRgpdConsentRejectedNotification::class, 2);
        $this->assertSame($proposal->proposal_status_id, $proposal->fresh()->proposal_status_id);
        $this->assertSame(3, Policyholder::count() + InsuredPerson::count());

        // O IP e o user-agent nunca saem na serialização.
        $this->assertArrayNotHasKey('signed_ip', $accepts->toArray());

        // Repetir não duplica o aviso (idempotente).
        $this->postRefusal($refuses->token);
        Notification::assertSentTimes(InsuranceRgpdConsentRejectedNotification::class, 2);
    }

    // T6
    public function test_resend_is_refused_to_someone_who_already_signed_or_refused(): void
    {
        $proposal = $this->threePeople();
        // LF-1773: with a policy a refusal keeps today's behaviour (no cancellation, no erasure: InsuranceRgpdErasureTest).
        $this->makePolicyFor($proposal);
        $signed = $this->consentOf($proposal, 'Diana Primeira');
        $refused = $this->consentOf($proposal, 'Eduardo Segundo');
        $this->sign($signed);
        $this->postRefusal($refused->token);
        Notification::fake();

        $this->actingAs($this->consultant);
        foreach ([[$signed->insured_person_id, 'insured_person'], [$refused->insured_person_id, 'insured_person']] as [$id, $type]) {
            $this->postJson(route('proposal.insurance-rgpd.resend', ['id' => $proposal->id, 'type' => $type, 'personId' => $id]))->assertStatus(422);
        }
        Notification::assertNothingSent();

        // Um pendente reenvia.
        $pending = $this->consentOf($proposal, 'Tiago Tomador');
        $this->postJson(route('proposal.insurance-rgpd.resend', ['id' => $proposal->id, 'type' => 'policyholder', 'personId' => $pending->policyholder_id]))->assertOk();
        Notification::assertSentOnDemandTimes(InsuranceRgpdConsentRequestNotification::class, 1);
    }

    // T7
    public function test_resend_by_a_consultant_of_another_team_is_refused(): void
    {
        $proposal = $this->threePeople();
        $other = User::factory()->create(['can_access_insurance' => true]);
        $other->assignRole('Consultant');
        $holder = $this->consentOf($proposal, 'Tiago Tomador');

        $this->actingAs($other)
            ->postJson(route('proposal.insurance-rgpd.resend', ['id' => $proposal->id, 'type' => 'policyholder', 'personId' => $holder->policyholder_id]))
            ->assertStatus(403);
    }

    // T8
    public function test_reading_the_cc_is_refused_with_the_fixed_sentence_unless_this_person_signed(): void
    {
        $proposal = $this->threePeople();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $eduardo = $this->consentOf($proposal, 'Eduardo Segundo');

        // Pendente.
        $this->assertStringContainsString('ainda não assinou', InsuranceRgpdConsent::ocrRefusal($proposal, 'insured_person', (int) $diana->insured_person_id));

        // Assinado: passa.
        $this->sign($diana);
        $this->assertNull(InsuranceRgpdConsent::ocrRefusal($proposal, 'insured_person', (int) $diana->insured_person_id));

        // Outra pessoa recusa: a leitura fecha para todas (P3).
        $this->postRefusal($eduardo->token);
        $this->assertStringContainsString('recusado ou retirado', InsuranceRgpdConsent::ocrRefusal($proposal, 'insured_person', (int) $diana->insured_person_id));

        // Pessoa que não pertence à proposta: falha fechada.
        $this->assertNotNull(InsuranceRgpdConsent::ocrRefusal($proposal, 'insured_person', 999999));
    }

    // T8/T9 (rota)
    public function test_the_extract_route_answers_409_with_the_phrase_and_never_calls_the_provider(): void
    {
        config([
            'services.citizen_card.enabled' => true,
            'services.citizen_card.legal_approved' => true,
            'services.citizen_card.provider_approved' => true,
            'services.mida.azure.endpoint' => 'https://synthetic.invalid',
            'services.mida.azure.api_key' => 'synthetic-not-a-secret',
            'services.mida.azure.deployment' => 'synthetic',
        ]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $proposal = $this->threePeople();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $path = 'cc/'.$proposal->id.'-diana.jpg';
        Storage::disk('private')->put($path, 'x');
        $document = \App\Models\Document::create([
            'proposal_id' => $proposal->id, 'insured_person_id' => $diana->insured_person_id, 'name' => 'diana.jpg', 'path' => $path,
            'size' => 1, 'document_type' => 'cc', 'identity_document_type' => 'cc', 'document_side' => 'front', 'is_sensitive' => true,
        ]);

        $this->actingAs($this->consultant)
            ->postJson(route('proposal.insurance-cc-ocr.extract', ['id' => $proposal->id, 'type' => 'insured_person', 'personId' => $diana->insured_person_id, 'documentId' => $document->id]))
            ->assertStatus(409)
            ->assertJsonPath('reason', 'rgpd_consent');
    }

    // T10
    public function test_the_insurance_cc_route_does_not_open_a_credit_proposal(): void
    {
        DB::table('business_sectors')->insertOrIgnore(['id' => 2, 'name' => 'Financiamentos', 'slug' => 'fundings']);
        $credit = Proposal::create(['business_sector_id' => 2, 'creator_id' => $this->consultant->id, 'proposal_status_id' => (int) DB::table('proposal_statuses')->value('id')]);

        $this->actingAs($this->consultant)
            ->postJson(route('proposal.insurance-cc-ocr.extract', ['id' => $credit->id, 'type' => 'policyholder', 'personId' => 1, 'documentId' => 1]))
            ->assertNotFound();
        $this->actingAs($this->consultant)
            ->postJson(route('proposal.insurance-rgpd.resend', ['id' => $credit->id, 'type' => 'policyholder', 'personId' => 1]))
            ->assertNotFound();
    }

    // T11
    public function test_correcting_the_name_updates_the_person_and_its_twin_with_one_audit_row_per_field(): void
    {
        $proposal = $this->onePersonIsHolderAndInsured();
        $holder = Policyholder::firstOrFail();

        $response = $this->actingAs($this->consultant)->postJson(
            route('proposal.insurance-person.edit', ['id' => $proposal->id, 'type' => 'policyholder', 'personId' => $holder->id]),
            ['name' => 'Ana Tomadora Corrigida', 'birth_date' => '1981-02-03', 'reason' => 'erro de digitação no assistente']
        );

        $response->assertOk()->assertJsonPath('changed', ['name', 'birth_date'])->assertJsonStructure(['warning']);
        $this->assertSame('Ana Tomadora Corrigida', Policyholder::firstOrFail()->name);
        $this->assertSame('Ana Tomadora Corrigida', InsuredPerson::firstOrFail()->name);
        $this->assertSame('1981-02-03', InsuredPerson::firstOrFail()->getRawOriginal('birth_date'));
        $this->assertSame(2, DB::table('insurance_person_edits')->where('proposal_id', $proposal->id)->count());
        $this->assertSame('Ana Tomadora', DB::table('insurance_person_edits')->where('field', 'name')->value('old_value'));
        $this->assertSame('manual', DB::table('insurance_person_edits')->where('field', 'name')->value('source'));

        // O histórico diz quem e porquê, sem o valor.
        $history = DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->where('description', 'like', 'Nome corrigido%')->value('description');
        $this->assertStringContainsString('erro de digitação', $history);
        $this->assertStringNotContainsString('Ana Tomadora', $history);

        // Valores iguais: nada a corrigir.
        $this->actingAs($this->consultant)->postJson(
            route('proposal.insurance-person.edit', ['id' => $proposal->id, 'type' => 'policyholder', 'personId' => $holder->id]),
            ['name' => 'Ana Tomadora Corrigida', 'reason' => 'sem alteração']
        )->assertStatus(422);
    }

    // T12
    public function test_correcting_is_refused_with_a_policy_without_permission_or_without_a_reason(): void
    {
        $proposal = $this->threePeople();
        $holder = $this->consentOf($proposal, 'Tiago Tomador');
        $url = route('proposal.insurance-person.edit', ['id' => $proposal->id, 'type' => 'policyholder', 'personId' => $holder->policyholder_id]);

        // Sem motivo: 422.
        $this->actingAs($this->consultant)->postJson($url, ['name' => 'Outro Nome'])->assertStatus(422);

        // Sem permissão (consultor de outra equipa): 403.
        $other = User::factory()->create(['can_access_insurance' => true]);
        $other->assignRole('Consultant');
        $this->actingAs($other)->postJson($url, ['name' => 'Outro Nome', 'reason' => 'não devia'])->assertStatus(403);
        $this->assertSame('Tiago Tomador', Policyholder::firstOrFail()->name);

        // Com o interruptor da edição desligado: 404.
        config(['services.insurance_rgpd.person_edit_enabled' => false]);
        $this->actingAs($this->consultant)->postJson($url, ['name' => 'Outro Nome', 'reason' => 'desligado'])->assertNotFound();
        config(['services.insurance_rgpd.person_edit_enabled' => true]);

        // Com apólice: 403.
        $this->makePolicyFor($proposal);
        $this->actingAs($this->consultant)->postJson($url, ['name' => 'Outro Nome', 'reason' => 'tem apólice'])->assertStatus(403);
        $this->assertSame('Tiago Tomador', Policyholder::firstOrFail()->name);
    }

    // T13
    public function test_the_public_page_answers_404_without_data_for_an_unknown_or_superseded_token(): void
    {
        $this->get(route('public.insurance-rgpd.show', ['token' => str_repeat('z', 64)]))->assertNotFound();

        $proposal = $this->onePersonIsHolderAndInsured();
        $consent = InsuranceRgpdConsent::where('proposal_id', $proposal->id)->sole();
        $consent->update(['superseded_at' => now()]);

        $this->get(route('public.insurance-rgpd.show', ['token' => $consent->token]))->assertNotFound();
        $this->post(route('public.insurance-rgpd.accept', ['token' => $consent->token]), ['terms_accepted' => true])->assertNotFound();
    }

    public function test_the_detail_shows_states_and_hides_the_email_from_the_coordinator(): void
    {
        $proposal = $this->threePeople();
        $this->sign($this->consentOf($proposal, 'Diana Primeira'));

        $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('insuranceRgpd.people', 3)
            ->where('insuranceRgpd.people.1.state', 'signed')
            ->where('insuranceRgpd.people.0.state', 'sent')
            ->where('insuranceRgpd.people.0.can_resend', true));

        Role::findOrCreate('Coordinator', 'web');
        $coordinator = User::factory()->create(['can_access_insurance' => true]);
        $coordinator->assignRole('Coordinator');
        $this->actingAs($coordinator)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('insuranceRgpd.people.0.email', null)
            ->where('insuranceRgpd.people.0.name', null)
            ->where('insuranceRgpd.people.0.can_edit', false)
            ->where('insuranceRgpd.people.0.can_resend', false));
    }

    // revisão #1451 (t40 a2, HIGH): o histórico chega ao Coordenador sem os nomes das pessoas
    public function test_the_status_history_names_roles_never_people(): void
    {
        // enviados na emissão (sempre, LF-1773) + assinou + recusou + reenviado
        $proposal = $this->threePeople();
        // LF-1773: with a policy a refusal keeps today's behaviour (no cancellation, no erasure: InsuranceRgpdErasureTest).
        $this->makePolicyFor($proposal);
        $this->sign($this->consentOf($proposal, 'Diana Primeira'));
        $this->postRefusal($this->consentOf($proposal, 'Eduardo Segundo')->token)->assertRedirect();
        $this->actingAs($this->consultant)->postJson(route('proposal.insurance-rgpd.resend', ['id' => $proposal->id, 'type' => 'policyholder', 'personId' => Policyholder::firstOrFail()->id]))->assertOk();

        $lines = DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->pluck('description')->implode("\n");
        $this->assertStringContainsString('Pedidos de consentimento RGPD enviados (3)', $lines);
        $this->assertStringContainsString('1.ª pessoa segura assinou o consentimento RGPD', $lines);
        $this->assertStringContainsString('2.ª pessoa segura recusou o consentimento RGPD', $lines);
        $this->assertStringContainsString('Pedido de consentimento RGPD reenviado: Tomador', $lines);

        Role::findOrCreate('Coordinator', 'web');
        $coordinator = User::factory()->create(['can_access_insurance' => true]);
        $coordinator->assignRole('Coordinator');
        $history = null;
        $this->actingAs($coordinator)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertOk()->assertInertia(function (AssertableInertia $page) use (&$history) {
                $history = json_encode($page->toArray()['props']['statusHistory'] ?? null, JSON_UNESCAPED_UNICODE);
            });
        $this->assertStringContainsString('assinou o consentimento RGPD', $history, 'premissa: o histórico chega ao Coordenador');
        foreach (['Tiago Tomador', 'Diana Primeira', 'Eduardo Segundo'] as $name) {
            $this->assertStringNotContainsString($name, $lines, $name);
            $this->assertStringNotContainsString($name, $history, $name);
        }
    }

    public function test_deleting_the_proposal_removes_its_consents_and_edits_without_relying_on_cascade(): void
    {
        $proposal = $this->threePeople();
        DB::table('insurance_person_edits')->insert(['proposal_id' => $proposal->id, 'person_type' => 'policyholder', 'person_id' => 1, 'field' => 'name', 'old_value' => 'a', 'new_value' => 'b', 'source' => 'manual', 'reason' => 'teste', 'created_at' => now()]);
        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');

        // sem as FKs (o dev é MyISAM): só os deletes explícitos do controller limpam
        Schema::disableForeignKeyConstraints();
        try {
            $this->actingAs($ceo)->delete(route('proposal.delete-insurance', ['id' => $proposal->id]));
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        $this->assertSame(0, InsuranceRgpdConsent::count());
        $this->assertSame(0, DB::table('insurance_person_edits')->count());
    }

    // revisão t44: «ao criador e ao responsável»
    public function test_a_refusal_notifies_the_creator_and_the_assigned_responsible(): void
    {
        $proposal = $this->threePeople();
        $assigned = User::factory()->create(['can_access_insurance' => true]);
        $assigned->assignRole('Consultant');
        $proposal->forceFill(['assigned_id' => $assigned->id])->save();

        $this->postRefusal($this->consentOf($proposal, 'Eduardo Segundo')->token)->assertRedirect();

        Notification::assertSentTo($this->consultant, InsuranceRgpdConsentRejectedNotification::class);
        Notification::assertSentTo($assigned, InsuranceRgpdConsentRejectedNotification::class);
    }

    // validação #1451 (1, 10b): quem trata os dados no seguro é o agente de seguros; a data em dd/mm/aaaa
    public function test_the_public_page_names_the_insurance_agent_and_shows_the_birth_date_as_dd_mm_yyyy(): void
    {
        $proposal = $this->onePersonIsHolderAndInsured();
        $consent = InsuranceRgpdConsent::where('proposal_id', $proposal->id)->sole();

        $this->get(route('public.insurance-rgpd.show', ['token' => $consent->token]))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entity', 'GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA')
            ->where('data.birth_date', '01/01/1980'));
    }

    // validação #1451 (2): um email que o assistente deixa passar mas que não é válido
    public function test_a_person_with_an_invalid_email_reads_email_invalid_on_the_detail(): void
    {
        $steps = [
            'proposal.policyholder-question' => ['is_first_insured' => false],
            'proposal.policyholder' => $this->person('Tiago Tomador', '200000001') + ['entity_type' => 'singular'],
            'proposal.first-insured-person' => ['email' => 'cliente@exemplo'] + $this->person('Diana Primeira', '200000002'),
        ];

        $proposal = $this->submit($steps);

        $consent = $this->consentOf($proposal, 'Diana Primeira');
        $this->assertNull($consent->sent_at);
        $this->assertSame('cliente@exemplo', $consent->client_email);
        $this->assertSame('email_invalid', $consent->state());

        $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('insuranceRgpd.people.1.state', 'email_invalid')
            ->where('insuranceRgpd.people.1.can_resend', false)
            ->where('insuranceRgpd.people.0.state', 'sent')
            ->where('insuranceRgpd.people.0.sent_at', fn ($at) => (bool) preg_match('#^\d{2}/\d{2}/\d{4}, \d{2}:\d{2}$#', (string) $at)));

        $this->actingAs($this->consultant)
            ->postJson(route('proposal.insurance-rgpd.resend', ['id' => $proposal->id, 'type' => 'insured_person', 'personId' => $consent->insured_person_id]))
            ->assertStatus(422)->assertJsonPath('message', 'O pedido não saiu: o email da pessoa é inválido. Corrija o email da pessoa e reenvie.');
    }

    // validação #1451 (3): o link pendente mostra o nome corrigido
    public function test_correcting_the_name_of_a_pending_person_updates_the_public_page_but_never_a_signed_one(): void
    {
        $proposal = $this->threePeople();
        $pending = $this->consentOf($proposal, 'Tiago Tomador');
        $signed = $this->consentOf($proposal, 'Diana Primeira');
        $this->sign($signed);

        $edit = fn (string $type, int $id, string $name) => $this->actingAs($this->consultant)->postJson(
            route('proposal.insurance-person.edit', ['id' => $proposal->id, 'type' => $type, 'personId' => $id]),
            ['name' => $name, 'reason' => 'nome corrigido pelo cliente']
        )->assertOk();
        $edit('policyholder', $pending->policyholder_id, 'Tiago Tomador Corrigido');
        $edit('insured_person', $signed->insured_person_id, 'Diana Primeira Corrigida');

        $this->get(route('public.insurance-rgpd.show', ['token' => $pending->token]))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('clientName', 'Tiago Tomador Corrigido')
            ->where('data.name', 'Tiago Tomador Corrigido'));
        // A prova assinada fica com o nome que a pessoa assinou.
        $this->assertSame('Diana Primeira', $signed->fresh()->client_name);
    }

    // validação #1451 (5): só as maiúsculas mudam
    public function test_a_capitalisation_only_correction_is_saved(): void
    {
        $proposal = $this->submit([
            'proposal.policyholder-question' => ['is_first_insured' => true],
            'proposal.first-insured-person' => $this->person('cliente nome antigo', '100000001'),
        ]);
        $holder = Policyholder::firstOrFail();

        $this->actingAs($this->consultant)->postJson(
            route('proposal.insurance-person.edit', ['id' => $proposal->id, 'type' => 'policyholder', 'personId' => $holder->id]),
            ['name' => 'Cliente  Nome Antigo ', 'reason' => 'maiúsculas']
        )->assertOk()->assertJsonPath('changed', ['name']);

        $this->assertSame('Cliente Nome Antigo', $holder->fresh()->name);
        $this->assertSame('Cliente Nome Antigo', InsuredPerson::firstOrFail()->name);
    }

    // validação #1451 (6): as propostas de seguro novas não têm `number`
    public function test_the_refusal_notice_names_the_proposal_by_its_id_when_it_has_no_number(): void
    {
        $proposal = $this->threePeople();
        // LF-1773: with a policy a refusal keeps today's behaviour (no cancellation, no erasure: InsuranceRgpdErasureTest).
        $this->makePolicyFor($proposal);
        $proposal->forceFill(['number' => null])->save();

        $this->postRefusal($this->consentOf($proposal, 'Eduardo Segundo')->token)->assertRedirect();

        Notification::assertSentTo($this->consultant, InsuranceRgpdConsentRejectedNotification::class, function ($notification) use ($proposal) {
            $this->assertSame('Seguros: Eduardo Segundo recusou o consentimento RGPD — Proposta Nº '.$proposal->id, $notification->logSubject());

            return true;
        });
    }

    // validação #1451 (7): em modo de treino nada é enviado
    public function test_in_training_mode_the_wizard_block_says_no_request_is_sent(): void
    {
        Role::findOrCreate('Trainee', 'web');
        $trainee = User::factory()->create(['can_access_insurance' => true]);
        $trainee->assignRole('Trainee');
        $steps = [
            'proposal.business-sector' => ['business_sector' => 1],
            'proposal.insurance-type' => ['insurance' => 4],
            'proposal.policyholder-question' => ['is_first_insured' => true],
            'proposal.first-insured-person' => $this->person('Ana Tomadora', '100000001'),
        ];
        $visit = fn (User $user) => $this->actingAs($user)
            ->withSession(['proposal' => ['steps' => $steps, 'current_route' => 'proposal.full-life-insurance-step-1']])
            ->get(route('proposal.insurance-cc-upload'));

        $visit($trainee)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('rgpdConsent.mock', true)->has('rgpdConsent.people', 1));
        $visit($this->consultant)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('rgpdConsent.mock', false));
    }

    // validação #1451 (A): sem ecrã para corrigir o email depois de submeter, o
    // assistente de seguro recusa um email que o pedido não consegue usar.
    public function test_the_insurance_person_steps_refuse_an_email_without_a_dot_in_the_domain(): void
    {
        $this->actingAs($this->consultant)->withSession(['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 1],
                'proposal.insurance-type' => ['insurance' => 4],
                'proposal.policyholder-question' => ['is_first_insured' => false],
            ],
            'current_route' => 'proposal.policyholder-question',
            'previous_route' => 'proposal.insurance-type',
        ]]);

        $this->get(route('proposal.policyholder'))->assertOk();
        $holder = $this->person('Tiago Tomador', '200000001') + ['entity_type' => 'singular', 'resides_in_portugal' => 1];
        $this->post(route('proposal.policyholder-post'), ['email' => 'x@exemplo'] + $holder)
            ->assertSessionHasErrors(['email' => 'O email deve ser um endereço de email válido.']);
        $this->post(route('proposal.policyholder-post'), $holder)->assertSessionHasNoErrors();

        $this->get(route('proposal.first-insured-person'))->assertOk();
        $insured = $this->person('Diana Primeira', '200000002') + [
            'resides_in_portugal' => 1, 'weight' => 70, 'height' => 170, 'health_issues' => 'Nenhum',
            'family_relationship_id' => 1, 'add_new_insured_person' => 0,
        ];
        $this->post(route('proposal.first-insured-person-post'), ['email' => 'x@exemplo'] + $insured)
            ->assertSessionHasErrors(['email' => 'O email deve ser um endereço de email válido.']);
        $this->post(route('proposal.first-insured-person-post'), $insured)->assertSessionHasNoErrors();
    }

    // ---- LF-1773 addendum: the emission wizard's CC reading on the page, card and email ----

    private function markCcRead(InsuranceRgpdConsent $consent): void
    {
        $consent->forceFill(['emission_cc_read_at' => \Carbon\Carbon::create(2026, 11, 19, 10, 0, 0, 'Europe/Lisbon'), 'emission_cc_read_by' => $this->consultant->id])->save();
    }

    public function test_the_page_of_a_person_whose_cc_was_read_says_so_and_the_others_stay_as_before(): void
    {
        $this->consultant->forceFill(['name' => 'Rui Consultor'])->save();
        $proposal = $this->threePeople();
        $holder = $this->consentOf($proposal, 'Tiago Tomador');
        $this->markCcRead($holder);

        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('ccRead', ['date' => '19/11/2026', 'consultant' => 'Rui Consultor', 'copyKept' => false]));
        // A CC copy uploaded in the wizard for this person: the page says it stays with the proposal.
        DB::table('documents')->insert(['name' => 'cc.jpg', 'path' => 'documents/cc/x.jpg', 'size' => 1, 'proposal_id' => $proposal->id, 'policyholder_id' => $holder->policyholder_id, 'document_type' => 'cc', 'created_at' => now(), 'updated_at' => now()]);
        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('ccRead.copyKept', true));
        $this->get(route('public.insurance-rgpd.show', ['token' => $this->consentOf($proposal, 'Diana Primeira')->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('ccRead', null));

        // Refused: the page keeps the date (for «a leitura feita a …»), never the consultant.
        $this->postRefusal($holder->token)->assertRedirect();
        $this->get(route('public.insurance-rgpd.show', ['token' => $holder->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'rejected')->where('ccRead.date', '19/11/2026')->where('ccRead.consultant', null));
    }

    public function test_the_refusal_email_adds_the_read_line_only_for_a_person_whose_cc_was_read(): void
    {
        $this->consultant->forceFill(['name' => 'Rui Consultor'])->save();
        $proposal = $this->threePeople();
        // LF-1773: with a policy a refusal keeps today's behaviour (no cancellation, no erasure: InsuranceRgpdErasureTest).
        $this->makePolicyFor($proposal);
        $holder = $this->consentOf($proposal, 'Tiago Tomador');
        $this->markCcRead($holder);

        $this->postRefusal($holder->token)->assertRedirect();
        $this->postRefusal($this->consentOf($proposal, 'Diana Primeira')->token)->assertRedirect();

        $sent = Notification::sent($this->consultant, InsuranceRgpdConsentRejectedNotification::class)->map(fn ($n) => $n->logData());
        $render = fn (array $data) => view('emails.notifications.insurance-rgpd-consent-rejected', ['data' => $data, 'relatedModel' => null, 'notifiable' => null])->render();
        $tiago = $sent->firstWhere('client_name', 'Tiago Tomador');
        $diana = $sent->firstWhere('client_name', 'Diana Primeira');
        $this->assertStringContainsString('O CC desta pessoa foi lido automaticamente na emissão a 19/11/2026 (autorização declarada por Rui Consultor).', $render($tiago));
        $this->assertNull($diana['emission_cc_read']);
        $this->assertStringNotContainsString('lido automaticamente na emissão', $render($diana));
    }

    public function test_the_staff_card_shows_the_read_and_the_coordinator_sees_no_names(): void
    {
        $this->consultant->forceFill(['name' => 'Rui Consultor'])->save();
        $proposal = $this->threePeople();
        $this->markCcRead($this->consentOf($proposal, 'Tiago Tomador'));

        $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('insuranceRgpd.people.0.emission_cc_read', ['date' => '19/11/2026', 'consultant' => 'Rui Consultor'])
            ->where('insuranceRgpd.people.1.emission_cc_read', null));

        Role::findOrCreate('Coordinator', 'web');
        $coordinator = User::factory()->create(['can_access_insurance' => true]);
        $coordinator->assignRole('Coordinator');
        $this->actingAs($coordinator)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('insuranceRgpd.people.0.emission_cc_read', ['date' => null, 'consultant' => null]));
    }

    // LF-101106 — the page learns whether the policy is in force; `hasPolicy` stays «any policy row».
    public function test_the_page_tells_an_active_policy_from_an_annulled_one(): void
    {
        $proposal = $this->threePeople();
        $token = $this->consentOf($proposal, 'Diana Primeira')->token;
        $props = fn (bool $has, bool $active) => $this->get(route('public.insurance-rgpd.show', ['token' => $token]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hasPolicy', $has)->where('policyActive', $active));

        $props(false, false);
        $this->makePolicyFor($proposal);
        $props(true, true);
        DB::table('policies')->where('proposal_id', $proposal->id)->update(['cancel_date' => '2026-11-20']);
        $props(true, false);
    }

    // LF-101106 — «Reenviar pedido» after issue: the insured person reads about managing the policy.
    public function test_the_insured_persons_request_speaks_of_the_policy_once_it_is_issued(): void
    {
        $proposal = $this->threePeople();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $proposalText = 'Para analisarmos e emitirmos a sua proposta de seguro (Seguro de Vida Pleno), precisamos da sua autorização para tratar os seus dados pessoais.';
        $policyText = 'Para gerirmos a sua apólice de seguro (Seguro de Vida Pleno) junto da seguradora, precisamos da sua autorização para tratar os seus dados pessoais.';

        // On submit, no policy yet: as before.
        Notification::assertSentOnDemand(InsuranceRgpdConsentRequestNotification::class, fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === $diana->client_email
            && str_contains($this->mailText($n, $notifiable), $proposalText)
            && ! str_contains($this->mailText($n, $notifiable), 'apólice'));

        foreach (['active' => null, 'annulled' => '2026-11-20'] as $case => $cancelDate) {
            DB::table('policies')->where('proposal_id', $proposal->id)->delete();
            $this->makePolicyFor($proposal);
            DB::table('policies')->where('proposal_id', $proposal->id)->update(['cancel_date' => $cancelDate]);
            Notification::fake();

            $this->actingAs($this->consultant)
                ->postJson(route('proposal.insurance-rgpd.resend', ['id' => $proposal->id, 'type' => 'insured_person', 'personId' => $diana->insured_person_id]))
                ->assertOk();

            Notification::assertSentOnDemandTimes(InsuranceRgpdConsentRequestNotification::class, 1);
            Notification::assertSentOnDemand(InsuranceRgpdConsentRequestNotification::class, function ($n, $c, $notifiable) use ($diana, $policyText, $case) {
                $text = $this->mailText($n, $notifiable);
                $this->assertStringContainsString($policyText, $text, $case);
                $this->assertStringNotContainsString('proposta', $text, $case);
                $this->assertStringContainsString('Precisamos da sua autorização para tratar os seus dados na apólice de seguro.', $text, "{$case}: the preheader");

                return $notifiable->routes['mail'] === $diana->client_email;
            });
        }
    }

    /** The rendered email as one line of text (tags dropped, spaces collapsed). */
    private function mailText($notification, $notifiable): string
    {
        $html = (string) $notification->toMail($notifiable)->render();

        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    // LF-100389: the reply and the history line follow the button (rgpdSendLabel):
    // «enviado» while no request went out for that person, «reenviado» once one did.
    public function test_the_first_request_answers_sent_and_a_later_one_resent(): void
    {
        $proposal = $this->threePeople();
        $holder = $this->consentOf($proposal, 'Tiago Tomador');
        $eduardo = $this->consentOf($proposal, 'Eduardo Segundo');
        // Never went out: the holder's request is «Por enviar» (pending), Eduardo has none at all.
        $holder->forceFill(['sent_at' => null])->save();
        InsuranceRgpdConsent::where('proposal_id', $proposal->id)->where('insured_person_id', $eduardo->insured_person_id)->delete();
        $resend = fn (string $type, int $id) => $this->postJson(route('proposal.insurance-rgpd.resend', ['id' => $proposal->id, 'type' => $type, 'personId' => $id]));

        $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->where('insuranceRgpd.people.0.state', 'pending')
                ->where('insuranceRgpd.people.2.state', 'none'));

        $resend('policyholder', $holder->policyholder_id)->assertOk()->assertExactJson(['message' => 'Pedido de consentimento enviado.']);
        $resend('insured_person', $eduardo->insured_person_id)->assertOk()->assertExactJson(['message' => 'Pedido de consentimento enviado.']);
        // Now it went out: the same button reads «Reenviar pedido».
        $resend('policyholder', $holder->policyholder_id)->assertOk()->assertExactJson(['message' => 'Pedido de consentimento reenviado.']);

        $lines = DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->orderBy('id')->pluck('description')
            ->filter(fn ($l) => str_starts_with($l, 'Pedido de consentimento RGPD'))->values()->all();
        $this->assertSame([
            'Pedido de consentimento RGPD enviado: Tomador',
            'Pedido de consentimento RGPD enviado: 2.ª pessoa segura',
            'Pedido de consentimento RGPD reenviado: Tomador',
        ], $lines);
    }

    private function makePolicyFor(Proposal $proposal): void
    {
        $proposal->loadProposalDetails();
        \App\Models\Policy::unguard();
        DB::table('policy_statuses')->insertOrIgnore(['id' => 1, 'name' => 'Ativa', 'slug' => 'active-lf1113']);
        \App\Models\Policy::create([
            'proposal_id' => $proposal->id, 'number' => 'LF1113-TEST', 'user_id' => $this->consultant->id,
            'start_date' => now()->toDateString(), 'base_api' => 0, 'complementary_api' => 0,
            'taxpayer_number' => '200000001', 'insurance_type_id' => 4, 'policy_status_id' => 1,
        ]);
        \App\Models\Policy::reguard();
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
