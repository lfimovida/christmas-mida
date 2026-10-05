<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\InsuranceProposal;
use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Policyholder;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * LF-100415 — UMA regra para as duas portas do Cartão de Cidadão.
 *
 * O mesmo ficheiro abre-se por:
 *   porta A — CCDocumentController: documents.cc.view / .download e
 *             proposals.cc-documents.delete;
 *   porta B — DocumentsController: documents.view / .download e a gestão
 *             admin/documentos (documents.destroy / .edit / .update / .assign).
 *
 * Decisão do André de 29/09/2026: as duas aplicam a mesma regra, a mais estrita
 * cargo a cargo; a GC só nos processos atribuídos a ela (LF-148) e, nos
 * seguros, só com «Acesso a Seguros» (users.can_access_insurance).
 *
 * E (decisão 3, mesmo dia) o is_interno — a caixa «Interno (pagamento de
 * salário)» — deixa de decidir o CC em qualquer porta: o acesso é por cargo.
 *
 * O coração do ficheiro é test_both_doors_agree_and_is_interno_does_not_count():
 * para cada cenário (cargo × ligação ao processo × setor), com is_interno a 0
 * E a 1, as duas portas dão a MESMA resposta, e essa resposta é a esperada.
 */
class IdentityDocumentOneRuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Storage::fake('public');

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    // ——— Fixtures ———

    private function user(string $role, bool $interno, bool $insurance = true, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'is_interno'           => $interno,
            'can_access_insurance' => $insurance,
            'supervisor_id'        => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function insuranceProposal(User $creator): Proposal
    {
        $status = ProposalStatus::where('slug', 'insurance-pending')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'insurance-pending', 'name' => 'Pendente', 'business_sector_id' => 1])->save();
        }

        $type = InsuranceType::where('slug', 'vida-protegida')->first();
        if (!$type) {
            $type = new InsuranceType();
            $type->forceFill(['business_sector_id' => 1, 'name' => 'Vida Protegida', 'slug' => 'vida-protegida', 'rv_code' => '1', 'acronym' => 'VP'])->save();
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

        $holder = new Policyholder();
        $holder->forceFill([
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

    private function creditProposal(User $creator, ?User $gc = null): Proposal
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
            'creator_id'         => $creator->id,
            'credit_manager_id'  => $gc?->id,
            'priority'           => 'media',
            'stage'              => 'Documentos requisitados',
            'number'             => 'GC-' . uniqid(),
        ])->save();

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Titular Crédito',
            'email'               => 'titular@teste.pt',
            'phone_number'        => '910000001',
            'first_holder'        => true,
        ])->save();

        return $proposal->fresh();
    }

    /** Um CC arquivado, como DocumentStorageService o grava. */
    private function cc(Proposal $proposal): Document
    {
        $path = 'proposals/' . $proposal->id . '/cc_' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, 'conteudo-cc');

        $doc = new Document();
        $doc->forceFill([
            'name'                   => 'Cartao de Cidadao.pdf',
            'path'                   => $path,
            'size'                   => 11,
            'proposal_id'            => $proposal->id,
            'document_type'          => 'cc',
            'identity_document_type' => 'cc',
            'document_side'          => 'front',
            'is_sensitive'           => true,
            'review_status'          => 'pending',
        ])->save();

        return $doc->fresh();
    }

    /** Estado das quatro leituras: [A ver, A descarregar, B ver, B descarregar]. */
    private function reads(User $user, Document $doc): array
    {
        return [
            $this->actingAs($user)->get(route('documents.cc.view', ['id' => $doc->id]))->getStatusCode(),
            $this->actingAs($user)->get(route('documents.cc.download', ['id' => $doc->id]))->getStatusCode(),
            $this->actingAs($user)->get(route('documents.view', $doc->id))->getStatusCode(),
            $this->actingAs($user)->get(route('documents.download', $doc->id))->getStatusCode(),
        ];
    }

    /**
     * Monta o cenário e devolve [utilizador, documento].
     *
     * Ligações: 'none' (processo de um consultor qualquer), 'creator' (criado
     * pelo próprio), 'assigned' (de outro, com o próprio como responsável),
     * 'gc' (crédito: credit_manager_id = o próprio), 'team' (criado por um
     * subordinado direto do próprio).
     */
    private function scenario(string $role, bool $interno, string $link, string $sector, bool $insurance = true): array
    {
        $user = $this->user($role, $interno, $insurance);
        $stranger = $this->user('Consultant', false);

        $creator = match ($link) {
            'creator' => $user,
            'team'    => $this->user('Consultant', false, true, $user),
            default   => $stranger,
        };

        $proposal = $sector === 'credito'
            ? $this->creditProposal($creator, $link === 'gc' ? $user : null)
            : $this->insuranceProposal($creator);

        // 'assigned': criado por outro, com o próprio como responsável
        // (proposals.assigned_id) — a terceira perna do scope da LF-148.
        if ($link === 'assigned') {
            $proposal->forceFill(['assigned_id' => $user->id])->save();
        }

        return [$user, $this->cc($proposal)];
    }

    // ——— A regra única ———

    /**
     * As duas portas, a mesma resposta, e o is_interno não conta: cada cenário
     * corre DUAS vezes, com a caixa «Interno (pagamento de salário)» desligada
     * e ligada, e as duas corridas têm de dar o mesmo. true = abre (200) nas
     * QUATRO leituras; false = recusado nas quatro (403/404).
     *
     * O Coordenador Nacional é a exceção de forma, não de regra: a porta B
     * (/documentos/…) está-lhe vedada por rota (NationalCoordinatorBlockedRoutes,
     * redireciona para a página inicial), por isso só a porta A decide.
     *
     * A âncora positiva está nos próprios casos: metade abre. Um defeito que
     * feche tudo (ou abra tudo), ou que volte a ler o is_interno, cai.
     *
     * @dataProvider scenarios
     */
    public function test_both_doors_agree_and_is_interno_does_not_count(string $role, string $link, string $sector, bool $insurance, bool $opens): void
    {
        foreach ([false, true] as $interno) {
            [$user, $doc] = $this->scenario($role, $interno, $link, $sector, $insurance);

            $statuses = $this->reads($user, $doc);
            $label = ($interno ? 'interno' : 'externo') . ' ' . json_encode($statuses);

            if ($role === 'NationalCoordinator') {
                $this->assertSame([302, 302], array_slice($statuses, 2), "porta B vedada ao NC por rota: {$label}");
                $statuses = array_slice($statuses, 0, 2);
            }

            if ($opens) {
                $this->assertSame(array_fill(0, count($statuses), 200), $statuses, $label);
            } else {
                foreach ($statuses as $i => $status) {
                    $this->assertContains($status, [403, 404], "leitura #{$i} devia ser recusada: {$label}");
                }
            }
        }
    }

    public static function scenarios(): array
    {
        return [
            // Transversais — os dois setores, sem ligação nenhuma ao processo.
            'CEO seguros'                          => ['CEO', 'none', 'seguros', true, true],
            'CEO crédito'                          => ['CEO', 'none', 'credito', true, true],
            'SuperAdmin seguros'                   => ['SuperAdmin', 'none', 'seguros', true, true],
            'SuperAdmin crédito'                   => ['SuperAdmin', 'none', 'credito', true, true],
            'CreditManager seguros'                => ['CreditManager', 'none', 'seguros', true, true],
            'CreditManager crédito'                => ['CreditManager', 'none', 'credito', true, true],
            'FinancialDirector seguros'            => ['FinancialDirector', 'none', 'seguros', true, true],
            'FinancialDirector crédito'            => ['FinancialDirector', 'none', 'credito', true, true],
            // MUDOU (porta A e B, crédito): antes só com is_interno.
            'AdministrativeCoordinator seguros'    => ['AdministrativeCoordinator', 'none', 'seguros', true, true],
            'AdministrativeCoordinator crédito'    => ['AdministrativeCoordinator', 'none', 'credito', true, true],

            // GC — crédito: só atribuída (credit_manager_id) ou criadora.
            'GC atribuída, crédito'                => ['CreditTeamManager', 'gc', 'credito', true, true],
            'GC criadora, crédito'                 => ['CreditTeamManager', 'creator', 'credito', true, true],
            'GC responsável, crédito'              => ['CreditTeamManager', 'assigned', 'credito', true, true],
            'GC sem seguros atribuída, crédito'    => ['CreditTeamManager', 'gc', 'credito', false, true],
            // MUDOU (porta A): o fallback is_interno dava-lhe qualquer processo.
            'GC sem ligação, crédito'              => ['CreditTeamManager', 'none', 'credito', true, false],
            // MUDOU (porta B, interna): a estrutura dela já não conta.
            'GC, processo da estrutura, crédito'   => ['CreditTeamManager', 'team', 'credito', true, false],

            // GC — seguros: só as suas e só com «Acesso a Seguros».
            'GC com seguros, criadora, seguros'    => ['CreditTeamManager', 'creator', 'seguros', true, true],
            'GC com seguros, responsável, seguros' => ['CreditTeamManager', 'assigned', 'seguros', true, true],
            'GC sem seguros, responsável, seguros' => ['CreditTeamManager', 'assigned', 'seguros', false, false],
            // MUDOU (porta A): entrava em qualquer proposta de seguros.
            'GC com seguros, sem ligação, seguros' => ['CreditTeamManager', 'none', 'seguros', true, false],
            // NOVO (as duas portas): a caixa desligada fecha até as suas.
            'GC sem seguros, criadora, seguros'    => ['CreditTeamManager', 'creator', 'seguros', false, false],

            // Cargos fora da lista — MUDOU (porta B): o atalho $isAdmin / a
            // relação de criador abriam-lhes o CC.
            'OperationsDirector seguros'           => ['OperationsDirector', 'none', 'seguros', true, false],
            'OperationsDirector crédito'           => ['OperationsDirector', 'none', 'credito', true, false],
            'MarketingDirector criador, seguros'   => ['MarketingDirector', 'creator', 'seguros', true, false],
            'Trainee criador, crédito'             => ['Trainee', 'creator', 'credito', true, false],

            // Rede comercial — seguros: as suas / a sua equipa. MUDOU (porta
            // B, externos — todos os consultores de prod): abrem as suas.
            'Consultor dono, seguros'              => ['Consultant', 'creator', 'seguros', true, true],
            'Consultor alheio, seguros'            => ['Consultant', 'none', 'seguros', true, false],
            'Consultor responsável, seguros'       => ['Consultant', 'assigned', 'seguros', true, true],
            'TeamDirector responsável, seguros'    => ['TeamDirector', 'assigned', 'seguros', true, true],
            'TeamDirector equipa, seguros'         => ['TeamDirector', 'team', 'seguros', true, true],
            'TeamDirector dono, seguros'           => ['TeamDirector', 'creator', 'seguros', true, true],
            'TeamDirector fora, seguros'           => ['TeamDirector', 'none', 'seguros', true, false],
            'JuniorDistrictDirector equipa, seg.'  => ['JuniorDistrictDirector', 'team', 'seguros', true, true],
            'JuniorDistrictDirector fora, seg.'    => ['JuniorDistrictDirector', 'none', 'seguros', true, false],
            'Coordinator equipa, seguros'          => ['Coordinator', 'team', 'seguros', true, true],
            'Coordinator fora, seguros'            => ['Coordinator', 'none', 'seguros', true, false],
            'NationalCoordinator equipa, seguros'  => ['NationalCoordinator', 'team', 'seguros', true, true],
            'NationalCoordinator fora, seguros'    => ['NationalCoordinator', 'none', 'seguros', true, false],

            // Rede comercial — crédito: nunca. MUDOU (internos): antes abriam.
            'Consultor dono, crédito'              => ['Consultant', 'creator', 'credito', true, false],
            'Consultor responsável, crédito'       => ['Consultant', 'assigned', 'credito', true, false],
            'TeamDirector equipa, crédito'         => ['TeamDirector', 'team', 'credito', true, false],
            'TeamDirector dono, crédito'           => ['TeamDirector', 'creator', 'credito', true, false],
            'Coordinator equipa, crédito'          => ['Coordinator', 'team', 'credito', true, false],
            'NationalCoordinator equipa, crédito'  => ['NationalCoordinator', 'team', 'credito', true, false],
        ];
    }

    /**
     * O caso que motivou a decisão 3 do André, exato: um consultor EXTERNO
     * (is_interno = 0, como os 377 da staging) abre o CC da sua proposta de
     * SEGUROS pelas duas portas — a porta B recusava-lho (LF-253) — e o seu
     * processo de CRÉDITO continua fechado nas duas.
     */
    public function test_an_external_consultant_opens_his_own_insurance_cc_on_both_doors_and_no_credit_cc(): void
    {
        [$user, $doc] = $this->scenario('Consultant', false, 'creator', 'seguros');
        $this->assertSame([200, 200, 200, 200], $this->reads($user, $doc));
        $file = $this->actingAs($user)->get(route('documents.view', $doc->id))->baseResponse->getFile();
        $this->assertSame('conteudo-cc', file_get_contents($file->getPathname()));

        [$user, $doc] = $this->scenario('Consultant', true, 'creator', 'credito');
        $this->assertSame([403, 403, 403, 403], $this->reads($user, $doc));
    }

    // ——— Apagar ———

    private function deleteOnCcDoor(User $user, Document $doc): int
    {
        return $this->actingAs($user)
            ->delete(route('proposals.cc-documents.delete', ['documentId' => $doc->id]))
            ->getStatusCode();
    }

    /**
     * Apagar pela porta A segue a mesma regra que ler, e também sem is_interno.
     * (Na porta B a gestão admin/documentos recusa todos os CCs — ver
     * test_library_management_cannot_touch_a_client_cc.)
     *
     * @dataProvider deleteScenarios
     */
    public function test_delete_on_the_cc_door_follows_the_same_rule(string $role, string $link, string $sector, bool $deletes): void
    {
        foreach ([false, true] as $interno) {
            [$user, $doc] = $this->scenario($role, $interno, $link, $sector);

            $status = $this->deleteOnCcDoor($user, $doc);

            if ($deletes) {
                $this->assertSame(200, $status, "interno={$interno}");
                $this->assertDatabaseMissing('documents', ['id' => $doc->id]);
            } else {
                $this->assertContains($status, [403, 404], "interno={$interno}");
                $this->assertDatabaseHas('documents', ['id' => $doc->id]);
            }
        }
    }

    public static function deleteScenarios(): array
    {
        return [
            'AdministrativeCoordinator crédito' => ['AdministrativeCoordinator', 'none', 'credito', true],
            'FinancialDirector seguros'         => ['FinancialDirector', 'none', 'seguros', true],
            'GC atribuída, crédito'             => ['CreditTeamManager', 'gc', 'credito', true],
            'GC da estrutura, crédito'          => ['CreditTeamManager', 'team', 'credito', false],
            'Consultor dono, seguros'           => ['Consultant', 'creator', 'seguros', true],
            'Consultor dono, crédito'           => ['Consultant', 'creator', 'credito', false],
            'TeamDirector equipa, seguros'      => ['TeamDirector', 'team', 'seguros', true],
            'TeamDirector equipa, crédito'      => ['TeamDirector', 'team', 'credito', false],
            'OperationsDirector seguros'        => ['OperationsDirector', 'none', 'seguros', false],
        ];
    }

    /**
     * O apagar do painel do processo de crédito (processos/documents/{id})
     * também serve o CC. Um TeamDirector INTERNO passava o canEditProposal()
     * (is_interno + equipa) e apagava por aqui o CC de crédito que as outras
     * portas lhe recusam. Desde a LF-100446 já não apaga nada no crédito — nem
     * o CC nem os outros documentos —, com ou sem a caixa.
     */
    public function test_the_process_panel_delete_applies_the_same_rule_to_the_cc(): void
    {
        [$td, $cc] = $this->scenario('TeamDirector', true, 'team', 'credito');
        $proposal = Proposal::find($cc->proposal_id);

        $path = 'proposals/' . $proposal->id . '/recibo_' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 recibo');
        $payslip = new Document();
        $payslip->forceFill(['name' => 'Recibo.pdf', 'path' => $path, 'size' => 15, 'proposal_id' => $proposal->id])->save();

        // LF-100446: o is_interno deixou de lhe dar os outros documentos.
        $this->actingAs($td)->delete(route('process.delete-document', ['documentId' => $payslip->id]))->assertForbidden();
        $this->assertDatabaseHas('documents', ['id' => $payslip->id]);

        $this->actingAs($td)->delete(route('process.delete-document', ['documentId' => $cc->id]))->assertForbidden();
        $this->assertDatabaseHas('documents', ['id' => $cc->id]);

        // E quem a regra deixa entrar apaga-o pelo mesmo caminho.
        $this->actingAs($this->user('CreditManager', false))
            ->delete(route('process.delete-document', ['documentId' => $cc->id]))->assertSuccessful();
        $this->assertDatabaseMissing('documents', ['id' => $cc->id]);
    }

    /** Os estados exatos da GC — 403 fora da atribuição, 404 sem seguros. */
    public function test_gc_refusal_statuses_on_the_cc_door(): void
    {
        [$gc, $doc] = $this->scenario('CreditTeamManager', true, 'none', 'credito');
        $this->actingAs($gc)->get(route('documents.cc.view', ['id' => $doc->id]))->assertForbidden();

        [$gc, $doc] = $this->scenario('CreditTeamManager', true, 'creator', 'seguros', insurance: false);
        $this->actingAs($gc)->get(route('documents.cc.view', ['id' => $doc->id]))->assertNotFound();

        // Âncora: a mesma GC, a mesma proposta, com a caixa ligada — abre.
        $gc->forceFill(['can_access_insurance' => true])->save();
        $response = $this->actingAs($gc->fresh())->get(route('documents.cc.view', ['id' => $doc->id]));
        $response->assertOk();
        $this->assertSame('conteudo-cc', $response->streamedContent());
    }

    /** E na escrita da porta A (apagar) a GC fora da atribuição também para. */
    public function test_gc_outside_her_assignment_cannot_delete_a_credit_cc(): void
    {
        [$gc, $doc] = $this->scenario('CreditTeamManager', true, 'team', 'credito');
        $this->actingAs($gc)->delete(route('proposals.cc-documents.delete', ['documentId' => $doc->id]))->assertForbidden();
        $this->assertDatabaseHas('documents', ['id' => $doc->id]);

        // Âncora: atribuída, apaga.
        [$assigned, $own] = $this->scenario('CreditTeamManager', false, 'gc', 'credito');
        $this->actingAs($assigned)->delete(route('proposals.cc-documents.delete', ['documentId' => $own->id]))->assertSuccessful();
        $this->assertDatabaseMissing('documents', ['id' => $own->id]);
    }

    // ——— A gestão da biblioteca (admin/documentos) ———

    private function libraryDoc(): Document
    {
        $path = 'documents/manual_' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, 'biblioteca');

        $doc = new Document();
        $doc->forceFill(['name' => 'Manual.pdf', 'path' => $path, 'size' => 10])->save();

        return $doc->fresh();
    }

    /**
     * O Diretor de Operações entra na gestão da biblioteca, que lia QUALQUER
     * linha de documents por id: apagava o CC de um cliente, trocava-lhe o
     * ficheiro, ou atribuía-o a alguém — e a atribuição abria-o depois pela
     * porta genérica.
     */
    public function test_library_management_cannot_touch_a_client_cc(): void
    {
        $od = $this->user('OperationsDirector', true);
        $cc = $this->cc($this->insuranceProposal($this->user('Consultant', false)));
        $library = $this->libraryDoc();

        // Âncora: a mesma pessoa gere uma peça da biblioteca.
        $this->actingAs($od)->get(route('documents.edit', $library->id))->assertOk();

        $this->actingAs($od)->get(route('documents.edit', $cc->id))->assertNotFound();
        $this->actingAs($od)->patch(route('documents.update', $cc->id), ['name' => 'x'])->assertNotFound();
        $this->actingAs($od)->post(route('documents.assign', $cc->id), ['user_ids' => [$od->id]])->assertNotFound();
        $this->actingAs($od)->delete(route('documents.destroy', $cc->id))->assertNotFound();

        $this->assertDatabaseHas('documents', ['id' => $cc->id, 'name' => 'Cartao de Cidadao.pdf']);
        $this->assertDatabaseMissing('document_user', ['document_id' => $cc->id]);
        $this->assertTrue(Storage::disk('private')->exists($cc->path));
    }

    /** Nem a atribuição que já exista abre o CC a quem a regra recusa. */
    public function test_an_existing_assignment_does_not_open_a_client_cc(): void
    {
        $trainer = $this->user('Trainer', true);
        $cc = $this->cc($this->insuranceProposal($this->user('Consultant', false)));
        $library = $this->libraryDoc();
        $cc->assignedUsers()->attach($trainer->id);
        $library->assignedUsers()->attach($trainer->id);

        // Âncora: a atribuição continua a abrir a peça da biblioteca.
        $this->actingAs($trainer)->get(route('documents.view', $library->id))->assertOk();

        $this->actingAs($trainer)->get(route('documents.view', $cc->id))->assertForbidden();
    }

    /** A lista da gestão mostra a biblioteca e não os CCs dos clientes. */
    public function test_library_management_list_hides_client_ccs(): void
    {
        $ceo = $this->user('CEO', true);
        $cc = $this->cc($this->insuranceProposal($this->user('Consultant', false)));
        $slotCc = $this->slotCc($this->creditProposal($this->user('Consultant', false)));
        $library = $this->libraryDoc();
        // Um documento de processo que NÃO é de identidade, com os dois tipos a
        // NULL: é a linha que os whereNotNull do manage() impedem de sumir.
        $payslip = $this->payslip(Proposal::find($slotCc->proposal_id));

        $this->actingAs($ceo)->get(route('documents.manage'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('documents', function ($docs) use ($library, $payslip, $cc, $slotCc) {
                    $ids = collect($docs)->pluck('id');
                    $this->assertTrue($ids->contains($library->id), 'peça da biblioteca');
                    $this->assertTrue($ids->contains($payslip->id), 'documento de processo sem tipo');
                    $this->assertFalse($ids->contains($cc->id), 'CC do cliente');
                    $this->assertFalse($ids->contains($slotCc->id), 'CC carregado no pedido');

                    return true;
                }));
    }

    // ——— A terceira porta: o ZIP do processo de crédito ———

    /**
     * GET processos/{id}/docs/download-selected serve os documentos que se
     * escolhem no painel do processo — CC incluído. O Diretor de Operações,
     * interno, passava o canViewProposalDocuments() (vê todos os processos) e
     * levava por aqui o CC que as outras duas portas lhe recusam. Desde a
     * LF-100446 o ZIP segue a regra por cargo dos documentos do processo, que
     * o deixa de fora com ou sem a caixa.
     */
    public function test_the_process_zip_applies_the_same_rule_to_the_cc(): void
    {
        $proposal = $this->creditProposal($this->user('Consultant', false));
        $cc = $this->cc($proposal);

        $path = 'proposals/' . $proposal->id . '/recibo_' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 recibo');
        $payslip = new Document();
        $payslip->forceFill(['name' => 'Recibo.pdf', 'path' => $path, 'size' => 15, 'proposal_id' => $proposal->id])->save();

        $url = fn (array $ids) => "/processos/{$proposal->id}/docs/download-selected?ids=" . implode(',', $ids);

        $od = $this->user('OperationsDirector', true);
        $this->actingAs($od)->get($url([$payslip->id]))->assertForbidden();
        $this->actingAs($od)->get($url([$cc->id]))->assertForbidden();

        // O Diretor Financeiro (cargo transversal nas duas regras) leva os dois.
        $this->actingAs($this->user('FinancialDirector', false))->get($url([$payslip->id, $cc->id]))->assertOk();

        // E quem a regra deixa entrar leva o CC pelo mesmo caminho.
        $this->actingAs($this->user('CEO', false))->get($url([$cc->id]))->assertOk();
    }
    // ——— O CC que o cliente carrega no pedido «Cartão de Cidadão» ———

    /**
     * O CC enviado pelo cliente (link público de documentos, ou guardado do
     * WhatsApp) no pedido «Cartão de Cidadão» de um processo de crédito:
     * document_type 'funding_required', funding_required_document_id desse
     * pedido. O painel mostra-o na secção do CC e ccRequirementMet() conta-o.
     */
    private function slotCc(Proposal $proposal): Document
    {
        $slot = \App\Models\FundingRequiredDocument::firstOrCreate(
            ['financing_type' => 'Crédito Pessoal', 'title' => 'Cartão de Cidadão'],
            ['order' => 1, 'is_required' => true, 'is_per_holder' => true],
        );
        $holder = AccountHolder::where('funding_proposal_id', FundingProposal::where('proposal_id', $proposal->id)->value('id'))->first();

        $path = 'proposals/' . $proposal->id . '/slot_cc_' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, 'cc-do-cliente');

        $doc = new Document();
        $doc->forceFill([
            'name'                         => 'CC frente.pdf',
            'path'                         => $path,
            'size'                         => 13,
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $holder?->id,
            'document_type'                => 'funding_required',
            'funding_required_document_id' => $slot->id,
            'document_side'                => 'front',
            'is_sensitive'                 => true,
            'submitted_at'                 => now(),
            'review_status'                => 'pending',
        ])->save();

        return $doc->fresh();
    }

    private function payslip(Proposal $proposal): Document
    {
        $path = 'proposals/' . $proposal->id . '/recibo_' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 recibo');
        $doc = new Document();
        $doc->forceFill(['name' => 'Recibo.pdf', 'path' => $path, 'size' => 15, 'proposal_id' => $proposal->id])->save();

        return $doc->fresh();
    }

    /**
     * Revisão A (30/09): o CC carregado no pedido não era «documento de
     * identidade» para a regra — pela porta B o Diretor de Operações lia-o, um
     * TeamDirector interno lia o da sua equipa no crédito, a gestão
     * admin/documentos editava-o, e o ZIP e o apagar do processo caíam no
     * is_interno. Agora é a mesma regra em todas.
     */
    public function test_a_cc_uploaded_into_the_cc_slot_follows_the_same_rule(): void
    {
        $proposal = $this->creditProposal($this->user('Consultant', false));
        $slotCc = $this->slotCc($proposal);
        $payslip = $this->payslip($proposal);

        // Âncora: a equipa de crédito abre-o pela porta B.
        $cm = $this->user('CreditManager', false);
        $response = $this->actingAs($cm)->get(route('documents.view', $slotCc->id));
        $response->assertOk();
        $this->assertSame('cc-do-cliente', file_get_contents($response->baseResponse->getFile()->getPathname()));

        $od = $this->user('OperationsDirector', true);
        $this->actingAs($od)->get(route('documents.view', $slotCc->id))->assertForbidden();
        $this->actingAs($od)->get(route('documents.edit', $slotCc->id))->assertNotFound();
        $zip = fn (array $ids) => "/processos/{$proposal->id}/docs/download-selected?ids=" . implode(',', $ids);
        // LF-100446: o ZIP já lhe recusa o processo inteiro.
        $this->actingAs($od)->get($zip([$payslip->id]))->assertForbidden();
        $this->actingAs($od)->get($zip([$slotCc->id]))->assertForbidden();

        // A rede comercial, mesmo interna e com o processo na equipa, fica fora
        // do crédito — a ler e a apagar pelo painel.
        [$td] = $this->scenario('TeamDirector', true, 'none', 'seguros');
        $proposal->forceFill(['creator_id' => $this->user('Consultant', false, true, $td)->id])->save();
        $this->actingAs($td)->get(route('documents.view', $payslip->id))->assertForbidden();
        $this->actingAs($td)->get(route('documents.view', $slotCc->id))->assertForbidden();
        $this->actingAs($td)->delete(route('process.delete-document', ['documentId' => $slotCc->id]))->assertForbidden();
        $this->assertDatabaseHas('documents', ['id' => $slotCc->id]);
    }

    // ——— Carregar pela porta A ———

    /**
     * Carregar um CC numa proposta existente (proposals.cc-documents.upload)
     * segue a mesma regra, também sem is_interno.
     *
     * @dataProvider uploadScenarios
     */
    public function test_upload_on_the_cc_door_follows_the_same_rule(string $role, string $link, string $sector, bool $insurance, bool $uploads): void
    {
        foreach ([false, true] as $interno) {
            [$user, $doc] = $this->scenario($role, $interno, $link, $sector, $insurance);
            $proposal = Proposal::find($doc->proposal_id);

            $titular = $sector === 'credito'
                ? ['titular_type' => 'account_holder', 'titular_id' => AccountHolder::where('funding_proposal_id', FundingProposal::where('proposal_id', $proposal->id)->value('id'))->value('id')]
                : ['titular_type' => 'policyholder', 'titular_id' => Policyholder::where('insurance_proposal_id', InsuranceProposal::where('proposal_id', $proposal->id)->value('id'))->value('id')];

            $before = Document::where('proposal_id', $proposal->id)->count();
            $status = $this->actingAs($user)->post(route('proposals.cc-documents.upload', ['proposalId' => $proposal->id]), $titular + [
                'file'          => \Illuminate\Http\UploadedFile::fake()->create('cc.pdf', 10, 'application/pdf'),
                'document_type' => 'cc',
                'side'          => 'back',
            ])->getStatusCode();

            if ($uploads) {
                $this->assertSame(200, $status, "interno={$interno}");
                $this->assertSame($before + 1, Document::where('proposal_id', $proposal->id)->count());
            } else {
                $this->assertContains($status, [403, 404], "interno={$interno}");
                $this->assertSame($before, Document::where('proposal_id', $proposal->id)->count());
            }
        }
    }

    public static function uploadScenarios(): array
    {
        return [
            'AdministrativeCoordinator crédito' => ['AdministrativeCoordinator', 'none', 'credito', true, true],
            'GC atribuída, crédito'             => ['CreditTeamManager', 'gc', 'credito', true, true],
            'GC sem ligação, crédito'           => ['CreditTeamManager', 'none', 'credito', true, false],
            'GC sem seguros, criadora, seguros' => ['CreditTeamManager', 'creator', 'seguros', false, false],
            'Consultor dono, seguros'           => ['Consultant', 'creator', 'seguros', true, true],
            'Consultor dono, crédito'           => ['Consultant', 'creator', 'credito', true, false],
            'TeamDirector equipa, crédito'      => ['TeamDirector', 'team', 'credito', true, false],
            'OperationsDirector seguros'        => ['OperationsDirector', 'none', 'seguros', true, false],
        ];
    }
}
