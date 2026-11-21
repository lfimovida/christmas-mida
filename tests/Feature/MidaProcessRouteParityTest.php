<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use App\Services\MidaDigest\MidaDigestService;
use App\Support\ProcessManagementAccess;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100350 — a Mida mostra processos a quem /processos os mostra, e os
 * MESMOS processos (regra de 21/09: a Mida segue o que a plataforma oferece a
 * um papel, LF-100271).
 *
 * Antes: MidaToolRegistry::PROCESS_VIEW_ROLES dizia «mirrors checkAccess» mas
 * não tinha a Gestora de Equipa de Crédito nem os regionais; o pipeline e as
 * notas recusavam-lhe o que /processos lhe mostra, e o resumo do dia dava-lhe
 * a equipa em vez dos processos atribuídos. Agora as duas pontas leem
 * ProcessManagementAccess (ROLES / proposalsQuery).
 *
 * O Formando fica de fora de propósito: em /processos só vê o modo de
 * demonstração, e a Mida não tem dados de demonstração (midaRoles()).
 */
class MidaProcessRouteParityTest extends TestCase
{
    use RefreshDatabase;

    /** As ferramentas de LER e anotar processos que seguem a lista da rota. */
    private const PROCESS_TOOLS = ['list_processes', 'get_process', 'get_process_pipeline_counts', 'add_process_note'];

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->manager = $this->user('CreditManager');
    }

    private function user(string $role, array $attributes = []): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    private function process(array $attributes = []): Proposal
    {
        $status = ProposalStatus::where('slug', 'mida-parity')->first()
            ?? ProposalStatus::forceCreate(['slug' => 'mida-parity', 'name' => 'Paridade', 'business_sector_id' => 2]);
        $proposal = Proposal::create($attributes + ['business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $this->manager->id, 'stage' => 'Documentos Aprovados', 'priority' => 'media']);
        FundingProposal::create(['proposal_id' => $proposal->id,
            'financing_type' => 'TestParity', 'requested_capital' => 100000]);

        return $proposal;
    }

    /** @return array<string, array{string}> */
    public static function everyRoleThatMayOpenProcesses(): array
    {
        $roles = [...ProcessManagementAccess::ROLES, 'MarketingDirector', 'SuperAdmin'];

        return array_combine($roles, array_map(fn ($r) => [$r], $roles));
    }

    private function toolNames(User $user): array
    {
        return collect(app(MidaToolRegistry::class)->definitionsForUser($user))
            ->map(fn (array $def) => $def['function']['name'] ?? $def['name'] ?? '')
            ->all();
    }

    private function ids($query): array
    {
        $ids = $query->pluck('id')->map(fn ($id) => (int) $id)->all();
        sort($ids);

        return $ids;
    }

    #[DataProvider('everyRoleThatMayOpenProcesses')]
    public function test_mida_offers_the_process_tools_exactly_to_the_roles_the_route_lets_in(string $role): void
    {
        $user = $this->user($role);
        $expected = ProcessManagementAccess::allows($user) && $role !== 'Trainee';
        $this->assertSame($expected, in_array($role, ProcessManagementAccess::midaRoles(), true));

        $names = $this->toolNames($user);
        foreach (self::PROCESS_TOOLS as $tool) {
            $this->assertSame($expected, in_array($tool, $names, true), "{$role} / {$tool}: Mida ≠ rota /processos");
        }
    }

    #[DataProvider('everyRoleThatMayOpenProcesses')]
    public function test_mida_lists_the_same_processes_as_the_route(string $role): void
    {
        $user = $this->user($role);
        $subordinate = $this->user('Consultant', ['supervisor_id' => $user->id]);
        $this->process(['creator_id' => $user->id]);
        $this->process(['creator_id' => $subordinate->id]);
        $this->process(['credit_manager_id' => $user->id]);
        $this->process(['creator_id' => $this->user('Consultant')->id]);
        $registry = app(MidaToolRegistry::class);

        $list = $registry->execute('list_processes', [], $user);
        $pipeline = $registry->execute('get_process_pipeline_counts', [], $user);

        if (! in_array($role, ProcessManagementAccess::midaRoles(), true)) {
            $this->assertFalse($list['ok'], "{$role} não abre /processos (ou só em demonstração): a Mida também não lista");
            $this->assertFalse($pipeline['ok']);

            return;
        }

        $routeIds = $this->ids(ProcessManagementAccess::proposalsQuery($user));
        $listed = array_column(json_decode($list['content'], true)['processes'], 'id');
        sort($listed);
        $this->assertSame($routeIds, $listed, "{$role}: list_processes ≠ /processos");
        $this->assertSame(count($routeIds), json_decode($pipeline['content'], true)['total'], "{$role}: pipeline ≠ /processos");
    }

    private function holder(Proposal $proposal, string $name): void
    {
        $details = FundingProposal::where('proposal_id', $proposal->id)->firstOrFail();
        (new \App\Models\AccountHolder())->forceFill(['funding_proposal_id' => $details->id, 'name' => $name,
            'email' => 'holder.'.uniqid().'@example.test', 'phone_number' => '912 000 000', 'nif' => '245678913', 'first_holder' => true])->save();
    }

    private function runTool(string $tool, array $args, User $user): array
    {
        $r = app(MidaToolRegistry::class)->execute($tool, $args, $user);
        $this->assertTrue($r['ok'], (string) $r['content']);

        return json_decode($r['content'], true);
    }

    /** LF-1862 — a linha da Mida traz o que a linha de /processos mostra (transformProposal). */
    public function test_mida_process_rows_carry_the_screen_fields(): void
    {
        $gc = $this->user('CreditManager', ['name' => 'Gestora Sintética']);
        $person = $this->process(['credit_manager_id' => $gc->id, 'escriturado_at' => '2026-10-05 10:00:00']);
        $this->holder($person, 'Joana Sintética');
        FundingProposal::where('proposal_id', $person->id)->update(['requested_capital' => 150000]);
        $company = $this->process();
        FundingProposal::where('proposal_id', $company->id)->update(['financing_type' => 'Crédito Empresarial', 'company_name' => 'Empresa Sintética Lda']);
        $this->holder($company, 'Sócio Sintético');

        $rows = collect($this->runTool('list_processes', [], $this->manager)['processes'])->keyBy('id');
        $this->assertSame('Joana Sintética', $rows[$person->id]['client_name']);
        $this->assertEqualsWithDelta(150000, $rows[$person->id]['requested_capital'], 0.001);
        $this->assertSame('2026-10-05', $rows[$person->id]['deed_date']);
        $this->assertSame('Gestora Sintética', $rows[$person->id]['credit_manager']);
        $this->assertSame('Empresa Sintética Lda', $rows[$company->id]['client_name'], 'processo de empresa = a empresa (LF-1494)');

        $one = $this->runTool('get_process', ['id' => $person->id], $this->manager);
        $this->assertSame('Joana Sintética', $one['client_name']);
        $this->assertSame('Gestora Sintética', $one['credit_manager']);
    }

    /** LF-1862 — o «GC» só para os papéis que veem esse distintivo em /processos. */
    public function test_the_credit_manager_name_follows_the_screen_badge_roles(): void
    {
        $gc = $this->user('CreditManager', ['name' => 'Gestora Sintética']);
        $director = $this->user('TeamDirector');
        $p = $this->process(['creator_id' => $director->id, 'credit_manager_id' => $gc->id]);
        $this->assertContains('TeamDirector', ProcessManagementAccess::midaRoles());
        $this->assertNotContains('TeamDirector', \App\Http\Controllers\ProcessManagementController::CREDIT_MANAGER_GROUPING_ROLES);

        $row = collect($this->runTool('list_processes', [], $director)['processes'])->firstWhere('id', $p->id);
        $this->assertNotNull($row);
        $this->assertArrayNotHasKey('credit_manager', $row);
    }

    /** LF-1862 — a pesquisa encontra pelo titular, como a de /processos, e nunca fora do âmbito. */
    /** #1491 a1 LOW 1 (Francisco seq 19): like gcTeamMap, a GC who lost the credit role is not named. */
    public function test_a_credit_manager_who_lost_the_role_is_not_named(): void
    {
        $gc = $this->user('CreditManager', ['name' => 'Antiga Gestora Sintética']);
        $p = $this->process(['credit_manager_id' => $gc->id]);
        $gc->syncRoles([]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $rows = collect($this->runTool('list_processes', [], $this->manager)['processes'])->keyBy('id');
        $this->assertNull($rows[$p->id]['credit_manager'] ?? null);
        $this->assertNull($this->runTool('get_process', ['id' => $p->id], $this->manager)['credit_manager'] ?? null);
    }

    public function test_mida_searches_processes_by_holder_name_inside_the_scope(): void
    {
        $director = $this->user('TeamDirector');
        $mine = $this->process(['creator_id' => $director->id]);
        $this->holder($mine, 'Marta Sintética Pinto');
        $foreign = $this->process(['creator_id' => $this->user('Consultant')->id]);
        $this->holder($foreign, 'Marta Sintética Alheia');
        $this->process(['creator_id' => $director->id]);

        $found = $this->runTool('list_processes', ['search' => 'Sintética'], $director);
        $this->assertSame([$mine->id], array_column($found['processes'], 'id'));
        $this->assertSame(1, $found['total_matching']);
        $this->assertSame([], $this->runTool('list_processes', ['search' => 'Alheia'], $director)['processes']);
        // o número continua a encontrar
        $mine->update(['number' => 'LFS.11.777']);
        $this->assertSame([$mine->id], array_column($this->runTool('list_processes', ['search' => '11.777'], $director)['processes'], 'id'));
    }

    public function test_the_credit_team_manager_reads_her_pipeline_and_annotates_her_assigned_case(): void
    {
        // O caso do título: abre /processos, cria processos pela Mida, e a
        // Mida recusava-lhe o pipeline e as notas.
        $gc = $this->user('CreditTeamManager');
        $teamMember = $this->user('Consultant', ['supervisor_id' => $gc->id]);
        $assigned = $this->process(['credit_manager_id' => $gc->id]);
        $teamOnly = $this->process(['creator_id' => $teamMember->id]);
        $registry = app(MidaToolRegistry::class);

        $pipeline = $registry->execute('get_process_pipeline_counts', [], $gc);
        $this->assertTrue($pipeline['ok'], $pipeline['content']);
        $this->assertSame(1, json_decode($pipeline['content'], true)['total'], 'Os atribuídos, não a equipa.');

        $preview = $registry->execute('add_process_note', ['process_id' => $assigned->id, 'note' => 'Falta o IRS', 'dry_run' => true], $gc);
        $this->assertTrue($preview['ok'], $preview['content']);

        // Fora dos atribuídos: /processos não lho mostra nem deixa anotar (canEditProposal).
        $this->assertFalse($registry->execute('get_process', ['id' => $teamOnly->id], $gc)['ok']);
        $this->assertFalse($registry->execute('add_process_note', ['process_id' => $teamOnly->id, 'note' => 'x', 'dry_run' => false], $gc)['ok']);
        $this->assertSame(0, DB::table('process_notes')->where('proposal_id', $teamOnly->id)->count());
    }

    public function test_the_daily_digest_counts_the_credit_team_managers_assigned_cases_not_her_team(): void
    {
        $gc = $this->user('CreditTeamManager');
        $teamMember = $this->user('Consultant', ['supervisor_id' => $gc->id]);
        $requirement = FundingRequiredDocument::create(['financing_type' => 'TestParity',
            'title' => 'IRS', 'is_required' => true, 'is_per_holder' => false, 'order' => 1]);
        $pending = fn (Proposal $p) => Document::forceCreate(['proposal_id' => $p->id,
            'funding_required_document_id' => $requirement->id, 'name' => 'irs.pdf',
            'path' => 'test/irs.pdf', 'document_type' => 'funding_required',
            'submitted_at' => now(), 'review_status' => 'pending']);
        $service = app(MidaDigestService::class);
        $keys = fn () => array_column($service->forUser($gc), 'key');

        $pending($this->process(['creator_id' => $teamMember->id]));
        $this->assertNotContains('process_documents_pending', $keys(), 'O processo da equipa não está nos atribuídos.');

        Cache::flush();
        $pending($this->process(['credit_manager_id' => $gc->id]));
        $this->assertContains('process_documents_pending', $keys());
    }

    public function test_priority_counts_leave_out_closed_processes_like_the_route_cards(): void
    {
        // LF-1860 — os cartões alta/média/baixa de /processos não contam as fases
        // terminadas (ProcessManagementController, COMPLETED_STAGES); a Mida contava.
        $this->process(['priority' => 'alta']);
        $this->process(['priority' => 'alta', 'stage' => 'Escriturado']);
        $this->process(['priority' => 'alta', 'stage' => 'Cancelado']);
        $this->process(['priority' => 'baixa', 'stage' => 'Descontinuado']);

        $counts = json_decode(app(MidaToolRegistry::class)->execute('get_process_pipeline_counts', [], $this->manager)['content'], true);

        $this->assertSame(4, $counts['total'], 'o total continua a contar todos');
        $this->assertSame(['alta' => 1], $counts['by_priority'], 'só os abertos, como nos cartões');
    }
}
