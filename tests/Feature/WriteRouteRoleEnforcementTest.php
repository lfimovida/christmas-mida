<?php

namespace Tests\Feature;

use App\Models\BankContact;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * LF-100159 — o lado do comportamento.
 *
 * WriteRouteAuthorizationTest garante que cada rota que escreve DECLARA a sua
 * autorização. Este garante que a declaração serve para alguma coisa: para cada
 * grupo de rotas em que o middleware foi subido para a rota, um cargo errado é
 * recusado e o cargo certo não é.
 *
 * Sem o par, o primeiro teste seria satisfeito por um middleware que deixa
 * passar toda a gente.
 *
 * Nota sobre a forma da recusa: RoleMiddleware devolve 403 quando o pedido
 * espera JSON (ou é `api/*`) e, caso contrário, redireciona para a homepage com
 * uma mensagem de erro. As duas são recusas; assertDenied() aceita as duas de
 * propósito, porque o que está a ser testado é o acesso, não o formato.
 */
class WriteRouteRoleEnforcementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
        Storage::fake('private');
        Storage::fake('public');
    }

    // ——— Definições gerais (role:CEO|SuperAdmin) ———

    public function test_general_settings_write_is_denied_to_the_wrong_role(): void
    {
        $this->assertDenied(
            $this->actingAs($this->userWithRole('Consultant'))
                ->put('/admin/definicoes-gerais', ['dashboards_available' => true])
        );
    }

    public function test_general_settings_write_is_not_denied_to_the_ceo(): void
    {
        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('CEO'))
                ->put('/admin/definicoes-gerais', ['dashboards_available' => true])
        );
    }

    // ——— Definições de comissões (role:CEO|SuperAdmin|FinancialDirector) ———

    public function test_commission_settings_write_is_denied_to_the_wrong_role(): void
    {
        $this->assertDenied(
            $this->actingAs($this->userWithRole('Consultant'))
                ->post('/admin/definicoes-comissoes', [])
        );
    }

    public function test_commission_settings_write_is_not_denied_to_the_financial_director(): void
    {
        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('FinancialDirector'))
                ->post('/admin/definicoes-comissoes', [])
        );
    }

    // ——— Conteúdo da homepage (role:CEO|SuperAdmin|MarketingDirector) ———

    public function test_homepage_content_write_is_denied_to_the_wrong_role(): void
    {
        $this->assertDenied(
            $this->actingAs($this->userWithRole('Consultant'))
                ->put('/admin/conteudo-homepage', [])
        );
    }

    public function test_homepage_content_write_is_not_denied_to_the_marketing_director(): void
    {
        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('MarketingDirector'))
                ->put('/admin/conteudo-homepage', [])
        );
    }

    // ——— Comissões: web-api (role:CEO|FinancialDirector) ———

    public function test_commission_month_publish_is_denied_to_the_wrong_role(): void
    {
        $this->actingAs($this->userWithRole('Consultant'))
            ->postJson('/web-api/commission-publish/2026/9')
            ->assertStatus(403);
    }

    public function test_commission_month_publish_is_not_denied_to_the_financial_director(): void
    {
        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('FinancialDirector'))
                ->postJson('/web-api/commission-publish/2026/9')
        );
    }

    // ——— Recibos de comissões (role:CEO|FinancialDirector), api/* → 403 JSON ———

    public function test_marking_a_commission_paid_is_denied_to_the_wrong_role(): void
    {
        $commission = $this->makeCommission($this->userWithRole('Consultant'));

        $this->actingAs($this->userWithRole('TeamDirector'))
            ->post("/api/commissions/{$commission->id}/mark-paid")
            ->assertStatus(403);
    }

    /**
     * O oráculo de existência: antes desta alteração o `findOrFail` corria
     * ANTES da verificação de cargo, por isso um id inexistente devolvia 404 e
     * um existente 403 — e a diferença dizia a quem não podia ver se a comissão
     * existe. Agora as duas respostas são 403.
     */
    public function test_marking_an_unknown_commission_paid_does_not_leak_whether_it_exists(): void
    {
        $existing = $this->makeCommission($this->userWithRole('Consultant'));
        $intruder = $this->userWithRole('TeamDirector');

        $onExisting = $this->actingAs($intruder)->post("/api/commissions/{$existing->id}/mark-paid");
        $onMissing = $this->actingAs($intruder)->post('/api/commissions/999999/mark-paid');

        $onExisting->assertStatus(403);
        $onMissing->assertStatus(403);
    }

    /**
     * O mesmo, só com a defesa do controlador (sem o `role:` da rota, que
     * recusa primeiro e esconderia a ordem cargo→registo do markPaid/markUnpaid).
     */
    public function test_the_controller_checks_the_role_before_looking_the_commission_up(): void
    {
        $intruder = $this->userWithRole('TeamDirector');

        foreach (['mark-paid', 'mark-unpaid'] as $action) {
            $this->actingAs($intruder)
                ->withoutMiddleware(\App\Http\Middleware\RoleMiddleware::class)
                ->post("/api/commissions/999999/{$action}")
                ->assertStatus(403);
        }
    }

    public function test_marking_a_commission_paid_is_not_denied_to_the_financial_director(): void
    {
        $commission = $this->makeCommission($this->userWithRole('Consultant'));

        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('FinancialDirector'))
                ->post("/api/commissions/{$commission->id}/mark-paid")
        );
    }

    // ——— Criar processo de crédito (role: lista da gestão + coordenação) ———

    public function test_creating_a_credit_process_is_denied_to_the_wrong_role(): void
    {
        $this->assertDenied(
            $this->actingAs($this->userWithRole('MarketingDirector'))->post('/processos/criar', [])
        );
    }

    public function test_creating_a_credit_process_is_not_denied_to_a_team_director(): void
    {
        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('TeamDirector'))->post('/processos/criar', [])
        );
    }

    /**
     * O `role:` da rota tem de deixar entrar exatamente quem o controlador
     * deixa: a lista do store() mudou depois de o PR a copiar (o LF-100323
     * juntou NorthCoordinator e SouthCoordinator) e a cópia ficou para trás.
     * Para cada cargo, o veredicto só do controlador (sem o RoleMiddleware)
     * tem de ser o mesmo que o da pilha inteira.
     */
    public function test_creating_a_credit_process_route_and_controller_agree_for_every_role(): void
    {
        $roles = \Spatie\Permission\Models\Role::pluck('name')->all();
        $this->assertContains('NorthCoordinator', $roles);

        $admitted = [];
        $disagree = [];
        foreach ($roles as $role) {
            $user = $this->userWithRole($role);

            $controller = $this->actingAs($user)
                ->withoutMiddleware(\App\Http\Middleware\RoleMiddleware::class)
                ->post('/processos/criar', []);
            // 404: ProcessManagementAccess (checkAccess) esconde o módulo; 403: a lista de cargos.
            $controllerRefuses = in_array($controller->status(), [403, 404], true);

            $this->withMiddleware(\App\Http\Middleware\RoleMiddleware::class);
            $full = $this->actingAs($user)->post('/processos/criar', []);
            $fullRefuses = in_array($full->status(), [403, 404], true) || $full->isRedirect(route('homepage'));

            if (! $controllerRefuses) {
                $admitted[] = $role;
            }
            if ($controllerRefuses !== $fullRefuses) {
                $disagree[] = "{$role}: controlador ".($controllerRefuses ? 'recusa' : 'aceita').', rota '.($fullRefuses ? 'recusa' : 'aceita');
            }
        }

        $this->assertContains('SouthCoordinator', $admitted, 'O controlador deixou de aceitar a Coordenação Sul: rever o teste.');
        $this->assertSame([], $disagree, implode("\n", $disagree));
    }

    // ——— Apagar processo de crédito (role:CEO|CreditManager) ———

    public function test_deleting_a_credit_process_is_denied_to_a_gestora_de_credito(): void
    {
        $proposal = $this->makeCreditProposal();

        $this->assertDenied(
            $this->actingAs($this->userWithRole('CreditTeamManager'))->delete("/processos/{$proposal->id}")
        );
    }

    public function test_deleting_a_credit_process_is_not_denied_to_the_credit_manager(): void
    {
        $proposal = $this->makeCreditProposal();

        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('CreditManager'))->delete("/processos/{$proposal->id}")
        );
    }

    // ——— Organograma (role: EDIT_ROLES) ———

    public function test_reassigning_a_supervisor_is_denied_to_the_wrong_role(): void
    {
        $target = $this->userWithRole('Consultant');

        $this->assertDenied(
            $this->actingAs($this->userWithRole('TeamDirector'))
                ->patch("/organograma/{$target->id}/supervisor", ['supervisor_id' => null])
        );
    }

    public function test_reassigning_a_supervisor_is_not_denied_to_the_ceo(): void
    {
        $target = $this->userWithRole('Consultant');

        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('CEO'))
                ->patch("/organograma/{$target->id}/supervisor", ['supervisor_id' => null])
        );
    }

    // ——— Simulador de lembretes (LF-100159: não tinha portão nenhum) ———

    public function test_the_reminder_simulator_is_denied_to_a_consultant(): void
    {
        $proposal = $this->makeCreditProposal();

        $this->assertDenied(
            $this->actingAs($this->userWithRole('Consultant'))
                ->postJson("/processos/{$proposal->id}/dev/simulate-reminder-day", [
                    'window' => 'rgpd',
                    'day' => 10,
                ])
        );
    }

    public function test_the_reminder_simulator_is_denied_to_a_gestora_de_credito_from_another_process(): void
    {
        $ownerGc = $this->userWithRole('CreditTeamManager');
        $otherGc = $this->userWithRole('CreditTeamManager');
        $proposal = $this->makeCreditProposal($ownerGc);

        $this->actingAs($otherGc)
            ->postJson("/processos/{$proposal->id}/dev/simulate-reminder-day", [
                'window' => 'rgpd',
                'day' => 10,
            ])
            ->assertStatus(403);
    }

    public function test_the_reminder_simulator_is_not_denied_to_the_gestora_who_owns_the_process(): void
    {
        $ownerGc = $this->userWithRole('CreditTeamManager');
        $proposal = $this->makeCreditProposal($ownerGc);

        $this->assertNotDenied(
            $this->actingAs($ownerGc)
                ->postJson("/processos/{$proposal->id}/dev/simulate-reminder-day", [
                    'window' => 'rgpd',
                    'day' => 10,
                ])
        );
    }

    // ——— assignFineBank: o âmbito por processo que faltava ———

    public function test_assigning_a_fine_bank_is_denied_to_a_gestora_from_another_process(): void
    {
        $ownerGc = $this->userWithRole('CreditTeamManager');
        $otherGc = $this->userWithRole('CreditTeamManager');
        $proposal = $this->makeCreditProposal($ownerGc);
        $fine = $this->makeFine($proposal);
        $bank = $this->makeBankContact();

        $this->actingAs($otherGc)
            ->patchJson("/processos/{$proposal->id}/fines/{$fine->id}/banco", [
                'bank_contact_id' => $bank->id,
            ])
            ->assertStatus(403);

        $this->assertNull($fine->fresh()->bank_contact_id);
    }

    public function test_assigning_a_fine_bank_is_not_denied_to_the_gestora_who_owns_the_process(): void
    {
        $ownerGc = $this->userWithRole('CreditTeamManager');
        $proposal = $this->makeCreditProposal($ownerGc);
        $fine = $this->makeFine($proposal);
        $bank = $this->makeBankContact();

        $this->assertNotDenied(
            $this->actingAs($ownerGc)
                ->patchJson("/processos/{$proposal->id}/fines/{$fine->id}/banco", [
                    'bank_contact_id' => $bank->id,
                ])
        );

        $this->assertSame($bank->id, $fine->fresh()->bank_contact_id);
    }

    public function test_assigning_a_fine_bank_is_not_denied_to_the_credit_manager(): void
    {
        $proposal = $this->makeCreditProposal($this->userWithRole('CreditTeamManager'));
        $fine = $this->makeFine($proposal);
        $bank = $this->makeBankContact();

        $this->assertNotDenied(
            $this->actingAs($this->userWithRole('CreditManager'))
                ->patchJson("/processos/{$proposal->id}/fines/{$fine->id}/banco", [
                    'bank_contact_id' => $bank->id,
                ])
        );
    }

    /**
     * O simulador continua fora de produção — e o 404 do ambiente tem de vir
     * DEPOIS de o cargo passar, senão o portão novo teria substituído o antigo
     * em vez de o somar. Por isso este teste usa a Super Gestor(a) de Crédito:
     * um cargo que o `role:` da rota deixa passar.
     */
    public function test_the_reminder_simulator_stays_a_404_in_production_even_for_the_credit_manager(): void
    {
        $proposal = $this->makeCreditProposal();

        // Fora de `testing` o CSRF volta a valer e o pedido morreria em 419
        // antes de chegar ao portão de ambiente, que é o que se quer medir.
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->app['env'] = 'production';

        try {
            $this->actingAs($this->userWithRole('CreditManager'))
                ->postJson("/processos/{$proposal->id}/dev/simulate-reminder-day", [
                    'window' => 'rgpd',
                    'day' => 10,
                ])
                ->assertStatus(404);
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    /**
     * Revisão adversarial 06/09 — a metade que a marca não vê.
     *
     * As rotas dos bancos mutuantes têm DUAS guardas: um portão de cargo
     * (`checkBankManagerAccess()`, ou o mesmo `in_array` escrito à mão dentro
     * do método) e o âmbito por processo (`assertBankManagerProcessScope`). A
     * declaração `authz:` da rota nomeia agora as duas onde o portão de cargo
     * é um método com nome — mas em nove destas ações ele está escrito à mão no
     * corpo do método, e nesse caso NENHUMA verificação estática o vê
     * desaparecer: apagá-lo deixava a suite verde e abria a ação a qualquer
     * Consultor(a), que é exatamente a forma do LF-100158.
     *
     * Este teste fecha essa metade pelo comportamento: um Consultor(a) — que
     * passa o `checkAccess()` largo do controlador — tem de ser recusado em
     * todas elas.
     *
     * Ficam de fora `analyze-fine`, `analyze-fine/submit` e
     * `relatorio-cliente/rascunho-ia`: abrem com um 404 de feature flag ANTES
     * do portão de cargo, por isso a resposta não distinguiria as duas coisas.
     * Essas três chamam `checkBankManagerAccess()` e estão declaradas com ela.
     */
    public function test_the_bank_endpoints_are_all_denied_to_a_consultant(): void
    {
        $proposal = $this->makeCreditProposal($this->userWithRole('CreditTeamManager'));
        $fine = $this->makeFine($proposal);
        $consultant = $this->userWithRole('Consultant');

        $endpoints = [
            ['post', "/processos/{$proposal->id}/enviar-aos-bancos"],
            ['post', "/processos/{$proposal->id}/enviar-aos-bancos/agendar"],
            ['post', "/processos/{$proposal->id}/enviar-aos-bancos/rascunho"],
            ['post', "/processos/{$proposal->id}/bancos-responderam"],
            ['post', "/processos/{$proposal->id}/banco-respondeu"],
            ['post', "/processos/{$proposal->id}/banco-lembretes"],
            ['post', "/processos/{$proposal->id}/lembrete-diario-bancos"],
            ['post', "/processos/{$proposal->id}/escolha-banco/reabrir"],
            ['patch', "/processos/{$proposal->id}/gestor-banco"],
            ['post', "/processos/{$proposal->id}/fines"],
            ['patch', "/processos/{$proposal->id}/fines/{$fine->id}/banco"],
            ['delete', "/processos/fines/{$fine->id}"],
            ['post', "/processos/{$proposal->id}/cancelar-envio-agendado"],
            ['post', "/processos/{$proposal->id}/relatorio-cliente"],
            ['post', "/processos/{$proposal->id}/relatorio-cliente/simulacao-seguro"],
            ['delete', "/processos/{$proposal->id}/relatorio-cliente/simulacao-seguro"],
        ];

        $allowed = [];

        foreach ($endpoints as [$verb, $uri]) {
            $method = $verb . 'Json';
            $status = $this->actingAs($consultant)->{$method}($uri, [])->status();

            if ($status !== 403) {
                $allowed[] = strtoupper($verb) . ' ' . $uri . ' → ' . $status;
            }
        }

        $this->assertSame([], $allowed, implode("\n", array_merge(
            ['Um Consultor(a) NÃO pode passar o portão de cargo dos bancos mutuantes:', ''],
            $allowed,
            [
                '',
                'O portão é `checkBankManagerAccess()` ou o `in_array` equivalente no corpo do',
                'método. Se desapareceu, a ação ficou aberta a qualquer perfil interno.',
            ]
        )));
    }

    /**
     * O passo irmão: restaurar um rascunho escreve a MESMA chave de autoria.
     * LF-324: o rascunho do browser entra na conta pelo «importar», que aplica
     * a regra; o retomar volta a aplicá-la ao que está gravado.
     */
    public function test_a_consultant_cannot_restore_a_draft_in_someone_elses_name(): void
    {
        $someoneElse = $this->userWithRole('Consultant');
        $consultant = $this->userWithRole('Consultant');
        $draft = ['steps' => ['proposal.business-sector' => ['business_sector' => 2]], 'creator_id' => $someoneElse->id];

        $this->actingAs($consultant)
            ->withSession($this->startedWizardSession())
            ->postJson('/proposta/rascunhos/importar', ['draft_data' => $draft])
            ->assertStatus(403);
        $this->assertSame(0, \App\Models\ProposalDraft::count());

        // Gravado antes (p. ex. quando ainda era coordenador): retomar também recusa.
        $saved = \App\Models\ProposalDraft::saveFor($consultant->id, $draft);
        $this->actingAs($consultant)
            ->withSession($this->startedWizardSession())
            ->postJson("/proposta/rascunhos/{$saved->id}/continuar")
            ->assertStatus(403);

        $this->assertNotSame($someoneElse->id, session('proposal.creator_id'));
    }

    /** "N.9" passava o (int) como o próprio e o MySQL arredondava-o para N+1. */
    public function test_a_fractional_creator_id_in_a_draft_is_refused(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $draft = ['steps' => ['proposal.business-sector' => ['business_sector' => 2]], 'creator_id' => $consultant->id . '.9'];

        $this->actingAs($consultant)
            ->withSession($this->startedWizardSession())
            ->postJson('/proposta/rascunhos/importar', ['draft_data' => $draft])
            ->assertStatus(422);

        $saved = \App\Models\ProposalDraft::saveFor($consultant->id, $draft);
        $this->actingAs($consultant)
            ->withSession($this->startedWizardSession())
            ->postJson("/proposta/rascunhos/{$saved->id}/continuar")
            ->assertStatus(422);

        $this->assertNull(session('proposal.creator_id'));
    }

    public function test_a_consultant_still_restores_their_own_draft_and_a_coordinator_one_made_for_someone_else(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $draft = ['steps' => ['proposal.business-sector' => ['business_sector' => 2]], 'creator_id' => $consultant->id];

        $id = $this->actingAs($consultant)
            ->withSession($this->startedWizardSession())
            ->postJson('/proposta/rascunhos/importar', ['draft_data' => $draft])
            ->assertOk()->json('id');
        $this->post("/proposta/rascunhos/{$id}/continuar")->assertRedirect();
        $this->assertSame($consultant->id, session('proposal.creator_id'));

        $coordinator = $this->userWithRole('NorthCoordinator');
        $id = $this->actingAs($coordinator)
            ->withSession($this->startedWizardSession())
            ->postJson('/proposta/rascunhos/importar', ['draft_data' => $draft])
            ->assertOk()->json('id');
        $this->post("/proposta/rascunhos/{$id}/continuar")->assertRedirect();
        $this->assertSame($consultant->id, session('proposal.creator_id'));
    }

    /**
     * LF-100357 — `POST /proposta/selecionar-criador` ficou sem consumidor com o
     * #390 (só o SelectCreator.jsx apagado a chamava) e foi removida. A regra de
     * autoria que a protegia (assertCanIssueAs) vive agora nos dois passos que
     * ainda escrevem `proposal.creator_id`, cobertos pelos testes acima.
     */
    public function test_the_select_creator_route_no_longer_exists(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('proposal.select-creator-post'));

        $consultant = $this->userWithRole('Consultant');
        $this->actingAs($consultant)
            ->withSession($this->startedWizardSession())
            ->postJson('/proposta/selecionar-criador', ['creator_id' => $consultant->id])
            ->assertStatus(404);
        $this->assertNull(session('proposal.creator_id'));
    }

    // ——— helpers ———

    /**
     * Recusa, seja qual for a forma: 403 quando o pedido espera JSON, ou o
     * redirecionamento para a homepage que RoleMiddleware faz nos pedidos web.
     */
    private function assertDenied(TestResponse $response): void
    {
        if ($response->status() === 403) {
            $this->assertTrue(true);

            return;
        }

        $this->assertTrue(
            $response->isRedirect(route('homepage')),
            'Esperava uma recusa (403 ou redirecionamento para a homepage), recebi ' . $response->status() . '.'
        );
    }

    /**
     * O oposto: qualquer resposta serve EXCETO uma recusa. Uma validação
     * falhada (302 de volta, ou 422) conta como "passou o portão", que é o que
     * este par de testes está a medir.
     */
    private function assertNotDenied(TestResponse $response): void
    {
        $this->assertNotSame(403, $response->status(), 'O cargo certo foi recusado com 403.');

        if ($response->isRedirect()) {
            $this->assertNotSame(
                route('homepage'),
                $response->headers->get('Location'),
                'O cargo certo foi redirecionado para a homepage pelo RoleMiddleware.'
            );
        }
    }

    /**
     * O grupo `proposal` (EnsureProposalSessionExists) exige um assistente já
     * começado; sem isto o pedido morre num redirecionamento antes de chegar à
     * guarda. Começar um assistente é um GET ao alcance de qualquer perfil
     * interno, por isso isto não é uma barreira — é só o estado normal.
     *
     * @return array<string, mixed>
     */
    private function startedWizardSession(): array
    {
        return ['proposal' => ['steps' => [], 'current_route' => 'proposal.business-sector', 'previous_route' => null]];
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create([
            'is_interno' => true,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function makeCreditProposal(?User $gc = null): Proposal
    {
        $status = ProposalStatus::where('business_sector_id', 2)->orderBy('id')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $this->userWithRole('Consultant')->id,
            'credit_manager_id' => $gc?->id,
            'stage' => 'Documentos em validação',
            'priority' => 'media',
        ]);
    }

    private function makeFine(Proposal $proposal): BankFine
    {
        $path = 'fines/' . $proposal->id . '/' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 teste');

        return BankFine::create([
            'proposal_id' => $proposal->id,
            'bank_name' => 'Banco de teste',
            'path' => $path,
        ]);
    }

    private function makeBankContact(): BankContact
    {
        return BankContact::create([
            'bank_name' => 'Banco Alfa',
            'email' => 'alfa@banco.test',
        ]);
    }

    private function makeCommission(User $owner): Commission
    {
        $status = CommissionStatus::where('slug', 'pending-payment')->first();
        if (!$status) {
            $status = new CommissionStatus();
            $status->forceFill(['slug' => 'pending-payment', 'name' => 'Pendente de Pagamento'])->save();
        }

        return Commission::create([
            'user_id' => $owner->id,
            'commission_status_id' => $status->id,
            'month' => 9,
            'year' => 2026,
            'gross_commission' => 100,
            'net_amount' => 100,
        ]);
    }
}
