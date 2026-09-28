<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\InsuranceProposal;
use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Policyholder;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Quem pode carregar e APAGAR o Cartão de Cidadão de uma proposta —
 * POST processos/{id}/cc-documents e DELETE processos/cc-documents/{docId}.
 *
 * O buraco: CCDocumentController::checkProposalAccess() eram três `if` e o fim
 * da função. Sem default-deny, um cargo que não caísse em nenhum dos três saía
 * por baixo — autorizado. As rotas levam só `web` + Authenticate e o alvo é lido
 * sem qualquer scope (Proposal::findOrFail / Document::findOrFail), e como
 * checkCreditDocumentsAccess() é um no-op para business_sector_id != 2, nas
 * propostas de SEGUROS aquela função era a decisão de acesso inteira.
 *
 * Resultado: qualquer utilizador autenticado com um cargo fora das três listas
 * — FinancialDirector, OperationsDirector, MarketingDirector, RealEstateAgent,
 * Trainee — carregava ou apagava o CC de QUALQUER proposta de seguros, por id.
 *
 * A matriz corre sobre uma proposta de seguros criada por um consultor sem
 * qualquer relação com o utilizador que a pede, que é o caso interessante.
 */
class CcDocumentAccessMatrixTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Proposal $proposal;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Storage::fake('public');

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);

        $this->owner = User::factory()->create(['is_interno' => false]);
        $this->owner->assignRole('Consultant');

        $this->proposal = $this->makeInsuranceProposal($this->owner);
    }

    // ——— Fixtures ———

    private function makeInsuranceProposal(User $creator): Proposal
    {
        $status = ProposalStatus::where('slug', 'insurance-pending')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'insurance-pending',
                'name'               => 'Pendente',
                'business_sector_id' => 1,
            ])->save();
        }

        $type = InsuranceType::where('slug', 'vida-protegida')->first();
        if (!$type) {
            $type = new InsuranceType();
            $type->forceFill([
                'business_sector_id' => 1,
                'name'               => 'Vida Protegida',
                'slug'               => 'vida-protegida',
                'rv_code'            => '1',
                'acronym'            => 'VP',
            ])->save();
        }

        $splitting = PaymentSplitting::where('name', 'Anual')->first();
        if (!$splitting) {
            $splitting = new PaymentSplitting();
            $splitting->forceFill(['name' => 'Anual', 'order' => 1, 'rv_code' => 1])->save();
        }

        $proposal = new Proposal();
        $proposal->forceFill([
            'business_sector_id' => 1,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'priority'           => 'media',
            'stage'              => 'Novo',
            'number'             => 'SEG-' . uniqid(),
        ])->save();

        $details = new InsuranceProposal();
        $details->forceFill([
            'proposal_id'                => $proposal->id,
            'insurance_type_id'          => $type->id,
            'policyholder_first_insured' => true,
            'iban'                       => 'PT50000000000000000000000',
            'payment_splitting_id'       => $splitting->id,
        ])->save();

        (new Policyholder())->forceFill([
            'insurance_proposal_id' => $details->id,
            'name'                  => 'Ana Ferreira',
            'taxpayer_number'       => '123456789',
            'email'                 => 'ana@teste.pt',
            'phone_number'          => '912345678',
            'address'               => 'Rua Teste 1',
            'zip_code'              => '1000-001',
        ])->save();

        return $proposal->fresh();
    }

    private function policyholderId(): int
    {
        return Policyholder::whereHas(
            'insuranceProposal',
            fn ($q) => $q->where('proposal_id', $this->proposal->id)
        )->firstOrFail()->id;
    }

    /** Um CC já arquivado, como DocumentStorageService o grava. */
    private function makeCcDocument(): Document
    {
        $path = 'proposals/' . $this->proposal->id . '/cc_' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, 'conteudo');

        $doc = new Document();
        $doc->forceFill([
            'name'                   => 'Cartao de Cidadao.pdf',
            'path'                   => $path,
            'size'                   => 8,
            'proposal_id'            => $this->proposal->id,
            'policyholder_id'        => $this->policyholderId(),
            'document_type'          => 'cc',
            'identity_document_type' => 'cc',
            'document_side'          => 'front',
            'is_sensitive'           => true,
            'review_status'          => 'pending',
        ])->save();

        return $doc->fresh();
    }

    private function user(string $role, bool $interno = true): User
    {
        $user = User::factory()->create(['is_interno' => $interno]);
        $user->assignRole($role);

        return $user;
    }

    private function upload(User $user)
    {
        return $this->actingAs($user)->post(
            route('proposals.cc-documents.upload', ['proposalId' => $this->proposal->id]),
            [
                'file'          => UploadedFile::fake()->create('cc.pdf', 10, 'application/pdf'),
                'titular_type'  => 'policyholder',
                'titular_id'    => $this->policyholderId(),
                'document_type' => 'cc',
                'side'          => 'front',
            ]
        );
    }

    private function deleteDoc(User $user, Document $document)
    {
        return $this->actingAs($user)->delete(
            route('proposals.cc-documents.delete', ['documentId' => $document->id])
        );
    }

    // ——— A matriz: cargos que TÊM de ser recusados ———

    /**
     * Os seis cargos que passavam por baixo dos três `if`. Todos ficam agora no
     * default-deny — 404, como ProcessManagementController::checkAccess().
     *
     * @dataProvider deniedRoles
     */
    public function test_role_cannot_upload_a_cc_document(string $role): void
    {
        $this->upload($this->user($role))->assertNotFound();

        $this->assertSame(
            0,
            Document::where('proposal_id', $this->proposal->id)->count(),
            "o cargo {$role} carregou um documento de identidade que não devia"
        );
    }

    /** @dataProvider deniedRoles */
    public function test_role_cannot_delete_a_cc_document(string $role): void
    {
        $document = $this->makeCcDocument();

        $this->deleteDoc($this->user($role), $document)->assertNotFound();

        $this->assertDatabaseHas('documents', ['id' => $document->id]);
    }

    public static function deniedRoles(): array
    {
        return [
            'FinancialDirector'  => ['FinancialDirector'],
            'OperationsDirector' => ['OperationsDirector'],
            'MarketingDirector'  => ['MarketingDirector'],
            'RealEstateAgent'    => ['RealEstateAgent'],
            'Trainee'            => ['Trainee'],
            'AcademyDirector'    => ['AcademyDirector'],
            // Estes dois nunca estiveram em nenhuma das listas e caíam por
            // baixo autorizados; ficam explicitamente no default-deny.
            'NorthCoordinator'   => ['NorthCoordinator'],
            'SouthCoordinator'   => ['SouthCoordinator'],
            // A CTM só existe no crédito: numa proposta de SEGUROS o
            // checkCreditDocumentsAccess é no-op e nada lhe daria scope —
            // ver os testes de crédito abaixo para o caminho onde ela passa.
            'CreditTeamManager'  => ['CreditTeamManager'],
        ];
    }

    // ——— A matriz: cargos com scope, recusados FORA do seu âmbito ———

    /** Um consultor que não é o dono continua a levar 403 (o `if` já existia). */
    public function test_a_consultant_who_is_not_the_owner_is_refused(): void
    {
        $this->upload($this->user('Consultant', interno: false))->assertForbidden();
        $this->assertSame(0, Document::where('proposal_id', $this->proposal->id)->count());
    }

    /** Um diretor de equipa sem o criador na sua equipa também. */
    public function test_a_team_director_outside_the_team_is_refused(): void
    {
        $this->upload($this->user('TeamDirector', interno: false))->assertForbidden();
        $this->assertSame(0, Document::where('proposal_id', $this->proposal->id)->count());
    }

    /**
     * O 403 do apagar deixou de ser mascarado como 500: o catch genérico do
     * delete() engolia a HttpException dos guards e devolvia
     * "Falha ao eliminar documento" com 500.
     */
    public function test_a_refused_delete_is_a_clear_status_not_a_500(): void
    {
        $document = $this->makeCcDocument();

        $this->deleteDoc($this->user('Consultant', interno: false), $document)->assertForbidden();
        $this->assertDatabaseHas('documents', ['id' => $document->id]);
    }

    // ——— A matriz: cargos que TÊM de continuar a passar ———

    /** @dataProvider allowedRoles */
    public function test_role_can_still_upload_a_cc_document(string $role): void
    {
        $this->upload($this->user($role))->assertSuccessful();

        $this->assertSame(
            1,
            Document::where('proposal_id', $this->proposal->id)->count(),
            "o cargo {$role} deixou de conseguir carregar um documento de identidade"
        );
    }

    /** @dataProvider allowedRoles */
    public function test_role_can_still_delete_a_cc_document(string $role): void
    {
        $document = $this->makeCcDocument();

        $this->deleteDoc($this->user($role), $document)->assertSuccessful();

        $this->assertDatabaseMissing('documents', ['id' => $document->id]);
    }

    public static function allowedRoles(): array
    {
        return [
            'SuperAdmin'                => ['SuperAdmin'],
            'CEO'                       => ['CEO'],
            'CreditManager'             => ['CreditManager'],
            'AdministrativeCoordinator' => ['AdministrativeCoordinator'],
        ];
    }

    /** E o dono do processo continua a poder carregar o CC do seu cliente. */
    public function test_the_owning_consultant_can_still_upload(): void
    {
        $this->upload($this->owner)->assertSuccessful();

        $this->assertSame(1, Document::where('proposal_id', $this->proposal->id)->count());
    }

    // ——— CreditTeamManager: o único setor dela é o crédito (LF-148) ———

    /** Um processo de crédito atribuído à própria CTM, com um titular. */
    private function makeFundingProposalFor(User $ctm): array
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = new Proposal();
        $proposal->forceFill([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->owner->id,
            'credit_manager_id'  => $ctm->id,
            'priority'           => 'media',
            'stage'              => 'Documentos requisitados',
            'number'             => 'GC-' . uniqid(),
        ])->save();

        $details = \App\Models\FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        $holder = new \App\Models\AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Titular Crédito',
            'email'               => 'titular@teste.pt',
            'phone_number'        => '910000001',
            'first_holder'        => true,
        ])->save();

        return [$proposal->fresh(), $holder->fresh()];
    }

    /** No crédito, atribuído a si, a CTM continua a gerir os CC (LF-148). */
    public function test_the_ctm_still_uploads_on_her_own_credit_process(): void
    {
        $ctm = $this->user('CreditTeamManager');
        [$proposal, $holder] = $this->makeFundingProposalFor($ctm);

        $this->actingAs($ctm)->post(
            route('proposals.cc-documents.upload', ['proposalId' => $proposal->id]),
            [
                'file'          => UploadedFile::fake()->create('cc.pdf', 10, 'application/pdf'),
                'titular_type'  => 'account_holder',
                'titular_id'    => $holder->id,
                'document_type' => 'cc',
                'side'          => 'front',
            ]
        )->assertSuccessful();

        $this->assertSame(1, Document::where('proposal_id', $proposal->id)->count());
    }

    /**
     * LF-100200 (varredura do #309, 28/09): o mesmo carregamento num processo
     * retirado — já expurgado — é recusado e não deixa nada no disco. O teste
     * de cima é o controlo: a mesma CTM, o mesmo pedido, processo vivo.
     */
    public function test_no_cc_is_stored_on_a_process_withdrawn_from_rgpd(): void
    {
        $ctm = $this->user('CreditTeamManager');
        [$proposal, $holder] = $this->makeFundingProposalFor($ctm);
        Proposal::whereKey($proposal->id)->update(['stage' => 'Recusado RGPD']);

        $this->actingAs($ctm)->post(
            route('proposals.cc-documents.upload', ['proposalId' => $proposal->id]),
            [
                'file'          => UploadedFile::fake()->create('cc.pdf', 10, 'application/pdf'),
                'titular_type'  => 'account_holder',
                'titular_id'    => $holder->id,
                'document_type' => 'cc',
                'side'          => 'front',
            ]
        )->assertForbidden();

        $this->assertSame(0, Document::where('proposal_id', $proposal->id)->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }
}
