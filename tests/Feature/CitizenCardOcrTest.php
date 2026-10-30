<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\CitizenCard\CitizenCardExtractionService;
use App\Support\CitizenCardHolderReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Synthetic fixtures only: no network calls or real identity documents. */
class CitizenCardOcrTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Storage::fake('public');
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        config([
            'services.citizen_card.enabled' => true,
            'services.citizen_card.legal_approved' => true,
            'services.citizen_card.provider_approved' => true,
            'services.mida.azure.endpoint' => 'https://synthetic.invalid',
            'services.mida.azure.api_key' => 'synthetic-not-a-secret',
            'services.mida.azure.deployment' => 'synthetic',
        ]);
    }

    private function user(string $role = 'CreditManager'): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** #691 F4: by default the holder's RGPD consent is signed (the gate is open). */
    private function consent(Proposal $proposal, AccountHolder $holder, array $state = []): ProposalRgpdConsent
    {
        return ProposalRgpdConsent::create($state + [
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email' => $holder->email,
            'client_name' => $holder->name,
            'sent_at' => now()->subDay(),
            'signed_at' => now()->subHour(),
        ]);
    }

    /** @return array{Proposal, AccountHolder, Document} */
    private function fixture(bool $signedConsent = true): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus;
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        }
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $this->user('Consultant')->id,
            'stage' => 'Em Análise',
            'priority' => 'media',
        ]);
        $funding = FundingProposal::create([
            'proposal_id' => $proposal->id,
            'requested_capital' => 100000,
            'financing_type' => 'Nova Aquisição',
        ]);
        $holder = new AccountHolder;
        $holder->forceFill([
            'funding_proposal_id' => $funding->id,
            'name' => 'Titular Sintético',
            'birth_date' => '1980-05-14',
            'email' => 'synthetic@example.test',
            'phone_number' => '910000001',
            'first_holder' => true,
        ])->save();
        $slot = FundingRequiredDocument::firstOrCreate([
            'financing_type' => 'Nova Aquisição', 'kind' => 'cc',
        ], ['title' => 'Identificação renomeada', 'order' => 99, 'is_required' => true, 'is_per_holder' => true]);
        // A one-pixel blank PNG, containing no personal data or document image.
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII=');
        $path = 'proposals/'.$proposal->id.'/synthetic.png';
        Storage::disk('private')->put($path, Crypt::encrypt($bytes));
        $document = Document::create([
            'name' => 'synthetic.png',
            'path' => $path,
            'size' => strlen($bytes),
            'encrypted' => true,
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'document_type' => 'funding_required',
            'funding_required_document_id' => $slot->id,
            'document_side' => 'front',
            'is_sensitive' => true,
        ]);
        if ($signedConsent) {
            $this->consent($proposal, $holder);
        }

        return [$proposal, $holder, $document];
    }

    private function suggestions(): array
    {
        return [
            'name' => ['value' => 'Nome Sintético Extraído', 'confidence' => 0.98, 'status' => 'readable'],
            'birth_date' => ['value' => '1981-06-15', 'confidence' => 0.97, 'status' => 'readable'],
        ];
    }

    private function mockExtraction(?callable $callback = null): void
    {
        $this->mock(CitizenCardExtractionService::class, function (MockInterface $mock) use ($callback) {
            $expectation = $mock->shouldReceive('extract')->once()->withArgs(fn ($bytes, $mime) => is_string($bytes) && $bytes !== '' && $mime === 'image/png');
            if ($callback) {
                $expectation->andReturnUsing($callback);
            } else {
                $expectation->andReturn($this->suggestions());
            }
        });
    }

    private function extract(User $actor, Proposal $proposal, AccountHolder $holder, Document $document)
    {
        return $this->actingAs($actor)->postJson(route('process.cc-ocr.extract', [
            'proposalId' => $proposal->id, 'holderId' => $holder->id, 'documentId' => $document->id,
        ]));
    }

    private function confirm(User $actor, Proposal $proposal, AccountHolder $holder, Document $document, array $extraction, array $fields, array $extra = [])
    {
        return $this->actingAs($actor)->postJson(route('process.cc-ocr.confirm', [
            'proposalId' => $proposal->id, 'holderId' => $holder->id, 'documentId' => $document->id,
        ]), $extra + [
            'revision' => $extraction['revision'],
            'document_revision' => $extraction['document_revision'],
            'fields' => $fields,
            'confirmed' => true,
        ]);
    }

    public function test_cc_is_first_by_stable_kind_preserving_other_documents_order(): void
    {
        $type = 'Synthetic ordering';
        $second = FundingRequiredDocument::create(['financing_type' => $type, 'title' => 'Segundo', 'order' => 20]);
        $first = FundingRequiredDocument::create(['financing_type' => $type, 'title' => 'Primeiro', 'order' => 10]);
        $cc = FundingRequiredDocument::create(['financing_type' => $type, 'title' => 'Identificação renomeada', 'kind' => 'cc', 'order' => 90]);
        FundingRequiredDocument::create(['financing_type' => 'Other', 'title' => 'Outro CC', 'kind' => 'cc', 'order' => 0]);

        $this->assertSame([$cc->id, $first->id, $second->id], FundingRequiredDocument::forType($type)->pluck('id')->all());
        $this->assertSame(90, $cc->fresh()->order);
    }

    public function test_extraction_returns_suggestions_without_persisting_or_overwriting_holder_data(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $before = $holder->refresh()->getRawOriginal();
        $files = Storage::disk('private')->allFiles();
        $documentCount = Document::count();
        $this->mockExtraction();

        $response = $this->extract($this->user(), $proposal, $holder, $document);

        $response->assertOk()->assertJsonPath('suggestions.name.value', 'Nome Sintético Extraído')
            ->assertJsonPath('current.name', 'Titular Sintético')
            ->assertJsonPath('proposal_id', $proposal->id)
            ->assertJsonPath('holder_id', $holder->id)
            ->assertJsonPath('document_id', $document->id)
            ->assertJsonStructure(['revision', 'document_revision']);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($before, $holder->fresh()->getRawOriginal());
        $this->assertSame($documentCount, Document::count());
        $this->assertSame($files, Storage::disk('private')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_confirmation_changes_only_explicitly_selected_fields_and_accepts_correction(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mockExtraction();
        $result = $this->extract($actor, $proposal, $holder, $document)->assertOk()->json();

        $this->confirm($actor, $proposal, $holder, $document, $result, ['name' => 'Nome Corrigido Sintético'])->assertOk();

        $this->assertSame('Nome Corrigido Sintético', $holder->fresh()->name);
        $this->assertSame('1980-05-14', $holder->fresh()->birth_date);
        $this->assertSame('synthetic@example.test', $holder->fresh()->email);
    }

    public function test_confirmation_can_update_only_the_selected_birth_date(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mockExtraction();
        $result = $this->extract($actor, $proposal, $holder, $document)->assertOk()->json();

        $this->confirm($actor, $proposal, $holder, $document, $result, ['birth_date' => '1981-06-15'])->assertOk();

        $this->assertSame('1981-06-15', $holder->fresh()->birth_date);
        $this->assertSame('Titular Sintético', $holder->fresh()->name);
    }

    public function test_explicit_confirmation_is_required(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mockExtraction();
        $result = $this->extract($actor, $proposal, $holder, $document)->assertOk()->json();

        $this->confirm($actor, $proposal, $holder, $document, $result, ['name' => 'Alteração'], ['confirmed' => false])->assertUnprocessable();
        $this->assertSame('Titular Sintético', $holder->fresh()->name);
    }

    public function test_manual_validation_still_rejects_future_dates_and_unapproved_fields(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mockExtraction();
        $result = $this->extract($actor, $proposal, $holder, $document)->assertOk()->json();

        $this->confirm($actor, $proposal, $holder, $document, $result, ['birth_date' => now()->addDay()->toDateString()])->assertUnprocessable();
        $this->confirm($actor, $proposal, $holder, $document, $result, ['email' => 'unapproved@example.test'])->assertUnprocessable();
        $this->assertSame('1980-05-14', $holder->fresh()->birth_date);
    }

    public function test_each_approval_gate_blocks_processing_before_the_service_is_called(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mock(CitizenCardExtractionService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('extract'));
        foreach (['enabled', 'legal_approved', 'provider_approved'] as $flag) {
            config(['services.citizen_card.'.$flag => false]);
            $this->extract($actor, $proposal, $holder, $document)->assertStatus(503);
            config(['services.citizen_card.'.$flag => true]);
        }
        config(['services.mida.azure.api_key' => '']);
        $this->extract($actor, $proposal, $holder, $document)->assertStatus(503);
        $this->assertSame('Titular Sintético', $holder->fresh()->name);
    }

    public function test_provider_failure_preserves_upload_and_does_not_expose_or_log_provider_content(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        Log::spy();
        $this->mockExtraction(fn () => throw new RuntimeException('SYNTHETIC_PRIVATE_PROVIDER_TEXT'));

        $response = $this->extract($this->user(), $proposal, $holder, $document);

        $this->assertGreaterThanOrEqual(400, $response->status());
        $this->assertStringNotContainsString('SYNTHETIC_PRIVATE_PROVIDER_TEXT', $response->getContent());
        foreach (['debug', 'info', 'warning', 'error', 'critical'] as $level) {
            Log::shouldNotHaveReceived($level, fn (...$args) => str_contains(json_encode($args), 'SYNTHETIC_PRIVATE_PROVIDER_TEXT'));
        }
        Storage::disk('private')->assertExists($document->path);
        $this->assertDatabaseHas('documents', ['id' => $document->id]);
        $this->assertSame('Titular Sintético', $holder->fresh()->name);
    }

    public function test_unauthorized_actor_cannot_extract(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $this->mock(CitizenCardExtractionService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('extract'));

        $this->assertContains($this->extract($this->user('Consultant'), $proposal, $holder, $document)->status(), [403, 404]);
        $this->assertContains($this->extract($this->user('CreditTeamManager'), $proposal, $holder, $document)->status(), [403, 404]);
    }

    public function test_process_and_holder_must_both_match_the_document(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        [$otherProposal, $otherHolder] = $this->fixture();
        $actor = $this->user();
        $this->mock(CitizenCardExtractionService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('extract'));

        $this->extract($actor, $otherProposal, $holder, $document)->assertNotFound();
        $this->extract($actor, $proposal, $otherHolder, $document)->assertNotFound();
    }

    public function test_non_cc_documents_cannot_be_processed(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $document->update(['funding_required_document_id' => null, 'document_type' => 'other']);
        $this->mock(CitizenCardExtractionService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('extract'));

        $this->assertContains($this->extract($this->user(), $proposal, $holder, $document)->status(), [404, 422]);
    }

    public function test_purged_or_missing_files_cannot_be_processed(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mock(CitizenCardExtractionService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('extract'));
        $document->update(['purged_at' => now()]);
        $this->extract($actor, $proposal, $holder, $document)->assertNotFound();
        $document->update(['purged_at' => null]);
        Storage::disk('private')->delete($document->path);
        $this->assertContains($this->extract($actor, $proposal, $holder, $document)->status(), [404, 422]);
    }

    public function test_document_deleted_during_extraction_discards_the_result(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $this->mockExtraction(function () use ($document) {
            $document->delete();

            return $this->suggestions();
        });

        $response = $this->extract($this->user(), $proposal, $holder, $document);
        $this->assertContains($response->status(), [404, 409]);
        $this->assertStringNotContainsString('Nome Sintético Extraído', $response->getContent());
    }

    public function test_rgpd_purge_during_extraction_discards_the_result(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $this->mockExtraction(function () use ($document) {
            $document->update(['purged_at' => now()]);
            Storage::disk('private')->delete($document->path);

            return $this->suggestions();
        });

        $response = $this->extract($this->user(), $proposal, $holder, $document);
        $this->assertContains($response->status(), [404, 409]);
        $this->assertStringNotContainsString('Nome Sintético Extraído', $response->getContent());
    }

    public function test_changed_holder_data_rejects_stale_confirmation(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mockExtraction();
        $result = $this->extract($actor, $proposal, $holder, $document)->assertOk()->json();
        $holder->forceFill(['name' => 'Nome Editado Entretanto'])->save();

        $this->confirm($actor, $proposal, $holder, $document, $result, ['name' => 'Nome Obsoleto'])->assertStatus(409);
        $this->assertSame('Nome Editado Entretanto', $holder->fresh()->name);
    }

    public function test_replaced_document_rejects_stale_confirmation(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mockExtraction();
        $result = $this->extract($actor, $proposal, $holder, $document)->assertOk()->json();
        $document->update(['path' => 'proposals/'.$proposal->id.'/replacement.png']);
        Storage::disk('private')->put($document->path, Crypt::encrypt('synthetic replacement'));

        $this->confirm($actor, $proposal, $holder, $document, $result, ['name' => 'Nome Obsoleto'])->assertStatus(409);
        $this->assertSame('Titular Sintético', $holder->fresh()->name);
    }

    public function test_replaced_file_contents_are_detected_even_without_a_database_timestamp_change(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mockExtraction();
        $result = $this->extract($actor, $proposal, $holder, $document)->assertOk()->json();
        Storage::disk('private')->put($document->path, Crypt::encrypt('replacement in same path'));

        $this->confirm($actor, $proposal, $holder, $document, $result, ['name' => 'Nome Obsoleto'])->assertStatus(409);
        $this->assertSame('Titular Sintético', $holder->fresh()->name);
    }

    public function test_concurrent_upload_results_cannot_be_applied_to_another_holder(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        [$otherProposal, $otherHolder, $otherDocument] = $this->fixture();
        $actor = $this->user();
        $this->mock(CitizenCardExtractionService::class, fn (MockInterface $mock) => $mock->shouldReceive('extract')->twice()->andReturn($this->suggestions()));
        $first = $this->extract($actor, $proposal, $holder, $document)->assertOk()->json();
        $second = $this->extract($actor, $otherProposal, $otherHolder, $otherDocument)->assertOk()->json();

        $this->confirm($actor, $otherProposal, $otherHolder, $otherDocument, $first, ['name' => 'Resultado do Outro Upload'])->assertStatus(409);
        $this->assertSame('Titular Sintético', $otherHolder->fresh()->name);
        $this->confirm($actor, $otherProposal, $otherHolder, $otherDocument, $second, ['name' => 'Nome do Segundo Upload'])->assertOk();
        $this->assertSame('Titular Sintético', $holder->fresh()->name);
        $this->assertSame('Nome do Segundo Upload', $otherHolder->fresh()->name);
    }

    public function test_document_changed_during_extraction_discards_the_result(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $this->mockExtraction(function () use ($document) {
            Storage::disk('private')->put($document->path, Crypt::encrypt('synthetic concurrent replacement'));

            return $this->suggestions();
        });

        $response = $this->extract($this->user(), $proposal, $holder, $document);
        $response->assertStatus(409);
        $this->assertStringNotContainsString('Nome Sintético Extraído', $response->getContent());
    }

    public function test_another_user_cannot_reuse_an_extraction_revision(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $this->mockExtraction();
        $result = $this->extract($this->user(), $proposal, $holder, $document)->assertOk()->json();

        $this->assertContains($this->confirm($this->user(), $proposal, $holder, $document, $result, ['name' => 'Nome Outro Utilizador'])->status(), [403, 409, 422]);
        $this->assertSame('Titular Sintético', $holder->fresh()->name);
    }

    public function test_confirmation_rechecks_permissions_after_extraction(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mockExtraction();
        $result = $this->extract($actor, $proposal, $holder, $document)->assertOk()->json();
        $actor->syncRoles(['Consultant']);

        $this->assertContains($this->confirm($actor, $proposal, $holder, $document, $result, ['name' => 'Nome Não Autorizado'])->status(), [403, 404]);
        $this->assertSame('Titular Sintético', $holder->fresh()->name);
    }

    public function test_roles_revoked_by_another_request_during_extraction_are_reloaded(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mockExtraction(function () use ($actor) {
            User::findOrFail($actor->id)->syncRoles(['Consultant']);

            return $this->suggestions();
        });
        $response = $this->extract($actor, $proposal, $holder, $document);
        $this->assertContains($response->status(), [403, 404]);
        $this->assertStringNotContainsString('Nome Sintético Extraído', $response->getContent());
    }

    public function test_confirmation_after_rgpd_purge_cannot_restore_holder_data(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mockExtraction();
        $result = $this->extract($actor, $proposal, $holder, $document)->assertOk()->json();
        DB::table('documents')->where('id', $document->id)->update(['purged_at' => now()]);
        Storage::disk('private')->delete($document->path);

        $this->assertContains($this->confirm($actor, $proposal, $holder, $document, $result, ['name' => 'Nome Restaurado'])->status(), [404, 409]);
        $this->assertSame('Titular Sintético', $holder->fresh()->name);
    }

    public function test_rgpd_refused_process_blocks_extraction_without_contacting_the_service(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $proposal->update(['stage' => 'Recusado RGPD']);
        $this->mock(CitizenCardExtractionService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('extract'));

        $this->extract($this->user(), $proposal, $holder, $document)->assertForbidden();
    }

    public function test_approval_revoked_during_extraction_discards_the_result(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $this->mockExtraction(function () {
            config(['services.citizen_card.provider_approved' => false]);

            return $this->suggestions();
        });

        $response = $this->extract($this->user(), $proposal, $holder, $document);
        $response->assertStatus(503);
        $this->assertStringNotContainsString('Nome Sintético Extraído', $response->getContent());
    }

    public function test_missing_or_forged_confirmation_revisions_cannot_write_fields(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $forged = ['revision' => (time() + 300).'.'.str_repeat('0', 64), 'document_revision' => str_repeat('0', 64)];

        $this->confirm($actor, $proposal, $holder, $document, $forged, ['name' => 'Nome Forjado'])->assertStatus(409);
        $this->confirm($actor, $proposal, $holder, $document, $forged, [])->assertUnprocessable();
        $this->confirm($actor, $proposal, $holder, $document, $forged, ['name' => 'Nome Forjado'], ['revision' => ''])->assertUnprocessable();
        $this->assertSame('Titular Sintético', $holder->fresh()->name);
    }
    /** A second titular on the same process, with his own CC document. */
    private function secondHolder(Proposal $proposal, Document $template): array
    {
        $holder = new AccountHolder;
        $holder->forceFill([
            'funding_proposal_id' => AccountHolder::findOrFail($template->account_holder_id)->funding_proposal_id,
            'name' => 'Segundo Titular Sintético',
            'birth_date' => '1982-01-02',
            'email' => 'synthetic2@example.test',
            'phone_number' => '910000002',
            'first_holder' => false,
        ])->save();
        $document = $template->replicate();
        $document->account_holder_id = $holder->id;
        $document->save();

        return [$holder, $document];
    }

    /** #691 F3: the detail page's effective capability, per titular of THIS process. */
    public function test_f3_detail_page_prop_carries_the_flag_and_each_holders_consent_state(): void
    {
        // The detail page reads every platform role.
        $this->seed(\Database\Seeders\RolesSeeder::class);
        [$proposal, $holder, $document] = $this->fixture();
        [$second] = $this->secondHolder($proposal, $document);
        $this->consent($proposal, $second, ['signed_at' => null]);
        [, $otherHolder] = $this->fixture();
        $actor = $this->user();
        $prop = fn () => $this->actingAs($actor)->get("/processos/detalhe/{$proposal->id}")
            ->assertOk()->viewData('page')['props']['proposal']['citizenCardOcr'];

        $on = json_decode(json_encode($prop()), true);
        $this->assertTrue($on['enabled']);
        $this->assertEqualsCanonicalizing([(string) $holder->id, (string) $second->id], array_map('strval', array_keys($on['holders'])));
        $this->assertNull($on['holders'][$holder->id], 'signed titular: allowed');
        $this->assertStringContainsString('ainda não assinou', $on['holders'][$second->id], 'pending titular: the reason');
        $this->assertArrayNotHasKey($otherHolder->id, $on['holders'], 'no titular of another process');

        config(['services.citizen_card.enabled' => false]);
        $off = json_decode(json_encode($prop()), true);
        $this->assertFalse($off['enabled']);
        $this->assertSame([], $off['holders']);
    }

    /** #691 F5: no usable OCR temp dir = the CC OCR is unavailable (503); no page file lands anywhere. */
    public function test_f5_unusable_ocr_temp_dir_refuses_the_cc_extraction_without_writing_any_file(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $pdf = "%PDF-1.4\n% synthetic only";
        Storage::disk('private')->put($document->path, Crypt::encrypt($pdf));
        $document->update(['size' => strlen($pdf)]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $root = storage_path('framework/testing/ocr-refuse-'.bin2hex(random_bytes(6)));
        mkdir($root, 0700, true);
        // A recording pdfinfo: proves no PDF was handed to the tools.
        $marker = $root.'/pdfinfo-called';
        file_put_contents($root.'/pdfinfo', "#!/bin/sh\ntouch ".escapeshellarg($marker)."\necho 'Pages: 1'\n");
        chmod($root.'/pdfinfo', 0700);
        file_put_contents($root.'/a-file', 'x');
        // A base whose lf-ocr is a symlink to somewhere else.
        $linked = $root.'/linked';
        $target = $root.'/target';
        mkdir($linked, 0755);
        mkdir($target, 0700);
        symlink($target, $linked.'/lf-ocr');
        config(['services.fine.pdfinfo_bin' => $root.'/pdfinfo']);
        $snapshot = fn () => array_merge(
            glob(sys_get_temp_dir().'/fine_{ocrrun,vision}_*', GLOB_BRACE) ?: [],
            glob(storage_path('app/ocr-tmp').'/*') ?: [],
            glob($linked.'/*') ?: [],
            glob($target.'/*') ?: [],
        );
        $before = $snapshot();

        try {
            // Cannot be created (a file is in the way); lf-ocr is a symlink.
            foreach ([$root.'/a-file/ocr-tmp', $linked] as $dir) {
                config(['services.fine.ocr_tmp_dir' => $dir]);
                $response = $this->extract($this->user(), $proposal, $holder, $document);
                $response->assertStatus(503)->assertJsonMissingPath('suggestions');
                $this->assertStringContainsString('indisponível', $response->json('message'));
            }
            $this->assertFileDoesNotExist($marker);
            $this->assertSame($before, $snapshot(), 'no page file was written anywhere');
            $this->assertSame('Titular Sintético', $holder->fresh()->name);
        } finally {
            foreach ([$marker, $root.'/pdfinfo', $root.'/a-file'] as $file) {
                @unlink($file);
            }
            @unlink($linked.'/lf-ocr');
            @rmdir($linked);
            @rmdir($target);
            @rmdir($root);
        }
    }

    public function test_f4_signed_consent_of_that_holder_allows_extraction_and_confirmation(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mockExtraction();
        $result = $this->extract($actor, $proposal, $holder, $document)->assertOk()->json();

        $this->confirm($actor, $proposal, $holder, $document, $result, ['name' => 'Nome Confirmado'])->assertOk();
        $this->assertSame('Nome Confirmado', $holder->fresh()->name);
        $this->assertNull($proposal->fresh()->citizenCardOcrConsentRefusal($holder->id));
    }

    /** @return array<string, array{array<string, mixed>|null, string}> */
    public static function refusedConsentStates(): array
    {
        return [
            'no consent row' => [null, 'ainda não assinou'],
            'pending' => [['signed_at' => null], 'ainda não assinou'],
            'refused before signing' => [['signed_at' => null, 'rejected_at' => now(), 'rejected_ip' => '203.0.113.1'], 'recusou'],
            'superseded only' => [['superseded_at' => now()], 'ainda não assinou'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedConsentStates')]
    public function test_f4_holder_without_a_live_signed_consent_is_refused_before_the_provider_call(?array $state, string $phrase): void
    {
        [$proposal, $holder, $document] = $this->fixture(signedConsent: false);
        if ($state !== null) {
            $this->consent($proposal, $holder, $state);
        }
        $this->mock(CitizenCardExtractionService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('extract'));

        $response = $this->extract($this->user(), $proposal, $holder, $document);
        $response->assertStatus(409)->assertJsonPath('reason', 'rgpd_consent');
        $this->assertStringContainsString($phrase, $response->json('message'));
    }

    public function test_f4_withdrawn_consent_is_refused(): void
    {
        [$proposal, $holder, $document] = $this->fixture(signedConsent: false);
        $this->consent($proposal, $holder, ['rejected_at' => now()]);
        $this->mock(CitizenCardExtractionService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('extract'));

        $response = $this->extract($this->user(), $proposal, $holder, $document);
        $response->assertStatus(409)->assertJsonPath('reason', 'rgpd_consent');
        $this->assertStringContainsString('retirado', $response->json('message'));
    }

    public function test_f4_the_gate_is_per_holder(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        [$second, $secondDocument] = $this->secondHolder($proposal, $document);
        $this->consent($proposal, $second, ['signed_at' => null]);
        $actor = $this->user();
        $this->mockExtraction();

        $this->extract($actor, $proposal, $second, $secondDocument)->assertStatus(409)->assertJsonPath('reason', 'rgpd_consent');
        $this->extract($actor, $proposal, $holder, $document)->assertOk();
    }

    public function test_f4_another_holder_withdrawing_closes_the_process_for_ocr(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        [$second] = $this->secondHolder($proposal, $document);
        $this->consent($proposal, $second, ['rejected_at' => now()]);
        $this->mock(CitizenCardExtractionService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('extract'));

        $this->extract($this->user(), $proposal, $holder, $document)->assertStatus(409)->assertJsonPath('reason', 'rgpd_consent');
    }

    public function test_f4_consent_withdrawn_during_the_provider_call_discards_the_result(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $this->mockExtraction(function () use ($proposal, $holder) {
            ProposalRgpdConsent::where('proposal_id', $proposal->id)->where('account_holder_id', $holder->id)
                ->update(['rejected_at' => now()]);

            return $this->suggestions();
        });

        $response = $this->extract($this->user(), $proposal, $holder, $document);
        $response->assertStatus(409)->assertJsonPath('reason', 'rgpd_consent');
        $this->assertStringNotContainsString('Nome Sintético Extraído', $response->getContent());
    }

    public function test_f4_confirmation_after_consent_withdrawal_writes_nothing(): void
    {
        [$proposal, $holder, $document] = $this->fixture();
        $actor = $this->user();
        $this->mockExtraction();
        $result = $this->extract($actor, $proposal, $holder, $document)->assertOk()->json();
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->update(['rejected_at' => now()]);

        $this->confirm($actor, $proposal, $holder, $document, $result, ['name' => 'Nome Sem Consentimento'])
            ->assertStatus(409)->assertJsonPath('reason', 'rgpd_consent');
        $this->assertSame('Titular Sintético', $holder->fresh()->name);
    }

    /**
     * LF-1556 — «Extrair dados do CC» is offered only while it can still do
     * something: a field to fill, or a CC newer than the titular's last change.
     */
    public function test_lf1556_the_review_map_offers_the_button_only_when_useful(): void
    {
        config(['services.citizen_card.emission_enabled' => true]);
        [$proposal, $holder, $document] = $this->fixture();
        $review = fn () => CitizenCardHolderReview::needed($proposal, $holder->fresh());

        // The CC arrived after the titular was filled in: not yet checked.
        $holder->forceFill(['updated_at' => now()->subDay()])->saveQuietly();
        $this->assertTrue($review(), 'CC newer than the titular');

        // The titular changed after the CC (checked / confirmed): nothing to offer.
        $holder->forceFill(['updated_at' => now()->addMinute()])->saveQuietly();
        $this->assertFalse($review(), 'titular newer than the CC');

        // A field the CC fills is empty: offer it whatever the dates say.
        $holder->forceFill(['birth_date' => null, 'updated_at' => now()->addMinute()])->saveQuietly();
        $this->assertTrue($review(), 'empty birth date');

        // No CC at all: nothing to extract from.
        $holder->forceFill(['birth_date' => '1980-05-14', 'updated_at' => now()->subDay()])->saveQuietly();
        $document->delete();
        $this->assertFalse($review(), 'no CC document');
    }

    public function test_lf1556_detail_page_prop_carries_the_review_map(): void
    {
        config(['services.citizen_card.emission_enabled' => true]);
        $this->seed(\Database\Seeders\RolesSeeder::class);
        [$proposal, $holder] = $this->fixture();
        $holder->forceFill(['updated_at' => now()->addMinute()])->saveQuietly();
        $actor = $this->user();
        $prop = fn () => json_decode(json_encode($this->actingAs($actor)->get("/processos/detalhe/{$proposal->id}")
            ->assertOk()->viewData('page')['props']['proposal']['citizenCardOcr']), true);

        $this->assertFalse($prop()['review'][$holder->id], 'checked titular: button hidden');

        $holder->forceFill(['name' => '', 'updated_at' => now()->addMinute()])->saveQuietly();
        $this->assertTrue($prop()['review'][$holder->id], 'empty name: button shown');

        config(['services.citizen_card.enabled' => false]);
        $this->assertArrayNotHasKey('review', $prop(), 'reading off: the #691 prop, no map');
    }

    public function test_lf1556_an_extraction_that_matches_marks_the_titular_checked(): void
    {
        config(['services.citizen_card.emission_enabled' => true]);
        [$proposal, $holder, $document] = $this->fixture();
        $holder->forceFill(['updated_at' => now()->subDay()])->saveQuietly();
        $this->assertTrue(CitizenCardHolderReview::needed($proposal, $holder->fresh()));
        $this->mockExtraction(fn () => [
            'name' => ['value' => 'TITULAR  SINTÉTICO', 'confidence' => 0.98, 'status' => 'readable'],
            'birth_date' => ['value' => '1980-05-14', 'confidence' => 0.97, 'status' => 'readable'],
        ]);

        $this->extract($this->user(), $proposal, $holder, $document)->assertOk()->assertJsonPath('matches', true);

        $fresh = $holder->fresh();
        $this->assertSame('Titular Sintético', $fresh->name, 'nothing read is written');
        $this->assertFalse(CitizenCardHolderReview::needed($proposal, $fresh));
    }

    public function test_lf1556_an_extraction_that_differs_changes_nothing_and_keeps_the_button(): void
    {
        config(['services.citizen_card.emission_enabled' => true]);
        [$proposal, $holder, $document] = $this->fixture();
        $holder->forceFill(['updated_at' => now()->subDay()])->saveQuietly();
        $before = $holder->fresh()->getRawOriginal();
        $this->mockExtraction();

        $this->extract($this->user(), $proposal, $holder, $document)->assertOk()->assertJsonPath('matches', false);

        $this->assertSame($before, $holder->fresh()->getRawOriginal());
        $this->assertTrue(CitizenCardHolderReview::needed($proposal, $holder->fresh()));
    }

    /**
     * LF-1556 (review MED-1) — the #691 flags are on in production; without
     * CC_EXTRACTION_EMISSION_ENABLED the process detail is #691 as it was: no
     * review map (the button always shows), no «matches», no write on the titular.
     */
    public function test_lf1556_without_the_emission_flag_the_process_detail_is_unchanged(): void
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        config(['services.citizen_card.emission_enabled' => false]);
        [$proposal, $holder, $document] = $this->fixture();
        // A titular edited after the CC (e.g. an email change): with the flag
        // on this would hide the button; off, nothing compares anything.
        $holder->forceFill(['updated_at' => now()->addMinute()])->saveQuietly();
        $actor = $this->user();

        $prop = json_decode(json_encode($this->actingAs($actor)->get("/processos/detalhe/{$proposal->id}")
            ->assertOk()->viewData('page')['props']['proposal']['citizenCardOcr']), true);
        $this->assertSame(['enabled', 'holders'], array_keys($prop));
        $this->assertTrue($prop['enabled']);

        $before = $holder->fresh()->getRawOriginal();
        $this->mockExtraction(fn () => [
            'name' => ['value' => 'Titular Sintético', 'confidence' => 0.98, 'status' => 'readable'],
            'birth_date' => ['value' => '1980-05-14', 'confidence' => 0.97, 'status' => 'readable'],
        ]);
        $response = $this->extract($actor, $proposal, $holder, $document)->assertOk();

        $this->assertArrayNotHasKey('matches', $response->json());
        $this->assertSame($before, $holder->fresh()->getRawOriginal(), 'updated_at untouched');
    }
}
