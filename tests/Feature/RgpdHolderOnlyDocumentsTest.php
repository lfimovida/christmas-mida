<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100657 (auditoria #66) — documentos ligados só a um titular.
 *
 * Um documento com account_holder_id e sem proposal_id (linhas de código
 * antigo) é do titular para as leituras (Proposal, painel do processo), mas a
 * retirada do RGPD e «Eliminar Processo» só selecionavam por proposal_id: o
 * ficheiro ficava no disco. Agora entram os dois, e um documento de OUTRO
 * processo nunca entra.
 */
class RgpdHolderOnlyDocumentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        Storage::fake('private');
        Storage::fake('public');
    }

    public function test_withdrawal_purges_a_document_linked_only_to_the_holder(): void
    {
        [$proposal, $consent, $holder] = $this->makeConsentedProcess('9101');
        $holderOnly = $this->plantDocument(null, $holder->id, 'documents/legacy/cc-titular.pdf');
        $ofProcess = $this->plantDocument($proposal->id, $holder->id, 'documents/proc/recibo.pdf');

        [$other] = $this->makeConsentedProcess('9102');
        // Um documento de outro processo que aponta (por erro antigo) para este titular.
        $foreign = $this->plantDocument($other->id, $holder->id, 'documents/other/recibo.pdf');

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        foreach ([$holderOnly, $ofProcess] as $doc) {
            Storage::disk('private')->assertMissing($doc->path);
            $doc->refresh();
            $this->assertNotNull($doc->purged_at, "documento #{$doc->id} não ficou expurgado");
            $this->assertNull($doc->path);
            $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $doc->name);
        }

        Storage::disk('private')->assertExists($foreign->path);
        $this->assertNull($foreign->fresh()->purged_at);
    }

    public function test_a_refused_disk_delete_leaves_the_row_unpurged_so_it_can_be_found_again(): void
    {
        [$proposal, $consent, $holder] = $this->makeConsentedProcess('9103');
        $doc = $this->plantDocument(null, $holder->id, 'documents/legacy/cc-preso.pdf');

        // Os discos não lançam: uma remoção recusada é só um false.
        $realDisk = Storage::disk('private');
        $disk = Mockery::mock($realDisk)->makePartial();
        $disk->shouldReceive('delete')->andReturn(false);
        Storage::set('private', $disk);

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $doc->refresh();
        $this->assertNull($doc->purged_at, 'o ficheiro ficou no disco: a linha não pode dizer que foi expurgado');
        $this->assertSame('documents/legacy/cc-preso.pdf', $doc->path);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $doc->name);

        // LF-100657 (validation): the erasure is not complete while the file is
        // on disk, so its intent stays for mida:reconcile-erasures to retry.
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_PENDING_ERASURE, $result);
        $this->assertTrue(RgpdConsentWithdrawalService::hasPendingErasure((int) $proposal->id), 'nada voltava a tentar apagar o ficheiro');

        // The disk works again: the retry purges the row and closes the intent.
        Storage::set('private', $realDisk);
        RgpdConsentWithdrawalService::reconcileWithdrawal((int) $proposal->id);

        $doc->refresh();
        $this->assertNotNull($doc->purged_at);
        $this->assertNull($doc->path);
        $this->assertFalse($realDisk->exists('documents/legacy/cc-preso.pdf'));
        $this->assertFalse(RgpdConsentWithdrawalService::hasPendingErasure((int) $proposal->id));
    }

    public function test_eliminar_processo_deletes_the_file_of_a_holder_only_document(): void
    {
        [$proposal, , $holder] = $this->makeConsentedProcess('9104');
        $holderOnly = $this->plantDocument(null, $holder->id, 'documents/legacy/cc-apagar.pdf');
        $ofProcess = $this->plantDocument($proposal->id, null, 'documents/proc/apagar.pdf');

        [$other, , $otherHolder] = $this->makeConsentedProcess('9105');
        $untouched = $this->plantDocument(null, $otherHolder->id, 'documents/legacy/cc-outro.pdf');

        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $this->actingAs($ceo)->delete(route('process.delete', ['id' => $proposal->id]));
        $this->assertNull(Proposal::find($proposal->id), 'o processo não foi apagado');

        Storage::disk('private')->assertMissing($holderOnly->path);
        Storage::disk('private')->assertMissing($ofProcess->path);
        Storage::disk('private')->assertExists($untouched->path);
        $this->assertNotNull(Document::find($untouched->id));
    }

    public function test_eliminar_processo_rolls_back_when_the_disk_refuses_a_file(): void
    {
        // LF-100657 (ronda 2): apagar a linha com o ficheiro ainda no disco
        // deixava um ficheiro sem dono. Escolha: o processo inteiro fica (a
        // transação desfaz-se), o admin vê porquê e pode tentar de novo.
        [$proposal, , $holder] = $this->makeConsentedProcess('9106');
        $doc = $this->plantDocument($proposal->id, $holder->id, 'documents/proc/preso.pdf');

        $disk = Mockery::mock(Storage::disk('private'))->makePartial();
        $disk->shouldReceive('delete')->andReturn(false);
        Storage::set('private', $disk);

        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $this->actingAs($ceo)->deleteJson(route('process.delete', ['id' => $proposal->id]))
            ->assertStatus(500)
            ->assertJsonPath('message', \App\Exceptions\DocumentFileNotDeletedException::MESSAGE);

        $this->assertNotNull(Proposal::find($proposal->id), 'o processo não pode desaparecer com um ficheiro por apagar');
        $this->assertNotNull(Document::find($doc->id));
        $this->assertNotNull(AccountHolder::find($holder->id));
        Storage::disk('private')->assertExists($doc->path);
    }

    public function test_delete_document_keeps_the_row_when_the_disk_refuses(): void
    {
        [$proposal] = $this->makeConsentedProcess('9107');
        $doc = $this->plantDocument($proposal->id, null, 'documents/proc/linha.pdf');

        $disk = Mockery::mock(Storage::disk('private'))->makePartial();
        $disk->shouldReceive('delete')->andReturn(false);
        Storage::set('private', $disk);

        $this->assertFalse(\App\Services\DocumentStorageService::deleteDocument($doc));
        $this->assertNotNull(Document::find($doc->id));
    }

    private function plantDocument(?int $proposalId, ?int $holderId, string $path): Document
    {
        $doc = Document::create([
            'name' => 'CC da titular.pdf',
            'path' => $path,
            'size' => 12,
            'url' => null,
            'is_public' => false,
            'proposal_id' => $proposalId,
            'account_holder_id' => $holderId,
        ]);
        Storage::disk('private')->put($path, '%PDF-1.4 dummy');

        return $doc;
    }

    /** @return array{0: Proposal, 1: ProposalRgpdConsent, 2: AccountHolder} */
    private function makeConsentedProcess(string $number): array
    {
        foreach ([
            ['funding-pending-validation', 'Pendente de Validação'],
            ['funding-rgpd-rejected', 'Recusado RGPD'],
        ] as [$slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill([
                    'slug' => $slug,
                    'name' => $name,
                    'business_sector_id' => 2,
                ])->save();
            }
        }

        $creator = User::factory()->create();
        $creator->assignRole('CreditManager');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'creator_id' => $creator->id,
            'stage' => 'Simulação banco',
            'priority' => 'media',
            'number' => $number,
        ]);

        $details = FundingProposal::create([
            'proposal_id' => $proposal->id,
            'financing_type' => 'Crédito Habitação',
            'requested_capital' => 187500,
        ]);

        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'Titular Teste',
            'email' => 'titular@teste.invalid',
            'phone_number' => '910000000',
            'first_holder' => true,
        ]);
        $holder->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_name' => 'Titular Teste',
            'client_email' => 'titular@teste.invalid',
            'client_nif' => '245678913',
            'token' => bin2hex(random_bytes(16)),
            'sent_at' => now()->subDay(),
            'signed_at' => now()->subHours(2),
        ])->save();

        return [$proposal->fresh(), $consent->fresh(), $holder];
    }
}
