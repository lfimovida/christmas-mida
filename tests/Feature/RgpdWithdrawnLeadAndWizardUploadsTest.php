<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Lead;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100376 — duas lacunas depois da retirada de consentimento:
 *  - a lead de um processo «Recusado RGPD» (expurgada pela retirada) não se
 *    edita: voltava a gravar o nome, o email e o telefone da pessoa;
 *  - os ficheiros temporários (CC, documento importante) de um assistente de
 *    criação abandonado saem do disco ao fim de 24 h.
 */
class RgpdWithdrawnLeadAndWizardUploadsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'Consultant', 'RealEstateAgent', 'Trainee'] as $r) {
            Role::findOrCreate($r, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->assignRole($role);

        return $u;
    }

    private function leadOnProcess(string $stage, User $owner): Lead
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        }
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $owner->id, 'stage' => $stage, 'priority' => 'media',
        ]);

        return Lead::create([
            'source' => 'centro_lf',
            'name' => '[expurgado]',
            'interest' => 'financiamento',
            'status' => 'proposta',
            'owner_id' => $owner->id,
            'proposal_id' => $proposal->id,
        ]);
    }

    private function editPayload(): array
    {
        return [
            'name' => 'Joana Reposta', 'email' => 'joana@example.test', 'phone' => '912345678',
            'source' => 'centro_lf', 'interest' => 'financiamento', 'status' => 'proposta',
            'notes' => 'nota com dados da cliente',
        ];
    }

    public function test_a_withdrawn_process_lead_refuses_the_edit_and_keeps_nothing(): void
    {
        $ceo = $this->user('CEO');
        $lead = $this->leadOnProcess('Recusado RGPD', $ceo);

        // A frase chega ao ecrã (marcada com X-Refusal-Reason), não a genérica.
        $res = $this->actingAs($ceo)
            ->putJson(route('leads.update', $lead->id), $this->editPayload())
            ->assertStatus(403);
        $this->assertStringContainsString('Recusado RGPD', (string) $res->json('message'));

        $lead->refresh();
        $this->assertSame('[expurgado]', $lead->name);
        $this->assertNull($lead->email);
        $this->assertNull($lead->phone);
        $this->assertNull($lead->notes);
    }

    public function test_a_lead_on_a_live_process_is_still_editable(): void
    {
        $ceo = $this->user('CEO');
        $lead = $this->leadOnProcess('Novo', $ceo);

        $this->actingAs($ceo)
            ->put(route('leads.update', $lead->id), $this->editPayload())
            ->assertRedirect();

        $this->assertSame('Joana Reposta', $lead->fresh()->name);
    }

    public function test_internal_notes_stay_allowed_on_a_withdrawn_lead_as_on_the_process(): void
    {
        $ceo = $this->user('CEO');
        $lead = $this->leadOnProcess('Recusado RGPD', $ceo);

        $this->actingAs($ceo)
            ->post(route('leads.note', $lead->id), ['note' => 'Cliente pediu para ser esquecido.'])
            ->assertRedirect();
    }

    // ---- LF-100570: a recusa é verdadeira em todos os caminhos para «Recusado RGPD» ----

    private const PROCESS_LOCKED_REFUSAL = 'Este processo está em «Recusado RGPD»: os dados desta lead já não podem ser editados.';

    /**
     * A process closed by rgpd:check-expired (consent never signed) or by an
     * explicit refusal on the public page: nothing was withdrawn and the lead
     * was never purged, so it still carries the person's data.
     */
    private function intactLeadOnExpiredProcess(User $owner): Lead
    {
        $lead = $this->leadOnProcess('Recusado RGPD', $owner);
        $lead->forceFill(['name' => 'Rita Prazo', 'email' => 'rita@example.test', 'phone' => '+351913000111'])->save();

        return $lead;
    }

    public function test_an_expired_consent_lead_refusal_claims_no_withdrawal_and_no_purge(): void
    {
        $ceo = $this->user('CEO');
        $lead = $this->intactLeadOnExpiredProcess($ceo);

        $res = $this->actingAs($ceo)
            ->putJson(route('leads.update', $lead->id), $this->editPayload())
            ->assertStatus(403);

        $this->assertSame(self::PROCESS_LOCKED_REFUSAL, $res->json('message'));

        $lead->refresh();
        $this->assertSame('Rita Prazo', $lead->name);
        $this->assertSame('rita@example.test', $lead->email);
        $this->assertSame('+351913000111', $lead->phone);
    }

    public function test_an_expired_consent_real_estate_inquiry_refusal_claims_no_withdrawal_and_no_purge(): void
    {
        $agent = $this->user('RealEstateAgent');
        $inquiry = $this->realEstateLeadOnProcess('Recusado RGPD', $agent);
        $intact = ['name' => 'Rita Prazo', 'email' => 'rita@example.test', 'phone' => '+351913000111'];
        $inquiry->forceFill($intact)->save();
        // Never purged: the linked lead keeps its data too.
        Lead::where('real_estate_lead_id', $inquiry->id)->firstOrFail()->forceFill($intact)->save();

        $res = $this->actingAs($agent)
            ->putJson(route('real-estate-agent.leads.update', $inquiry->id), $this->realEstatePayload())
            ->assertStatus(403);

        $this->assertSame(self::PROCESS_LOCKED_REFUSAL, $res->json('message'));
        $this->assertSame('Rita Prazo', $inquiry->fresh()->name);
    }

    private function putAged(string $path, int $hoursAgo): void
    {
        Storage::disk('local')->put($path, '%PDF CC');
        touch(Storage::disk('local')->path($path), now()->subHours($hoursAgo)->getTimestamp());
    }

    public function test_the_sweep_deletes_abandoned_wizard_uploads_and_keeps_fresh_ones(): void
    {
        Storage::fake('local');
        config(['session.lifetime' => 480]);

        $this->putAged('temp/identity-documents/old-cc.jpg', 25);
        $this->putAged('temp/important-documents/old-doc.pdf', 30);
        $this->putAged('temp/old-report-map.pdf', 48);
        $this->putAged('temp/identity-documents/fresh-cc.jpg', 2);
        $this->putAged('temp/important-documents/.gitignore', 100);
        // Fora de temp/: nunca tocado.
        $this->putAged('documents/kept.pdf', 100);

        $this->artisan('proposals:purge-abandoned-uploads')->assertSuccessful();

        $disk = Storage::disk('local');
        $this->assertFalse($disk->exists('temp/identity-documents/old-cc.jpg'));
        $this->assertFalse($disk->exists('temp/important-documents/old-doc.pdf'));
        $this->assertFalse($disk->exists('temp/old-report-map.pdf'));
        $this->assertTrue($disk->exists('temp/identity-documents/fresh-cc.jpg'));
        $this->assertTrue($disk->exists('temp/important-documents/.gitignore'));
        $this->assertTrue($disk->exists('documents/kept.pdf'));
    }

    public function test_a_longer_session_lifetime_widens_the_window(): void
    {
        Storage::fake('local');
        config(['session.lifetime' => 72 * 60]);

        $this->putAged('temp/identity-documents/two-days.jpg', 48);

        $this->artisan('proposals:purge-abandoned-uploads')->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists('temp/identity-documents/two-days.jpg'));
    }

    public function test_dry_run_deletes_nothing(): void
    {
        Storage::fake('local');
        $this->putAged('temp/identity-documents/old-cc.jpg', 25);

        $this->artisan('proposals:purge-abandoned-uploads', ['--dry-run' => true])
            ->expectsOutputToContain('would purge: 1')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists('temp/identity-documents/old-cc.jpg'));
    }

    public function test_the_sweep_is_scheduled_daily(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'proposals:purge-abandoned-uploads'));

        $this->assertCount(1, $events);
        $this->assertSame('55 6 * * *', $events->first()->expression);
    }

    // ---- revisão do #729: o mesmo lock da retirada, e o pedido imobiliário ----

    public function test_the_lead_edit_rereads_the_stage_under_the_process_row_lock(): void
    {
        $ceo = $this->user('CEO');
        $lead = $this->leadOnProcess('Novo', $ceo);

        $locked = false;
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$locked) {
            if (str_contains($q->sql, '`proposals`') && str_contains(strtolower($q->sql), 'for update')) {
                $locked = true;
            }
        });

        $this->actingAs($ceo)->put(route('leads.update', $lead->id), $this->editPayload())->assertRedirect();

        $this->assertTrue($locked, 'a etapa tem de ser relida com lockForUpdate, como na retirada');
    }

    private function realEstateLeadOnProcess(string $stage, User $agent): \App\Models\RealEstateLead
    {
        $house = \App\Models\House::create([
            'title' => 'Casa', 'listing_type' => 'buy', 'location' => 'Rua Teste 1', 'city' => 'Lisboa',
            'property_type' => 'apartment', 'price' => 300000, 'bedrooms' => 2, 'bathrooms' => 1,
            'area' => 90, 'agent_id' => $agent->id, 'is_active' => true,
        ]);
        // Como a retirada o deixa: sem nome, email, telefone nem notas.
        $inquiry = \App\Models\RealEstateLead::create([
            'house_id' => $house->id, 'agent_id' => $agent->id,
            'inquiry_date' => now()->toDateString(), 'status' => 'interested', 'source' => 'whatsapp_contact',
        ]);
        $lead = $this->leadOnProcess($stage, $agent);
        $lead->forceFill(['real_estate_lead_id' => $inquiry->id])->save();

        return $inquiry;
    }

    private function realEstatePayload(): array
    {
        return [
            'name' => 'Joana Reposta', 'email' => 'joana@example.test', 'phone' => '912345678',
            'inquiry_date' => now()->toDateString(), 'status' => 'viewing', 'notes' => 'dados da cliente',
        ];
    }

    public function test_a_purged_real_estate_inquiry_refuses_the_agent_edit(): void
    {
        $agent = $this->user('RealEstateAgent');
        $inquiry = $this->realEstateLeadOnProcess('Recusado RGPD', $agent);

        $res = $this->actingAs($agent)
            ->putJson(route('real-estate-agent.leads.update', $inquiry->id), $this->realEstatePayload())
            ->assertStatus(403);
        $this->assertStringContainsString('Recusado RGPD', (string) $res->json('message'));

        $inquiry->refresh();
        $this->assertNull($inquiry->name);
        $this->assertNull($inquiry->email);
        $this->assertNull($inquiry->phone);
    }

    public function test_a_real_estate_inquiry_on_a_live_process_is_still_editable(): void
    {
        $agent = $this->user('RealEstateAgent');
        $inquiry = $this->realEstateLeadOnProcess('Novo', $agent);

        $this->actingAs($agent)
            ->put(route('real-estate-agent.leads.update', $inquiry->id), $this->realEstatePayload())
            ->assertStatus(302);

        $this->assertSame('Joana Reposta', $inquiry->fresh()->name);
    }

    // ---- revisão do #729: a limpeza que falha diz que falhou ----

    public function test_a_file_the_disk_refuses_to_delete_fails_the_sweep(): void
    {
        $old = now()->subHours(30)->getTimestamp();
        $disk = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $disk->shouldReceive('files')->with('temp')->andReturn([]);
        $disk->shouldReceive('allFiles')->with('temp/identity-documents')->andReturn(['temp/identity-documents/stuck.jpg']);
        $disk->shouldReceive('allFiles')->with('temp/important-documents')->andReturn([]);
        $disk->shouldReceive('lastModified')->andReturn($old);
        $disk->shouldReceive('delete')->once()->with('temp/identity-documents/stuck.jpg')->andReturn(false);
        Storage::set('local', $disk);

        $this->artisan('proposals:purge-abandoned-uploads')
            ->expectsOutputToContain('failed: 1')
            ->assertFailed();
    }

    // ---- revisão do #729: um rascunho restaurado depois da limpeza ----

    private function ccEntry(string $key, string $path): array
    {
        [$type, $index, $docType, $side] = preg_match('/^(account_holder|policyholder|insured_person)_(\d+)_(\w+)_(front|back|single)$/', $key, $m)
            ? [$m[1], (int) $m[2], $m[3], $m[4]] : ['account_holder', 0, 'cc', 'front'];

        return [
            'temp_path' => $path, 'original_name' => 'cc.jpg', 'size' => 10, 'mime_type' => 'image/jpeg',
            'titular_type' => $type, 'titular_index' => $index, 'document_type' => $docType, 'side' => $side,
            'is_mock' => false,
        ];
    }

    public function test_a_restored_draft_drops_uploads_whose_file_is_gone(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('temp/identity-documents/kept.jpg', 'CC');
        Storage::disk('local')->put('documents/other-client.pdf', 'outro cliente');
        $consultant = $this->user('Consultant');

        // A rota exige uma sessão de assistente aberta (EnsureProposalSessionExists).
        $this->withSession(['proposal' => ['steps' => []]]);
        $this->actingAs($consultant)->restoreViaAccount([
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 2],
                'proposal.first-holder' => ['name' => 'Joana'],
                'proposal.funding-cc-upload' => [],
            ],
            'cc_documents' => [
                'account_holder_0_cc_front' => $this->ccEntry('account_holder_0_cc_front', 'temp/identity-documents/kept.jpg'),
                'account_holder_0_cc_back' => $this->ccEntry('account_holder_0_cc_back', 'temp/identity-documents/swept.jpg'),
                // Um caminho fora da pasta do assistente não é um upload dele.
                'account_holder_1_cc_front' => $this->ccEntry('account_holder_1_cc_front', 'documents/other-client.pdf'),
                // Fora do modo mock, «is_mock» não conta como carregado.
                'account_holder_1_cc_back' => ['temp_path' => null, 'is_mock' => true] + $this->ccEntry('account_holder_1_cc_back', ''),
            ],
            'important_document' => ['temp_path' => 'temp/important-documents/swept.pdf', 'original_name' => 'doc.pdf', 'size' => 10, 'mime_type' => 'application/pdf'],
        ])->assertRedirect();

        // Since the LF-100554 hotfix (#747) a restored draft brings no upload
        // back at all, not even the one whose file still exists.
        $this->assertArrayNotHasKey('cc_documents', session('proposal'));
        $this->assertArrayNotHasKey('important_document', session('proposal'));
    }

    public function test_a_restored_draft_does_not_bring_back_an_important_document_that_is_still_there(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('temp/important-documents/kept.pdf', '%PDF');
        $consultant = $this->user('Consultant');

        // A rota exige uma sessão de assistente aberta (EnsureProposalSessionExists).
        $this->withSession(['proposal' => ['steps' => []]]);
        $this->actingAs($consultant)->restoreViaAccount([
            'steps' => ['proposal.business-sector' => ['business_sector' => 2]],
            'important_document' => ['temp_path' => 'temp/important-documents/kept.pdf', 'original_name' => 'doc.pdf', 'size' => 10, 'mime_type' => 'application/pdf'],
        ])->assertRedirect();

        // #747: the path came from the browser, so it never reaches the session.
        $this->assertArrayNotHasKey('important_document', session('proposal'));
    }

    /** LF-324: the local draft is imported into the account, then restored by id. */
    private function restoreViaAccount(array $draft): \Illuminate\Testing\TestResponse
    {
        $id = $this->postJson(route('proposal.drafts.import'), ['draft_data' => $draft])->assertOk()->json('id');

        return $this->post(route('proposal.restore-draft', $id));
    }

    private function mandatory(string $key): void
    {
        \App\Models\GeneralSetting::updateOrCreate(['key' => $key], ['value' => 'true', 'type' => 'boolean']);
    }

    /** This session's temp folder owner (CCDocumentController, LF-100554 / #743). */
    private const OWNER = 'lf100376ownerAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    /**
     * Since LF-100554 (#743) a wizard upload only counts when it sits in the
     * session's own temp folder and, in the insurance wizard, records the
     * person it was for. This turns the plain fixtures below into such
     * uploads, so these tests keep checking what LF-100376 adds on top: the
     * file itself must still be on the disk.
     */
    private function ownedUploads(array $session): array
    {
        $own = fn (?string $path, string $dir) => is_string($path) && str_starts_with($path, $dir.'/')
            ? $dir.'/'.self::OWNER.'/'.basename($path) : $path;
        $steps = $session['proposal']['steps'] ?? [];
        foreach ($session['proposal']['cc_documents'] ?? [] as $key => $doc) {
            $doc['temp_path'] = $own($doc['temp_path'], 'temp/identity-documents');
            // LF-100556: the funding holders record their person too.
            $step = \App\Http\Controllers\CCDocumentController::titularStep($doc['titular_type'], $doc['titular_index'], $steps);
            if ($step !== null) {
                $doc['titular_step'] = $step;
                $doc['titular_fingerprint'] = \App\Http\Controllers\CCDocumentController::titularToken($step, $steps[$step] ?? null);
                $doc['titular_name'] = $steps[$step]['name'] ?? null;
            }
            $session['proposal']['cc_documents'][$key] = $doc;
        }
        if (isset($session['proposal']['important_document'])) {
            $session['proposal']['important_document']['temp_path'] = $own($session['proposal']['important_document']['temp_path'], 'temp/important-documents');
        }

        return ['emission_temp_owner' => self::OWNER] + $session;
    }

    public function test_funding_emission_refuses_a_mandatory_cc_whose_file_is_gone(): void
    {
        Storage::fake('local');
        $this->mandatory('cc_upload_mandatory_funding');
        $consultant = $this->user('Consultant');

        $this->withSession($this->ownedUploads(['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => '2'],
                'proposal.first-holder' => ['name' => 'Joana'],
            ],
            'cc_documents' => [
                'account_holder_0_cc_front' => $this->ccEntry('account_holder_0_cc_front', 'temp/identity-documents/swept-front.jpg'),
                'account_holder_0_cc_back' => $this->ccEntry('account_holder_0_cc_back', 'temp/identity-documents/swept-back.jpg'),
            ],
            'current_route' => 'proposal.funding-emit',
            'creator_id' => $consultant->id,
        ]]));

        $this->actingAs($consultant)->withHeader('X-Inertia', 'true')
            ->post(route('proposal.funding-emit-post'))
            ->assertSessionHasErrors('cc_documents');

        $this->assertStringContainsString('Frente do documento de Joana', session('errors')->first('cc_documents'));
        $this->assertSame(0, Proposal::count());
    }

    public function test_insurance_emission_refuses_a_mandatory_cc_whose_file_is_gone(): void
    {
        Storage::fake('local');
        $this->mandatory('cc_upload_mandatory');
        $consultant = $this->user('Consultant');

        $this->withSession($this->ownedUploads(['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => '1'],
                'proposal.policyholder-question' => ['is_first_insured' => false],
                'proposal.policyholder' => ['name' => 'Joana', 'entity_type' => 'individual', 'identity_document_type' => 'cc'],
            ],
            'cc_documents' => [
                'policyholder_0_cc_front' => $this->ccEntry('policyholder_0_cc_front', 'temp/identity-documents/swept-front.jpg'),
                'policyholder_0_cc_back' => $this->ccEntry('policyholder_0_cc_back', 'temp/identity-documents/swept-back.jpg'),
            ],
            'creator_id' => $consultant->id,
        ]]));

        $this->actingAs($consultant)->withHeader('X-Inertia', 'true')
            ->post(route('proposal.insurance-submit'))
            ->assertSessionHasErrors('cc_documents');

        $this->assertStringContainsString('Frente do documento de Joana', session('errors')->first('cc_documents'));
        $this->assertSame(0, Proposal::count());
    }

    // ---- 3.ª volta: lock no pedido imobiliário, modo mock, página do CC ----

    private function recordsProposalRowLock(): \Closure
    {
        $locked = false;
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$locked) {
            if (str_contains($q->sql, '`proposals`') && str_contains(strtolower($q->sql), 'for update')) {
                $locked = true;
            }
        });

        return function () use (&$locked) {
            return $locked;
        };
    }

    public function test_the_real_estate_inquiry_edit_rereads_the_stage_under_the_process_row_lock(): void
    {
        $agent = $this->user('RealEstateAgent');
        $inquiry = $this->realEstateLeadOnProcess('Novo', $agent);
        $locked = $this->recordsProposalRowLock();

        $this->actingAs($agent)
            ->put(route('real-estate-agent.leads.update', $inquiry->id), $this->realEstatePayload())
            ->assertStatus(302);

        $this->assertTrue($locked(), 'a etapa tem de ser relida com lockForUpdate, como na retirada');
    }

    public function test_a_trainee_in_mock_mode_keeps_the_simulated_cc_and_still_emits(): void
    {
        Storage::fake('local');
        $this->mandatory('cc_upload_mandatory_funding');
        $trainee = $this->user('Trainee');
        $mockEntry = ['temp_path' => null, 'is_mock' => true] + $this->ccEntry('account_holder_0_cc_front', '');
        // LF-100556: an upload records the holder it was for.
        $mockEntry += [
            'titular_step' => 'proposal.first-holder',
            'titular_fingerprint' => \App\Http\Controllers\CCDocumentController::fundingTitularToken('proposal.first-holder', ['name' => 'Joana']),
            'titular_name' => 'Joana',
        ];

        // Since #747 restoreDraft drops every upload, so the simulated CC is the
        // one the trainee uploads again in mock mode, straight into the session.
        $this->withSession(['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 2],
                'proposal.first-holder' => ['name' => 'Joana'],
                'proposal.funding-cc-upload' => [],
            ],
            'cc_documents' => ['account_holder_0_cc_front' => $mockEntry],
        ]]);

        // O CC simulado do formando conta, e a página mostra-o como carregado.
        $page = $this->actingAs($trainee)->get(route('proposal.funding-cc-upload'))->assertOk();
        $this->assertCount(1, $page->viewData('page')['props']['existingDocuments']);

        // E a emissão de treino continua a sair.
        $this->actingAs($trainee)->withHeader('X-Inertia', 'true')
            ->post(route('proposal.funding-emit-post'))
            ->assertSessionHasNoErrors();
        $this->assertSame(0, Proposal::count());
    }

    private function wizardSessionWithOneSweptSide(string $sector): array
    {
        Storage::disk('local')->put('temp/identity-documents/'.self::OWNER.'/front.jpg', 'CC');
        $type = $sector === '2' ? 'account_holder' : 'policyholder';
        $steps = $sector === '2'
            ? ['proposal.business-sector' => ['business_sector' => '2'], 'proposal.first-holder' => ['name' => 'Joana', 'identity_document_type' => 'cc']]
            : ['proposal.business-sector' => ['business_sector' => '1'], 'proposal.policyholder-question' => ['is_first_insured' => false],
               'proposal.policyholder' => ['name' => 'Joana', 'entity_type' => 'individual', 'identity_document_type' => 'cc']];

        return $this->ownedUploads(['proposal' => [
            'steps' => $steps,
            'cc_documents' => [
                "{$type}_0_cc_front" => $this->ccEntry("{$type}_0_cc_front", 'temp/identity-documents/front.jpg'),
                "{$type}_0_cc_back" => $this->ccEntry("{$type}_0_cc_back", 'temp/identity-documents/swept.jpg'),
            ],
            'important_document' => ['temp_path' => 'temp/important-documents/swept.pdf', 'original_name' => 'doc.pdf', 'size' => 10],
            'current_route' => 'proposal.funding-details',
        ]]);
    }

    public function test_the_funding_cc_page_shows_only_files_that_still_exist(): void
    {
        Storage::fake('local');
        $consultant = $this->user('Consultant');
        $this->withSession($this->wizardSessionWithOneSweptSide('2'));

        $props = $this->actingAs($consultant)->get(route('proposal.funding-cc-upload'))->assertOk()->viewData('page')['props'];

        $this->assertSame(['front'], array_column($props['existingDocuments'], 'side'));
        $this->assertNull($props['importantDocument']);
    }

    public function test_the_insurance_cc_page_shows_only_files_that_still_exist(): void
    {
        Storage::fake('local');
        $consultant = $this->user('Consultant');
        $this->withSession($this->wizardSessionWithOneSweptSide('1'));

        $props = $this->actingAs($consultant)->get(route('proposal.insurance-cc-upload'))->assertOk()->viewData('page')['props'];

        $this->assertNotNull($props['titulars'][0]['existingFront']);
        $this->assertNull($props['titulars'][0]['existingBack']);
        $this->assertNull($props['importantDocument']);
    }
}
