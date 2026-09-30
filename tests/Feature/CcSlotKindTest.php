<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Seguimento da LF-100415: o pedido «Cartão de Cidadão» de um processo de
 * crédito reconhece-se por uma chave estável (funding_required_documents.kind
 * = 'cc') e não pelo título, que a L&F edita em Admin → Documentos exigidos.
 *
 * Com o título como chave, renomear o pedido («Cartão de Cidadão (frente e
 * verso)») tirava o CC que o cliente lá carrega da regra de acesso aos
 * documentos de identidade: o Diretor de Operações voltava a abri-lo pela
 * porta B, e a gestão admin/documentos voltava a poder editá-lo.
 */
class CcSlotKindTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function user(string $role, bool $interno = true): User
    {
        $user = User::factory()->create(['is_interno' => $interno, 'can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function ccSlot(string $type = 'Crédito Pessoal'): FundingRequiredDocument
    {
        return FundingRequiredDocument::firstOrCreate(
            ['financing_type' => $type, 'title' => FundingRequiredDocument::CC_TITLE],
            ['order' => 1, 'is_required' => true, 'is_per_holder' => true],
        );
    }

    /** [proposta, documento carregado no pedido $slot] */
    private function processWithSlotUpload(FundingRequiredDocument $slot): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }

        $proposal = new Proposal();
        $proposal->forceFill([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->user('Consultant', false)->id,
            'priority'           => 'media',
            'stage'              => 'Documentos requisitados',
            'number'             => 'GC-' . uniqid(),
        ])->save();

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => $slot->financing_type,
            'requested_capital' => 100000,
        ]);
        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Titular Crédito',
            'email'               => 'titular@teste.pt',
            'phone_number'        => '910000001',
            'first_holder'        => true,
        ])->save();

        $path = 'proposals/' . $proposal->id . '/slot_' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, 'ficheiro-do-pedido');

        $doc = new Document();
        $doc->forceFill([
            'name'                         => 'Pedido.pdf',
            'path'                         => $path,
            'size'                         => 18,
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $holder->id,
            'document_type'                => 'funding_required',
            'funding_required_document_id' => $slot->id,
            'document_side'                => 'front',
            'is_sensitive'                 => true,
            'submitted_at'                 => now(),
            'review_status'                => 'pending',
        ])->save();

        return [$proposal->fresh(), $doc->fresh()];
    }

    public function test_a_cc_slot_is_born_with_the_key_and_other_requests_are_not(): void
    {
        $cc = $this->ccSlot();
        $irs = FundingRequiredDocument::create(['financing_type' => 'Crédito Pessoal', 'title' => 'Declaração de IRS', 'order' => 2]);

        $this->assertSame(FundingRequiredDocument::KIND_CC, $cc->fresh()->kind);
        $this->assertTrue($cc->fresh()->isCcSlot());
        $this->assertNull($irs->fresh()->kind);
        $this->assertFalse($irs->fresh()->isCcSlot());
    }

    /**
     * O caso que motivou a mudança: a L&F renomeia o pedido em admin e o CC
     * carregado nele continua a ser documento de identidade em todas as portas.
     */
    public function test_renaming_the_cc_slot_in_admin_keeps_the_client_cc_protected(): void
    {
        $slot = $this->ccSlot();
        [, $cc] = $this->processWithSlotUpload($slot);

        // Renomear pela página de admin (CEO), como a L&F o faria.
        $ceo = $this->user('CEO');
        $this->actingAs($ceo)->put(route('admin.required-documents.update'), [
            'list'  => 'funding',
            'type'  => 'Crédito Pessoal',
            'items' => [[
                'id' => $slot->id, 'title' => 'Documento de identificação (frente e verso)',
                'subtitle' => null, 'is_required' => true, 'is_per_holder' => true,
            ]],
        ])->assertSessionHasNoErrors();
        $this->assertSame('Documento de identificação (frente e verso)', $slot->fresh()->title);
        $this->assertSame(FundingRequiredDocument::KIND_CC, $slot->fresh()->kind, 'o nome muda, a chave fica');

        // Âncora: a equipa de crédito continua a abri-lo.
        $this->actingAs($this->user('CreditManager'))
            ->get(route('documents.view', $cc->id))->assertOk();

        // E quem a regra recusa continua recusado.
        $od = $this->user('OperationsDirector');
        $this->actingAs($od)->get(route('documents.view', $cc->id))->assertForbidden();
        $this->actingAs($ceo)->get(route('documents.edit', $cc->id))->assertNotFound();
        $this->actingAs($ceo)->get(route('documents.manage'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('documents', fn ($docs) => !collect($docs)->pluck('id')->contains($cc->id)));
    }

    /**
     * Um segundo pedido com o título do CC no mesmo tipo (depois de o original
     * ter sido renomeado) não passa a ser outro CC: cada tipo tem um só.
     */
    public function test_a_type_never_gets_a_second_cc_slot(): void
    {
        $slot = $this->ccSlot();
        $slot->update(['title' => 'Documento de identificação']);

        $again = FundingRequiredDocument::create(['financing_type' => 'Crédito Pessoal', 'title' => FundingRequiredDocument::CC_TITLE, 'order' => 9]);
        $this->assertNull($again->fresh()->kind);
        $this->assertSame(1, FundingRequiredDocument::forType('Crédito Pessoal')->ccSlot()->count());

        // Âncora: noutro tipo, o mesmo título nasce com a chave.
        $other = FundingRequiredDocument::create(['financing_type' => 'Nova Aquisição', 'title' => FundingRequiredDocument::CC_TITLE, 'order' => 1]);
        $this->assertSame(FundingRequiredDocument::KIND_CC, $other->fresh()->kind);
    }

    /**
     * E o contrário: um pedido que não é o do CC, mesmo que alguém lhe dê o
     * título do CC depois de criado, não passa a documento de identidade. Âncora
     * e prova de que é a chave que decide, não o título.
     */
    public function test_the_title_alone_no_longer_makes_a_request_the_cc_slot(): void
    {
        $other = FundingRequiredDocument::create(['financing_type' => 'Crédito Pessoal', 'title' => 'Recibos de vencimento', 'order' => 3]);
        $other->update(['title' => FundingRequiredDocument::CC_TITLE]);
        [, $doc] = $this->processWithSlotUpload($other);

        // O Diretor de Operações abre documentos de processo comuns pela porta B.
        $this->actingAs($this->user('OperationsDirector'))
            ->get(route('documents.view', $doc->id))->assertOk();
    }

    /** A migração marca os pedidos existentes, que nasceram antes da coluna. */
    public function test_the_migration_backfills_existing_cc_requests(): void
    {
        $slot = $this->ccSlot();
        $irs = FundingRequiredDocument::create(['financing_type' => 'Crédito Pessoal', 'title' => 'Declaração de IRS', 'order' => 2]);
        DB::table('funding_required_documents')->update(['kind' => null]);

        $migration = require database_path('migrations/2026_10_01_090000_add_kind_to_funding_required_documents.php');
        $migration->up();

        $this->assertSame(FundingRequiredDocument::KIND_CC, $slot->fresh()->kind);
        $this->assertNull($irs->fresh()->kind);
    }

    /** A regra do processo (CC com frente e verso) também segue a chave. */
    public function test_cc_requirement_follows_the_key_after_a_rename(): void
    {
        // Um tipo que não é o de recurso (Crédito Pessoal): prova a primeira
        // leitura do ccRequirementMet, não o fallback.
        $this->ccSlot();
        $slot = $this->ccSlot('Nova Aquisição');
        [$proposal] = $this->processWithSlotUpload($slot);
        $proposal->loadProposalDetails();

        // Só a frente: o requisito não está cumprido.
        $this->assertFalse($proposal->ccRequirementMet());

        $slot->update(['title' => 'Documento de identificação']);
        $proposal = $proposal->fresh();
        $proposal->loadProposalDetails();
        $this->assertFalse($proposal->ccRequirementMet(), 'renomeado continua a pedir frente E verso');

        // Âncora: com o verso, cumpre.
        $back = Document::find(Document::where('proposal_id', $proposal->id)->value('id'))->replicate();
        $back->forceFill(['document_side' => 'back', 'path' => 'proposals/x/back.pdf'])->save();
        $proposal = $proposal->fresh();
        $proposal->loadProposalDetails();
        $this->assertTrue($proposal->ccRequirementMet());
    }
    /**
     * O seeder apagava as linhas cujo título não está na lista: um CC
     * renomeado era apagado e os CCs carregados nele perdiam o pedido (FK
     * nullOnDelete), saindo da regra de identidade. Agora fica.
     */
    public function test_the_seeder_keeps_a_renamed_cc_slot_and_its_uploads(): void
    {
        $this->seed(\Database\Seeders\FundingRequiredDocumentsSeeder::class);
        $slot = FundingRequiredDocument::forType('Crédito Pessoal')->ccSlot()->firstOrFail();
        $slot->update(['title' => 'Documento de identificação']);
        [, $cc] = $this->processWithSlotUpload($slot);

        $this->seed(\Database\Seeders\FundingRequiredDocumentsSeeder::class);

        $this->assertNotNull($slot->fresh(), 'o pedido do CC renomeado não é apagado');
        $this->assertSame($slot->id, $cc->fresh()->funding_required_document_id);
        $this->assertSame(1, FundingRequiredDocument::forType('Crédito Pessoal')->ccSlot()->count(), 'nem ganha um gémeo');
        $this->assertSame(0, FundingRequiredDocument::forType('Crédito Pessoal')->where('title', FundingRequiredDocument::CC_TITLE)->count(),
            'nem um pedido comum com o título antigo ao lado');
        // Âncora: o seeder correu — os outros pedidos do tipo existem.
        $this->assertGreaterThan(1, FundingRequiredDocument::forType('Crédito Pessoal')->count());
    }
}
