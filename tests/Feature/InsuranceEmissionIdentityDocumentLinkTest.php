<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\InsuredPerson;
use App\Models\Policyholder;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100218 — on submitting an insurance proposal, each identity document of
 * the session lands on the person it was uploaded for.
 *
 * The CC upload page numbers the titulars (policyholder/0, then the insured
 * people; when the policyholder is the first insured person the others start
 * at 1) and the session keys each file by that number. The submit used to
 * resolve an insured person's number by position in insuredPeople — a
 * relation with no ordering — so a different row order would have filed a
 * Cartão de Cidadão on the wrong person, silently.
 */
class InsuranceEmissionIdentityDocumentLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    /** This session's temp folder owner (CCDocumentController, LF-100554). */
    private const OWNER = 'lf100218ownerAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('private');

        Role::findOrCreate('Consultant', 'web');
        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'seguros']);
        DB::table('proposal_statuses')->insert([
            'name' => 'Pendente de validação',
            'slug' => 'insurance-pending-validation',
            'business_sector_id' => 1,
        ]);
        DB::table('insurance_types')->insertOrIgnore([
            'id' => 4,
            'business_sector_id' => 1,
            'name' => 'Seguro de Vida Pleno',
            'slug' => 'vida-pleno-lf100218',
            'rv_code' => 'RV04',
        ]);
        DB::table('genders')->insertOrIgnore(['id' => 1, 'name' => 'Feminino']);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);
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

    /** One front and one back file in the session for "{type}_{index}". */
    private function sessionDocs(array $titulars): array
    {
        $docs = [];
        foreach ($titulars as [$type, $index]) {
            foreach (['front', 'back'] as $side) {
                // Where CCDocumentController writes this session's uploads: since
                // LF-100554 (#743) only a file in the session's own folder counts.
                $path = 'temp/identity-documents/'.self::OWNER."/{$type}_{$index}_{$side}.jpg";
                Storage::disk('local')->put($path, "{$type}-{$index}-{$side}");
                $docs["{$type}_{$index}_cc_{$side}"] = [
                    'temp_path' => $path,
                    'original_name' => "{$type}_{$index}_{$side}.jpg",
                    'size' => 10,
                    'mime_type' => 'image/jpeg',
                    'titular_type' => $type,
                    'titular_index' => $index,
                    'document_type' => 'cc',
                    'side' => $side,
                    'is_mock' => false,
                ];
            }
        }

        return $docs;
    }

    private function submit(array $steps, array $ccDocuments): void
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

        // LF-100554 (#743): each upload records the person it was for; the
        // submit reconciles the files against the people before filing them.
        foreach ($ccDocuments as &$doc) {
            $step = \App\Http\Controllers\CCDocumentController::insuranceTitularStep($doc['titular_type'], $doc['titular_index'], $steps);
            $doc['titular_step'] = $step;
            $doc['titular_fingerprint'] = \App\Http\Controllers\CCDocumentController::insuranceTitularToken($step, $steps[$step]);
            $doc['titular_name'] = $steps[$step]['name'];
        }
        unset($doc);

        $this->actingAs($this->consultant)
            ->withSession(['emission_temp_owner' => self::OWNER, 'proposal' => [
                'steps' => $steps,
                'cc_documents' => $ccDocuments,
                'current_route' => 'proposal.insurance-cc-upload',
                'previous_route' => 'proposal.full-life-insurance-step-1',
            ]])
            ->post(route('proposal.insurance-submit'))
            ->assertRedirect();

        $this->assertSame(1, DB::table('proposals')->count(), 'the proposal was not created');
    }

    /** @return array<string, list<string>> person name => the files filed on it */
    private function filedDocuments(): array
    {
        $byPerson = [];
        foreach (Document::query()->whereNotNull('identity_document_type')->orderBy('name')->get() as $doc) {
            $owner = $doc->insured_person_id
                ? InsuredPerson::withoutGlobalScopes()->find($doc->insured_person_id)
                : Policyholder::find($doc->policyholder_id);
            $kind = $doc->insured_person_id ? 'insured' : 'policyholder';
            $byPerson["{$kind}:{$owner?->name}"][] = $doc->name;
        }
        ksort($byPerson);

        return $byPerson;
    }

    /** The rows come back in an order the wizard did not write them in. */
    private function scrambleInsuredPeopleOrder(): void
    {
        InsuredPerson::addGlobalScope('lf100218-reversed', fn (Builder $q) => $q->reorder()->orderByDesc('id'));
    }

    protected function tearDown(): void
    {
        InsuredPerson::clearBootedModels();
        parent::tearDown();
    }

    public function test_policyholder_as_first_insured_files_each_document_on_its_person(): void
    {
        $this->scrambleInsuredPeopleOrder();

        $this->submit([
            'proposal.policyholder-question' => ['is_first_insured' => true],
            'proposal.first-insured-person' => $this->person('Ana Tomadora', '100000001'),
            'proposal.second-insured-person' => $this->person('Bruno Segundo', '100000002'),
            'proposal.third-insured-person' => $this->person('Carla Terceira', '100000003'),
        ], $this->sessionDocs([['policyholder', 0], ['insured_person', 1], ['insured_person', 2]]));

        $this->assertSame([
            'insured:Bruno Segundo' => ['insured_person_1_back.jpg', 'insured_person_1_front.jpg'],
            'insured:Carla Terceira' => ['insured_person_2_back.jpg', 'insured_person_2_front.jpg'],
            'policyholder:Ana Tomadora' => ['policyholder_0_back.jpg', 'policyholder_0_front.jpg'],
        ], $this->filedDocuments());
    }

    public function test_separate_policyholder_files_each_document_on_its_person(): void
    {
        $this->scrambleInsuredPeopleOrder();

        $this->submit([
            'proposal.policyholder-question' => ['is_first_insured' => false],
            'proposal.policyholder' => $this->person('Tiago Tomador', '200000001') + ['entity_type' => 'singular'],
            'proposal.first-insured-person' => $this->person('Diana Primeira', '200000002'),
            'proposal.second-insured-person' => $this->person('Eduardo Segundo', '200000003'),
        ], $this->sessionDocs([['policyholder', 0], ['insured_person', 0], ['insured_person', 1]]));

        $this->assertSame([
            'insured:Diana Primeira' => ['insured_person_0_back.jpg', 'insured_person_0_front.jpg'],
            'insured:Eduardo Segundo' => ['insured_person_1_back.jpg', 'insured_person_1_front.jpg'],
            'policyholder:Tiago Tomador' => ['policyholder_0_back.jpg', 'policyholder_0_front.jpg'],
        ], $this->filedDocuments());
    }

    public function test_insured_people_relation_returns_them_in_insertion_order(): void
    {
        $this->submit([
            'proposal.policyholder-question' => ['is_first_insured' => false],
            'proposal.policyholder' => $this->person('Tiago Tomador', '200000001') + ['entity_type' => 'singular'],
            'proposal.first-insured-person' => $this->person('Diana Primeira', '200000002'),
            'proposal.second-insured-person' => $this->person('Eduardo Segundo', '200000003'),
        ], $this->sessionDocs([['policyholder', 0], ['insured_person', 0], ['insured_person', 1]]));

        $insuranceProposal = \App\Models\InsuranceProposal::query()->firstOrFail();
        $this->assertStringContainsString('order by', strtolower($insuranceProposal->insuredPeople()->toSql()));
        $this->assertSame(['Diana Primeira', 'Eduardo Segundo'], $insuranceProposal->insuredPeople->pluck('name')->all());
    }
}
