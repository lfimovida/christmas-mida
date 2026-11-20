<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\InsuranceRgpdConsent;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-101110 (Ricardo 20/11/2026) — on an insurance proposal's review page a person
 * whose identity document is a passport can be given a Cartão de Cidadão: the CC
 * (front and back) is stored next to the passport, which stays; the person's own
 * document type becomes CC (the client RGPD page then names it and shows the reading
 * notice); «Ler dados do CC» is available as soon as the CC front exists for a signed
 * person; the review payload keeps both documents, each as what it is.
 * Synthetic data; the reading model is never called.
 */
class InsuranceReviewCcNextToPassportTest extends TestCase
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
        DB::table('insurance_types')->insertOrIgnore(['id' => 4, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'vida-pleno-lf101110', 'rv_code' => 'RV04']);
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
            'address' => 'Rua de Teste 1', 'zip_code' => '1000-001', 'identity_document_type' => 'passport', 'citizen_card' => "P{$nif}",
            'citizen_card_expiration' => '2030-01-01', 'birth_date' => '1980-01-01', 'place_of_birth' => 'Lisboa',
            'citizenship' => 'Brasileira', 'gender' => 1, 'marital_status' => 'Solteiro', 'profession' => 'Teste',
        ];
    }

    /** Holder Tiago + insured Diana, both registered with a passport; or Tiago is also the 1st insured person. */
    private function proposal(bool $holderIsFirstInsured = false): Proposal
    {
        $people = $holderIsFirstInsured
            ? [
                'proposal.policyholder-question' => ['is_first_insured' => true],
                'proposal.first-insured-person' => $this->person('Tiago Tomador', '200000001'),
                'proposal.second-insured-person' => $this->person('Diana Segunda', '200000002'),
            ]
            : [
                'proposal.policyholder-question' => ['is_first_insured' => false],
                'proposal.policyholder' => $this->person('Tiago Tomador', '200000001') + ['entity_type' => 'singular'],
                'proposal.first-insured-person' => $this->person('Diana Primeira', '200000002'),
            ];

        $this->actingAs($this->consultant)->withSession(['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 1],
                'proposal.insurance-type' => ['insurance' => 4],
            ] + $people + [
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

    private function sign(InsuranceRgpdConsent $consent): void
    {
        $this->post(route('public.insurance-rgpd.accept', ['token' => $consent->token]), ['terms_accepted' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($consent->fresh()->signed_at, 'premise: signed as a passport holder');
    }

    /** The passport the wizard stored for the person (side single, as storeIdentityDocument writes it). */
    private function passport(Proposal $proposal, InsuranceRgpdConsent $consent): Document
    {
        $path = 'proposals/'.$proposal->id.'/passport-'.$consent->id.'.pdf';
        Storage::disk('private')->put($path, 'passport');

        return Document::create([
            'proposal_id' => $proposal->id, 'insured_person_id' => $consent->insured_person_id, 'policyholder_id' => $consent->policyholder_id,
            'name' => 'passaporte.pdf', 'path' => $path, 'size' => 8, 'document_type' => 'cc', 'identity_document_type' => 'passport',
            'document_side' => 'single', 'cc_side' => null, 'is_sensitive' => true, 'encrypted' => false,
        ]);
    }

    private function upload(User $user, Proposal $proposal, string $titularType, int $titularId, string $side, string $documentType = 'cc')
    {
        return $this->actingAs($user)->post(route('proposals.cc-documents.upload', ['proposalId' => $proposal->id]), [
            'file' => UploadedFile::fake()->create("{$documentType}-{$side}.jpg", 20, 'image/jpeg'),
            'titular_type' => $titularType, 'titular_id' => $titularId, 'document_type' => $documentType, 'side' => $side,
        ]);
    }

    /** The review page props, as the consultant who created the proposal sees them. */
    private function review(Proposal $proposal): array
    {
        $props = null;
        $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$props) {
                $props = $page->toArray()['props'];
            });
        auth()->logout();

        return $props;
    }

    /** The «Consentimento RGPD» card's row of one person, from the review page. */
    private function staffRow(Proposal $proposal, string $name): array
    {
        return collect($this->review($proposal)['insuranceRgpd']['people'])->firstWhere('name', $name);
    }

    private function publicPage(InsuranceRgpdConsent $consent, string $documents, bool $readable): void
    {
        $this->get(route('public.insurance-rgpd.show', ['token' => $consent->token]))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('data.documents', $documents)->where('ccReadable', $readable));
    }

    private function ccRows(Proposal $proposal, string $column, int $personId)
    {
        return Document::where('proposal_id', $proposal->id)->where($column, $personId)
            ->where('identity_document_type', 'cc')->whereNull('purged_at')->orderBy('id')->get();
    }

    private function assertPassportKept(Document $passport): void
    {
        $fresh = $passport->fresh();
        $this->assertNotNull($fresh, 'the passport row is kept');
        $this->assertNull($fresh->purged_at, 'the passport is not purged');
        $this->assertSame('passport', $fresh->identity_document_type);
        $this->assertSame('single', $fresh->document_side);
        $this->assertSame($passport->path, $fresh->path, 'the passport file is not replaced');
        $this->assertTrue(Storage::disk('private')->exists($passport->path), 'the passport file is still on disk');
    }

    public function test_a_cc_uploaded_for_an_insured_person_with_a_passport_is_stored_next_to_it_and_unlocks_the_reading(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $passport = $this->passport($proposal, $diana);
        $this->assertSame('passport', DB::table('insured_people')->where('id', $diana->insured_person_id)->value('identity_document_type'), 'premise: registered with a passport');
        $this->sign($diana);

        // Before: a passport only — no reading, the client page names the passport.
        $row = $this->staffRow($proposal, 'Diana Primeira');
        $this->assertFalse($row['can_read_cc']);
        $this->assertNull($row['cc_document_id']);
        $this->publicPage($diana, 'Passaporte', false);
        $before = $this->review($proposal)['titularsForCC'][1];
        $this->assertSame('passport', $before['identity_document_type']);
        $this->assertSame($passport->id, $before['front']['id']);
        $this->assertNull($before['cc'], 'no CC yet: the page offers «Carregar Cartão de Cidadão»');

        // The front alone is enough for the reading.
        $this->upload($this->consultant, $proposal, 'insured_person', $diana->insured_person_id, 'front')->assertSessionHasNoErrors();
        $front = $this->ccRows($proposal, 'insured_person_id', $diana->insured_person_id)->sole();
        $this->assertSame('front', $front->document_side);
        $this->assertPassportKept($passport);
        $this->assertSame('cc', DB::table('insured_people')->where('id', $diana->insured_person_id)->value('identity_document_type'), 'the person\'s own document is now the CC');

        $row = $this->staffRow($proposal, 'Diana Primeira');
        $this->assertSame($front->id, $row['cc_document_id'], 'the card picks the CC front, not the passport');
        $this->assertTrue($row['can_read_cc'], '«Ler dados do CC» available with the consent signed as a passport holder');
        $this->publicPage($diana, 'Cartão de Cidadão', true);

        // Then the back: both CC sides next to the passport.
        $this->upload($this->consultant, $proposal, 'insured_person', $diana->insured_person_id, 'back')->assertSessionHasNoErrors();
        $cc = $this->ccRows($proposal, 'insured_person_id', $diana->insured_person_id);
        $this->assertSame(['front', 'back'], $cc->pluck('document_side')->all());
        $this->assertPassportKept($passport);

        $props = $this->review($proposal);
        // Edit view: the passport in its own slot, the CC with its front and back.
        $titular = $props['titularsForCC'][1];
        $this->assertSame([$diana->insured_person_id, 'insured_person', 'passport'], [$titular['id'], $titular['type'], $titular['identity_document_type']]);
        $this->assertSame($passport->id, $titular['front']['id']);
        $this->assertNull($titular['back']);
        $this->assertSame($cc[0]->id, $titular['cc']['front']['id']);
        $this->assertSame($cc[1]->id, $titular['cc']['back']['id']);
        $this->assertSame(route('documents.cc.view', $cc[0]->id), $titular['cc']['front']['view_url']);
        // Read-only view: every document of the person, each with its own type and side.
        $group = collect($props['ccDocuments'])->firstWhere('titular_id', $diana->insured_person_id);
        $this->assertSame(
            [[$passport->id, 'passport', 'single'], [$cc[0]->id, 'cc', 'front'], [$cc[1]->id, 'cc', 'back']],
            collect($group['documents'])->map(fn ($d) => [$d['id'], $d['identity_document_type'], $d['document_side']])->all(),
        );
    }

    public function test_a_cc_uploaded_for_a_policyholder_with_a_passport_does_the_same(): void
    {
        $proposal = $this->proposal();
        $tiago = $this->consentOf($proposal, 'Tiago Tomador');
        $passport = $this->passport($proposal, $tiago);
        $this->sign($tiago);
        $this->assertFalse($this->staffRow($proposal, 'Tiago Tomador')['can_read_cc']);
        $this->publicPage($tiago, 'Passaporte', false);

        $this->upload($this->consultant, $proposal, 'policyholder', $tiago->policyholder_id, 'front')->assertSessionHasNoErrors();
        $this->upload($this->consultant, $proposal, 'policyholder', $tiago->policyholder_id, 'back')->assertSessionHasNoErrors();

        $cc = $this->ccRows($proposal, 'policyholder_id', $tiago->policyholder_id);
        $this->assertSame(['front', 'back'], $cc->pluck('document_side')->all());
        $this->assertPassportKept($passport);
        $this->assertSame('cc', DB::table('policyholders')->where('id', $tiago->policyholder_id)->value('identity_document_type'));
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $this->assertSame('passport', DB::table('insured_people')->where('id', $diana->insured_person_id)->value('identity_document_type'), 'the other person is untouched');

        $row = $this->staffRow($proposal, 'Tiago Tomador');
        $this->assertSame($cc[0]->id, $row['cc_document_id']);
        $this->assertTrue($row['can_read_cc']);
        $this->publicPage($tiago, 'Cartão de Cidadão', true);

        $props = $this->review($proposal);
        $titular = $props['titularsForCC'][0];
        $this->assertSame(['policyholder', 'passport', $passport->id], [$titular['type'], $titular['identity_document_type'], $titular['front']['id']]);
        $this->assertSame([$cc[0]->id, $cc[1]->id], [$titular['cc']['front']['id'], $titular['cc']['back']['id']]);
        $group = collect($props['ccDocuments'])->firstWhere('titular_type', 'policyholder');
        $this->assertSame([$passport->id, $cc[0]->id, $cc[1]->id], collect($group['documents'])->pluck('id')->all());
    }

    public function test_a_holder_who_is_the_first_insured_person_gets_the_cc_on_both_of_her_records(): void
    {
        $proposal = $this->proposal(holderIsFirstInsured: true);
        $tiago = $this->consentOf($proposal, 'Tiago Tomador');
        $twinId = $proposal->proposalDetails->insuredPeople()->orderBy('id')->value('id');
        $this->assertSame('passport', DB::table('insured_people')->where('id', $twinId)->value('identity_document_type'), 'premise');

        $this->upload($this->consultant, $proposal, 'policyholder', $tiago->policyholder_id, 'front')->assertSessionHasNoErrors();

        $this->assertSame('cc', DB::table('policyholders')->where('id', $tiago->policyholder_id)->value('identity_document_type'));
        $this->assertSame('cc', DB::table('insured_people')->where('id', $twinId)->value('identity_document_type'));
        $second = $this->consentOf($proposal, 'Diana Segunda');
        $this->assertSame('passport', DB::table('insured_people')->where('id', $second->insured_person_id)->value('identity_document_type'), 'the 2nd insured person is untouched');
    }

    public function test_a_cc_back_alone_leaves_the_person_a_passport_holder_until_the_front_is_stored(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $passport = $this->passport($proposal, $diana);
        $this->sign($diana);

        $this->upload($this->consultant, $proposal, 'insured_person', $diana->insured_person_id, 'back')->assertSessionHasNoErrors();

        $this->assertSame(['back'], $this->ccRows($proposal, 'insured_person_id', $diana->insured_person_id)->pluck('document_side')->all(), 'premise: the back is stored');
        $this->assertSame('passport', DB::table('insured_people')->where('id', $diana->insured_person_id)->value('identity_document_type'), 'a back alone does not make her a CC holder');
        $this->publicPage($diana, 'Passaporte', false);
        $this->assertPassportKept($passport);

        $this->upload($this->consultant, $proposal, 'insured_person', $diana->insured_person_id, 'front')->assertSessionHasNoErrors();

        $this->assertSame('cc', DB::table('insured_people')->where('id', $diana->insured_person_id)->value('identity_document_type'));
        $this->publicPage($diana, 'Cartão de Cidadão', true);
    }

    public function test_a_cc_front_that_fails_to_store_leaves_the_type_unchanged(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $passport = $this->passport($proposal, $diana);
        // The private disk refuses the write: storeIdentityDocument throws.
        $disk = \Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class)->shouldIgnoreMissing();
        $disk->shouldReceive('put')->andReturn(false);
        Storage::set(\App\Services\DocumentStorageService::DISK, $disk);

        $this->upload($this->consultant, $proposal, 'insured_person', $diana->insured_person_id, 'front')->assertStatus(500)->assertJsonPath('success', false);

        $this->assertCount(0, $this->ccRows($proposal, 'insured_person_id', $diana->insured_person_id));
        $this->assertSame('passport', DB::table('insured_people')->where('id', $diana->insured_person_id)->value('identity_document_type'), 'a failed store does not flip the type');
        $this->assertNotNull($passport->fresh());
    }

    public function test_a_file_of_another_type_is_refused_for_its_format_and_a_large_one_for_its_size(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $post = fn (UploadedFile $file) => $this->actingAs($this->consultant)->post(route('proposals.cc-documents.upload', ['proposalId' => $proposal->id]), [
            'file' => $file, 'titular_type' => 'insured_person', 'titular_id' => $diana->insured_person_id, 'document_type' => 'cc', 'side' => 'front',
        ]);

        // A text file named .pdf: the content is not a PDF (a real upload, so its content is sniffed).
        $text = tempnam(sys_get_temp_dir(), 'lf101110');
        file_put_contents($text, 'isto é texto, não um PDF');
        $post(new UploadedFile($text, 'cartao.pdf', 'application/pdf', null, true))
            ->assertSessionHasErrors(['file' => 'Formato não aceite: carregue uma imagem JPG ou PNG, ou um PDF.']);
        // Over 16 MB: the size message stays.
        $post(UploadedFile::fake()->create('grande.pdf', 17000, 'application/pdf'))
            ->assertSessionHasErrors(['file' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.']);

        $this->assertCount(0, $this->ccRows($proposal, 'insured_person_id', $diana->insured_person_id));
        $this->assertSame('passport', DB::table('insured_people')->where('id', $diana->insured_person_id)->value('identity_document_type'));
    }

    public function test_replacing_the_passport_keeps_the_cc_and_the_cc_type(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $passport = $this->passport($proposal, $diana);
        $this->upload($this->consultant, $proposal, 'insured_person', $diana->insured_person_id, 'front')->assertSessionHasNoErrors();
        $front = $this->ccRows($proposal, 'insured_person_id', $diana->insured_person_id)->sole();

        // «Substituir ficheiro» on the passport.
        $this->upload($this->consultant, $proposal, 'insured_person', $diana->insured_person_id, 'single', 'passport')->assertSessionHasNoErrors();

        $this->assertSame($passport->id, Document::where('insured_person_id', $diana->insured_person_id)->where('identity_document_type', 'passport')->sole()->id, 'the passport row is replaced in place');
        $this->assertNotSame($passport->path, $passport->fresh()->path);
        $this->assertSame($front->id, $this->ccRows($proposal, 'insured_person_id', $diana->insured_person_id)->sole()->id, 'the CC stays');
        $this->assertSame('cc', DB::table('insured_people')->where('id', $diana->insured_person_id)->value('identity_document_type'));
    }

    public function test_a_profile_without_access_is_refused_and_nothing_changes(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $passport = $this->passport($proposal, $diana);
        $stranger = User::factory()->create(['can_access_insurance' => true]);
        $stranger->assignRole('Consultant');

        $response = $this->upload($stranger, $proposal, 'insured_person', $diana->insured_person_id, 'front');

        $this->assertContains($response->status(), [403, 404], 'refused by IdentityDocumentAccess');
        $this->assertCount(0, $this->ccRows($proposal, 'insured_person_id', $diana->insured_person_id));
        $this->assertPassportKept($passport);
        $this->assertSame('passport', DB::table('insured_people')->where('id', $diana->insured_person_id)->value('identity_document_type'));
    }

    public function test_a_credit_account_holder_keeps_the_type_of_the_last_new_document(): void
    {
        DB::table('business_sectors')->insertOrIgnore(['id' => 2, 'name' => 'Financiamentos', 'slug' => 'fundings']);
        $statusId = DB::table('proposal_statuses')->insertGetId(['name' => 'Pendente de Validação', 'slug' => 'funding-pending-validation', 'business_sector_id' => 2]);
        $proposal = new Proposal();
        $proposal->forceFill(['business_sector_id' => 2, 'proposal_status_id' => $statusId, 'creator_id' => $this->consultant->id, 'stage' => 'Documentos requisitados', 'number' => 'LF-101110-'.uniqid()])->save();
        $details = \App\Models\FundingProposal::create(['proposal_id' => $proposal->id, 'financing_type' => 'Crédito Pessoal', 'requested_capital' => 100000]);
        $holder = new AccountHolder();
        $holder->forceFill(['funding_proposal_id' => $details->id, 'name' => 'Titular Crédito', 'email' => 'titular@example.invalid', 'phone_number' => '910000001', 'first_holder' => true, 'identity_document_type' => 'passport'])->save();
        $manager = User::factory()->create();
        $manager->assignRole('CreditManager');

        // As before: a new CC row makes the holder a CC holder (storeIdentityDocument) ...
        $this->upload($manager, $proposal, 'account_holder', $holder->id, 'front')->assertSessionHasNoErrors();
        $this->assertSame('cc', $holder->fresh()->identity_document_type);
        // ... and a new passport row makes him a passport holder again.
        $this->upload($manager, $proposal, 'account_holder', $holder->id, 'single', 'passport')->assertSessionHasNoErrors();
        $this->assertSame('passport', $holder->fresh()->identity_document_type);
        $this->assertSame(2, Document::where('account_holder_id', $holder->id)->count());
    }
}
