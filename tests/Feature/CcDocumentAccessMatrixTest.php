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
 * — OperationsDirector, MarketingDirector, RealEstateAgent, Trainee —
 * carregava ou apagava o CC de QUALQUER proposta de seguros, por id.
 *
 * A matriz corre sobre uma proposta de seguros criada por um consultor sem
 * qualquer relação com o utilizador que a pede, que é o caso interessante.
 *
 * LF-100123 alargou a matriz aos outros dois chamadores — GET
 * documentos/cc/{id}/visualizar e /descarregar, que são os caminhos de LEITURA
 * do Cartão de Cidadão — ao utilizador SEM cargo nenhum
 * (getRoleNames()->first() === null não é apanhado por nenhum in_array()/===
 * da função) e ao mesmo cenário num processo de CRÉDITO com utilizadores
 * INTERNOS, onde o segundo guard (checkCreditDocumentsAccess) deixa passar e o
 * default-deny volta a ser a única decisão.
 *
 * DECISÃO DO ANDRÉ, 05/09/2026 (LF-100191): a pergunta que o LF-100123 deixou
 * em aberto — se o default-deny cortou alguém legítimo — tem resposta.
 * FinancialDirector e CreditTeamManager DEVEM ver os Cartões de Cidadão; o
 * acesso transversal da direção financeira e da equipa de crédito é
 * intencional. Os dois passaram do grupo recusado para o autorizado, com o
 * mesmo alcance do CEO. Todos os outros — OperationsDirector,
 * MarketingDirector, AcademyDirector, Trainer, NorthCoordinator,
 * SouthCoordinator, RealEstateAgent, Trainee e o utilizador sem cargo —
 * continuam recusados, e é isso que a metade de baixo desta matriz garante.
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
        // can_access_insurance explícito (LF-100415): a coluna tem default
        // TRUE na base, mas o modelo que o factory devolve não o relê — e o
        // actingAs() usa esse modelo, com o atributo a null (= sem seguros).
        $user = User::factory()->create(['is_interno' => $interno, 'can_access_insurance' => true]);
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
        // Decisão do André de 05/09/2026 (LF-100191): FinancialDirector e
        // CreditTeamManager SAÍRAM desta lista — ver allowedRoles(). Todos os
        // que aqui ficam continuam recusados; acrescentar um cargo à
        // allow-list é uma decisão da L&F, escrita no controlador e aqui, e
        // não algo que aconteça por omissão.
        return [
            'OperationsDirector' => ['OperationsDirector'],
            'MarketingDirector'  => ['MarketingDirector'],
            'RealEstateAgent'    => ['RealEstateAgent'],
            'Trainee'            => ['Trainee'],
            'AcademyDirector'    => ['AcademyDirector'],
            'Trainer'            => ['Trainer'],
            // Estes dois nunca estiveram em nenhuma das listas e caíam por
            // baixo autorizados; ficam explicitamente no default-deny.
            'NorthCoordinator'   => ['NorthCoordinator'],
            'SouthCoordinator'   => ['SouthCoordinator'],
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
            // LF-100191, decisão do André de 05/09/2026: a direção financeira
            // vê os Cartões de Cidadão de forma transversal — também numa
            // proposta de SEGUROS sem qualquer ligação a ela, que é a proposta
            // em que esta matriz corre.
            'FinancialDirector'         => ['FinancialDirector'],
            // A CreditTeamManager SAIU daqui na LF-100415 (decisão do André de
            // 29/09/2026): uma regra para as duas portas, e para a GC essa
            // regra é só os processos atribuídos a ela. Ver
            // tests/Feature/IdentityDocumentOneRuleTest.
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

    // ——— LF-100123: os caminhos de LEITURA (ver e descarregar) ———
    //
    // Os quatro chamadores de checkProposalAccess() são upload, delete, view e
    // download. Até aqui a matriz só cobria os dois de ESCRITA; a exposição que
    // o cartão descreve é a de leitura — o CC de um cliente, por id, sem
    // qualquer ligação ao processo. Estes testes fecham essa metade.

    private function viewCc(User $user, Document $document)
    {
        return $this->actingAs($user)->get(
            route('documents.cc.view', ['id' => $document->id])
        );
    }

    private function downloadCc(User $user, Document $document)
    {
        return $this->actingAs($user)->get(
            route('documents.cc.download', ['id' => $document->id])
        );
    }

    /** @dataProvider deniedRoles */
    public function test_role_cannot_view_a_cc_document(string $role): void
    {
        $document = $this->makeCcDocument();

        $response = $this->viewCc($this->user($role), $document);

        $response->assertNotFound();
        // Não é só o estado: a recusa não pode trazer o ficheiro no corpo.
        $this->assertNull($response->headers->get('Content-Disposition'));
    }

    /** @dataProvider deniedRoles */
    public function test_role_cannot_download_a_cc_document(string $role): void
    {
        $document = $this->makeCcDocument();

        $response = $this->downloadCc($this->user($role), $document);

        $response->assertNotFound();
        // Não é só o estado: a recusa não pode trazer o ficheiro no corpo.
        $this->assertNull($response->headers->get('Content-Disposition'));
    }

    /** Consultor que não é dono e diretor de equipa fora da equipa: 403, não o ficheiro. */
    public function test_a_scoped_role_outside_its_scope_cannot_read_the_cc(): void
    {
        $document = $this->makeCcDocument();

        $this->viewCc($this->user('Consultant', interno: false), $document)->assertForbidden();
        $this->downloadCc($this->user('TeamDirector', interno: false), $document)->assertForbidden();
    }

    /** @dataProvider allowedRoles */
    public function test_role_can_still_read_a_cc_document(string $role): void
    {
        $document = $this->makeCcDocument();
        $user = $this->user($role);

        $view = $this->viewCc($user, $document);
        $view->assertSuccessful();
        $this->assertSame('conteudo', $view->streamedContent());

        $this->downloadCc($user, $document)->assertSuccessful();
    }

    /** O dono do processo lê o CC do seu cliente — é o caminho legítimo. */
    public function test_the_owning_consultant_can_still_read_the_cc(): void
    {
        $document = $this->makeCcDocument();

        $this->viewCc($this->owner, $document)->assertSuccessful();
        $this->downloadCc($this->owner, $document)->assertSuccessful();
    }

    // ——— LF-100123: utilizador SEM cargo nenhum ———
    //
    // getRoleNames()->first() devolve null e nenhum dos in_array()/=== o
    // apanha: é exatamente o input que saía por baixo dos três `if`. Um
    // utilizador sem cargo existe na prática (conta criada antes da
    // atribuição, ou cargo removido).

    public function test_a_user_with_no_role_at_all_is_refused_everywhere(): void
    {
        $nobody = User::factory()->create(['is_interno' => true]);
        $this->assertTrue($nobody->getRoleNames()->isEmpty());

        $document = $this->makeCcDocument();

        $this->viewCc($nobody, $document)->assertNotFound();
        $this->downloadCc($nobody, $document)->assertNotFound();
        $this->deleteDoc($nobody, $document)->assertNotFound();
        $this->upload($nobody)->assertNotFound();

        $this->assertDatabaseHas('documents', ['id' => $document->id]);
        $this->assertSame(1, Document::where('proposal_id', $this->proposal->id)->count());
    }

    // ——— LF-100123: a mesma matriz num processo de CRÉDITO ———
    //
    // No crédito o segundo guard (checkCreditDocumentsAccess) recusa quem não é
    // is_interno — o que faz um teste só de seguros parecer suficiente e não é:
    // um cargo INTERNO fora das listas passa esse segundo guard e fica outra vez
    // dependente apenas do default-deny do checkProposalAccess(). Estes casos
    // correm com is_interno = true de propósito.

    /** Um CC arquivado num processo de crédito, ligado ao titular da conta. */
    private function makeCreditCcDocument(Proposal $proposal, \App\Models\AccountHolder $holder): Document
    {
        $path = 'proposals/' . $proposal->id . '/cc_' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, 'conteudo');

        $doc = new Document();
        $doc->forceFill([
            'name'                   => 'Cartao de Cidadao.pdf',
            'path'                   => $path,
            'size'                   => 8,
            'proposal_id'            => $proposal->id,
            'account_holder_id'      => $holder->id,
            'document_type'          => 'cc',
            'identity_document_type' => 'cc',
            'document_side'          => 'front',
            'is_sensitive'           => true,
            'review_status'          => 'pending',
        ])->save();

        return $doc->fresh();
    }

    /**
     * @dataProvider deniedInternalRoles
     */
    public function test_internal_role_cannot_reach_a_credit_cc_document(string $role): void
    {
        $ctm = $this->user('CreditTeamManager');
        [$proposal, $holder] = $this->makeFundingProposalFor($ctm);
        $document = $this->makeCreditCcDocument($proposal, $holder);

        $intruder = $this->user($role, interno: true);
        $this->assertTrue($intruder->is_interno, 'o caso interessante é o utilizador INTERNO');

        $this->viewCc($intruder, $document)->assertNotFound();
        $this->downloadCc($intruder, $document)->assertNotFound();
        $this->deleteDoc($intruder, $document)->assertNotFound();

        $this->actingAs($intruder)->post(
            route('proposals.cc-documents.upload', ['proposalId' => $proposal->id]),
            [
                'file'          => UploadedFile::fake()->create('cc.pdf', 10, 'application/pdf'),
                'titular_type'  => 'account_holder',
                'titular_id'    => $holder->id,
                'document_type' => 'cc',
                'side'          => 'back',
            ]
        )->assertNotFound();

        $this->assertDatabaseHas('documents', ['id' => $document->id]);
        $this->assertSame(1, Document::where('proposal_id', $proposal->id)->count());
    }

    /**
     * Cargos internos que não estão em ramo nenhum do checkProposalAccess() e
     * que o checkCreditDocumentsAccess() deixaria passar por serem is_interno.
     *
     * O FinancialDirector saiu desta lista em 05/09/2026 (decisão do André,
     * LF-100191): passou a estar na allow-list, e o caso dele no crédito está
     * agora em test_the_financial_director_reads_a_credit_cc_document().
     */
    public static function deniedInternalRoles(): array
    {
        return [
            'MarketingDirector'  => ['MarketingDirector'],
            'AcademyDirector'    => ['AcademyDirector'],
            'OperationsDirector' => ['OperationsDirector'],
            'NorthCoordinator'   => ['NorthCoordinator'],
            'SouthCoordinator'   => ['SouthCoordinator'],
            'Trainer'            => ['Trainer'],
        ];
    }

    /** A GC do processo continua a LER o CC do seu processo de crédito (LF-148). */
    public function test_the_ctm_still_reads_the_cc_of_her_own_credit_process(): void
    {
        $ctm = $this->user('CreditTeamManager');
        [$proposal, $holder] = $this->makeFundingProposalFor($ctm);
        $document = $this->makeCreditCcDocument($proposal, $holder);

        $this->viewCc($ctm, $document)->assertSuccessful();
        $this->downloadCc($ctm, $document)->assertSuccessful();
    }

    /** E o CEO lê em qualquer setor. */
    public function test_the_ceo_still_reads_a_credit_cc_document(): void
    {
        $ctm = $this->user('CreditTeamManager');
        [$proposal, $holder] = $this->makeFundingProposalFor($ctm);
        $document = $this->makeCreditCcDocument($proposal, $holder);

        $this->viewCc($this->user('CEO'), $document)->assertSuccessful();
        $this->downloadCc($this->user('SuperAdmin'), $document)->assertSuccessful();
    }

    // ——— LF-100191: a decisão do André no caminho de CRÉDITO ———

    /**
     * A direção financeira lê o CC de um processo de crédito com que não tem
     * ligação nenhuma — e COM is_interno = false, que é o ponto do teste.
     *
     * O checkProposalAccess() deixa-a passar pela allow-list, mas quem decide
     * a seguir é o checkCreditDocumentsAccess(): sem o ramo explícito do
     * FinancialDirector ela cairia no `if (!$user->is_interno) abort(403)`, e
     * is_interno entrou na base com ->default(false) e nunca foi preenchido
     * para trás. Ou seja: o acesso que o André confirmou dependeria de uma
     * caixa que ninguém manteve. Mesma razão pela qual o
     * DocumentsController::userCanSeeProposal() a põe à frente daquele portão.
     */
    public function test_the_financial_director_reads_a_credit_cc_document(): void
    {
        $ctm = $this->user('CreditTeamManager');
        [$proposal, $holder] = $this->makeFundingProposalFor($ctm);
        $document = $this->makeCreditCcDocument($proposal, $holder);

        $fd = $this->user('FinancialDirector', interno: false);
        $this->assertFalse((bool) $fd->is_interno, 'o caso interessante é o is_interno por preencher');

        $view = $this->viewCc($fd, $document);
        $view->assertSuccessful();
        $this->assertSame('conteudo', $view->streamedContent());

        $this->downloadCc($fd, $document)->assertSuccessful();
    }

    /** E na escrita também: carrega e apaga o CC do processo de crédito. */
    public function test_the_financial_director_writes_on_a_credit_cc_document(): void
    {
        $ctm = $this->user('CreditTeamManager');
        [$proposal, $holder] = $this->makeFundingProposalFor($ctm);
        $document = $this->makeCreditCcDocument($proposal, $holder);

        $fd = $this->user('FinancialDirector', interno: false);

        $this->actingAs($fd)->post(
            route('proposals.cc-documents.upload', ['proposalId' => $proposal->id]),
            [
                'file'          => UploadedFile::fake()->create('cc.pdf', 10, 'application/pdf'),
                'titular_type'  => 'account_holder',
                'titular_id'    => $holder->id,
                'document_type' => 'cc',
                'side'          => 'back',
            ]
        )->assertSuccessful();

        $this->deleteDoc($fd, $document)->assertSuccessful();
        $this->assertDatabaseMissing('documents', ['id' => $document->id]);
    }

    /**
     * Uma GC INTERNA que não está atribuída ao processo alcançava o CC de
     * qualquer processo de crédito, pelo fallback genérico is_interno. Esse
     * fallback acabou na LF-100415 (decisão do André de 29/09/2026: a GC só
     * nos processos atribuídos a ela, nas duas portas). A âncora é
     * test_the_ctm_still_reads_the_cc_of_her_own_credit_process.
     */
    public function test_an_internal_ctm_outside_her_assignment_is_refused_in_credit(): void
    {
        $owner = $this->user('CreditTeamManager');
        [$proposal, $holder] = $this->makeFundingProposalFor($owner);
        $document = $this->makeCreditCcDocument($proposal, $holder);

        $this->viewCc($owner, $document)->assertSuccessful();

        $other = $this->user('CreditTeamManager', interno: true);

        $this->viewCc($other, $document)->assertForbidden();
        $this->downloadCc($other, $document)->assertForbidden();
    }

    /**
     * E a linha que a decisão do André NÃO atravessa: uma GC marcada como
     * EXTERNA, fora da sua atribuição, continua a levar 403 no crédito. Ao
     * contrário do FinancialDirector, a CreditTeamManager não foi posta à
     * frente do portão is_interno — ninguém pediu para dar o CC de qualquer
     * processo de crédito a uma GC externa.
     */
    public function test_an_external_ctm_outside_her_assignment_is_still_refused_in_credit(): void
    {
        $owner = $this->user('CreditTeamManager');
        [$proposal, $holder] = $this->makeFundingProposalFor($owner);
        $document = $this->makeCreditCcDocument($proposal, $holder);

        $external = $this->user('CreditTeamManager', interno: false);

        $this->viewCc($external, $document)->assertForbidden();
        $this->downloadCc($external, $document)->assertForbidden();
        $this->assertDatabaseHas('documents', ['id' => $document->id]);
    }

    // ═══════════════════════════════════════════════════════════════════
    // Revisão adversarial do #288 (06/09/2026)
    //
    // A matriz acima cria os utilizadores com is_interno = true (o default do
    // helper user()). Na base de dados a coluna entrou com ->default(false) e
    // nunca foi preenchida para trás — o próprio PR usa esse argumento para pôr
    // o FinancialDirector à frente do portão is_interno. Logo, as linhas reais
    // do pessoal parecem-se com interno: false, e não com as do factory: metade
    // da matriz estava a ser provada com uma distribuição que produção não tem.
    // Estes casos correm a matriz com a distribuição de produção.
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Nos SEGUROS o checkCreditDocumentsAccess() é no-op, por isso a lista de
     * topo decide sozinha e o is_interno não entra na conta. Aqui a
     * distribuição de produção não muda nada — e é preciso dizê-lo com um
     * teste, porque é o que torna o caso do CRÉDITO (a seguir) diferente.
     *
     * @dataProvider allowedRoles
     */
    public function test_allowed_role_reads_an_insurance_cc_with_the_production_default_of_is_interno(string $role): void
    {
        $document = $this->makeCcDocument();
        $user = $this->user($role, interno: false);

        $this->viewCc($user, $document)->assertSuccessful();
        $this->downloadCc($user, $document)->assertSuccessful();
    }

    /**
     * No CRÉDITO o segundo guard corre, e aí o is_interno decide. Os cargos
     * transversais — os que a lista de topo do checkProposalAccess() deixa
     * passar em qualquer setor e que não têm scope de atribuição — têm de
     * chegar ao CC de um processo de crédito TAMBÉM com a caixa por ticar,
     * senão o acesso depende de uma coluna que ninguém manteve. É exatamente
     * o argumento com que o #288 pôs lá o FinancialDirector; o SuperAdmin
     * ficou de fora e caía no abort(403).
     *
     * @dataProvider crossSectorRoles
     */
    public function test_cross_sector_role_reads_a_credit_cc_with_the_production_default_of_is_interno(string $role): void
    {
        $ctm = $this->user('CreditTeamManager');
        [$proposal, $holder] = $this->makeFundingProposalFor($ctm);
        $document = $this->makeCreditCcDocument($proposal, $holder);

        $user = $this->user($role, interno: false);
        $this->assertFalse((bool) $user->is_interno);

        $view = $this->viewCc($user, $document);
        $view->assertSuccessful();
        $this->assertSame('conteudo', $view->streamedContent());

        $this->downloadCc($user, $document)->assertSuccessful();
    }

    /**
     * Os cargos da allow-list de topo que não têm scope próprio em lado nenhum:
     * são transversais aos dois setores por decisão escrita (CEO/CreditManager
     * de sempre, FinancialDirector desde 05/09/2026), e o SuperAdmin porque vê
     * tudo em toda a aplicação.
     *
     * A CreditTeamManager NÃO está aqui de propósito: no crédito ela tem scope
     * de atribuição e, fora dele, o #288 mantém-na dependente do is_interno —
     * ver test_an_external_ctm_outside_her_assignment_is_still_refused_in_credit().
     *
     * O AdministrativeCoordinator também não: está na lista de topo mas no
     * crédito continua a depender do is_interno — decisão pendente da L&F,
     * pinada em test_an_external_administrative_coordinator_is_refused_in_credit().
     */
    public static function crossSectorRoles(): array
    {
        return [
            'SuperAdmin'        => ['SuperAdmin'],
            'CEO'               => ['CEO'],
            'CreditManager'     => ['CreditManager'],
            'FinancialDirector' => ['FinancialDirector'],
            // LF-100415 (decisão do André, 29/09/2026).
            'AdministrativeCoordinator' => ['AdministrativeCoordinator'],
        ];
    }

    /**
     * O AdministrativeCoordinator num processo de CRÉDITO com a caixa
     * is_interno por ticar — o estado de produção — levava 403 do antigo
     * checkCreditDocumentsAccess(). O André respondeu à pergunta que este
     * teste pinava (LF-100415, 29/09/2026): sim, e o is_interno deixa de
     * decidir o acesso ao CC. A âncora de recusa no mesmo documento é o
     * consultor externo, que continua fora do crédito.
     */
    public function test_an_external_administrative_coordinator_reads_a_credit_cc(): void
    {
        $ctm = $this->user('CreditTeamManager');
        [$proposal, $holder] = $this->makeFundingProposalFor($ctm);
        $document = $this->makeCreditCcDocument($proposal, $holder);

        $consultant = $this->user('Consultant', interno: false);
        $this->viewCc($consultant, $document)->assertForbidden();

        $ac = $this->user('AdministrativeCoordinator', interno: false);

        $this->viewCc($ac, $document)->assertSuccessful();
        $this->downloadCc($ac, $document)->assertSuccessful();
    }

    /**
     * O alargamento de 05/09 tinha dado à CreditTeamManager qualquer CC de
     * seguros, mesmo marcada como EXTERNA — nos seguros não havia portão
     * is_interno. A LF-100415 (decisão do André de 29/09/2026) fechou-o: nos
     * seguros a GC só abre as propostas dela, e só com «Acesso a Seguros».
     * A direção financeira, transversal, é a âncora na mesma proposta.
     */
    public function test_an_external_ctm_no_longer_reaches_an_insurance_cc_that_is_not_hers(): void
    {
        $document = $this->makeCcDocument();

        $externalCtm = $this->user('CreditTeamManager', interno: false);
        $externalFd  = $this->user('FinancialDirector', interno: false);

        $this->viewCc($externalFd, $document)->assertSuccessful();
        $this->viewCc($externalCtm, $document)->assertForbidden();
        $this->downloadCc($externalCtm, $document)->assertForbidden();
    }

    /**
     * Um Document sem proposta — o CC de um candidato da Academia
     * (candidate_id), um documento de um imóvel, uma peça da biblioteca — pedido
     * nas rotas de CC. $document->proposal é null e os dois guards recebem um
     * parâmetro tipado como Proposal: o TypeError não é uma Exception, escapa ao
     * catch(\Exception) do controlador e sai 500.
     *
     * Duas coisas erradas: os guards nunca chegam a correr (a recusa por
     * omissão não decide nada) e o 500 distingue «id existe mas não é de
     * proposta» de «id não existe», que é o oráculo de existência que o 404 do
     * default-deny se dá ao trabalho de não dar.
     */
    public function test_a_cc_route_refuses_a_document_that_has_no_proposal(): void
    {
        $path = 'candidates/cc_' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, 'conteudo');

        $orphan = new Document();
        $orphan->forceFill([
            'name'                   => 'Cartao de Cidadao.pdf',
            'path'                   => $path,
            'size'                   => 8,
            'document_type'          => 'cc',
            'identity_document_type' => 'cc',
            'is_sensitive'           => true,
        ])->save();

        $this->viewCc($this->user('MarketingDirector'), $orphan->fresh())->assertNotFound();
        $this->downloadCc($this->user('MarketingDirector'), $orphan->fresh())->assertNotFound();
        $this->deleteDoc($this->user('MarketingDirector'), $orphan->fresh())->assertNotFound();

        // Um cargo da allow-list também não pode passar: sem proposta não há
        // nada a autorizar, e sem a guarda o apagar saía 500 com a mensagem.
        $ceo = $this->user('CEO');
        $this->viewCc($ceo, $orphan->fresh())->assertNotFound();
        $this->downloadCc($ceo, $orphan->fresh())->assertNotFound();
        $this->deleteDoc($ceo, $orphan->fresh())->assertNotFound();
        $this->assertDatabaseHas('documents', ['id' => $orphan->id]);
    }

    // ═══════════════════════════════════════════════════════════════════
    // A SEGUNDA PORTA: /documentos/{id}/ver e /documentos/{id}/descarregar
    //
    // O mesmo ficheiro — a mesma linha da tabela documents — também é servido
    // pelo DocumentsController, que decide por canAccessDocument() /
    // userCanSeeProposal() e NÃO por esta matriz. A CCDocumentDisplay.jsx usa
    // as duas rotas lado a lado (:192 — o CC que o cliente carregou no slot
    // «Documentos pedidos» vai pela rota genérica; :294 idem), por isso não é
    // teórico.
    //
    // As duas listas não coincidem, e divergem nos DOIS sentidos. Fica pinado
    // aqui para que a decisão do André seja avaliada nas duas portas.
    // ═══════════════════════════════════════════════════════════════════

    /**
     * O OperationsDirector é um dos que «continuam recusados» na rota de CC, e
     * até à LF-100415 lia o MESMO Cartão de Cidadão pela rota genérica (o
     * atalho $isAdmin do canAccessDocument()). Agora as duas portas recusam.
     * Âncora: o dono do processo interno lê pela rota genérica.
     */
    public function test_a_role_denied_on_the_cc_route_is_denied_on_the_generic_route_too(): void
    {
        $document = $this->makeCcDocument();
        $this->owner->forceFill(['is_interno' => true])->save();

        $this->actingAs($this->owner->fresh())
            ->get(route('documents.view', $document->id))
            ->assertSuccessful();

        $od = $this->user('OperationsDirector');

        $this->viewCc($od, $document)->assertNotFound();

        $this->actingAs($od)
            ->get(route('documents.view', $document->id))
            ->assertForbidden();
    }

    /**
     * E ao contrário: a CreditTeamManager, fora da atribuição, era aceite na
     * rota de CC e recusada na genérica. Com a LF-100415 as duas recusam.
     */
    public function test_a_ctm_outside_her_assignment_is_refused_on_both_routes(): void
    {
        $document = $this->makeCcDocument();
        $ctm = $this->user('CreditTeamManager');

        $this->viewCc($ctm, $document)->assertForbidden();

        $this->actingAs($ctm)
            ->get(route('documents.view', $document->id))
            ->assertForbidden();
    }

    /**
     * LF-100200 (varredura do #309, 28/09): o mesmo carregamento num processo
     * retirado — já expurgado — é recusado e não deixa nada no disco. O
     * controlo é test_the_ctm_still_uploads_on_her_own_credit_process: a mesma
     * CTM, o mesmo pedido, processo vivo.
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
