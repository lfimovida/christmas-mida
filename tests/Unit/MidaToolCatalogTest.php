<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Role gating and tool-schema hygiene for Mida's tool catalog.
 *
 * These assertions need no database: definitionsForUser(), availableWriteTools()
 * and the execution-time role re-check all decide on the role name alone, and
 * that is exactly the decision worth pinning — a tool that leaks into the wrong
 * role's catalog is a data-access bug, and it would never surface in a test that
 * only exercised the happy path with a privileged user.
 *
 * The query-level scoping (role A must not read role B's rows) lives in
 * tests/Feature/MidaToolScopingTest.php, which needs the schema.
 */
class MidaToolCatalogTest extends TestCase
{
    private function registry(): MidaToolRegistry
    {
        return app(MidaToolRegistry::class);
    }

    /** A User that answers getRoleNames() without touching the database. */
    private function fakeUser(string $role, array $attributes = []): User
    {
        // No constructor arguments: Eloquent re-instantiates a model class with
        // none of its own (newInstance), so a required-arg constructor here would
        // blow up the moment anything touches the model's events.
        $user = new class extends User {
            public ?string $fakeRole = null;

            public function getRoleNames(): \Illuminate\Support\Collection
            {
                return collect(array_filter([$this->fakeRole]));
            }

            // The same answer as getRoleNames(), so a gate written with
            // hasRole()/hasAnyRole() is tested without the roles tables.
            public function hasRole($roles, ?string $guard = null): bool
            {
                return $this->hasAnyRole($roles);
            }

            public function hasAnyRole(...$roles): bool
            {
                $wanted = collect($roles)->flatten()->map(fn ($r) => is_string($r) ? $r : ($r->name ?? null));

                return $this->fakeRole !== null && $wanted->contains($this->fakeRole);
            }
        };

        // Role catalogue cases assume that the corresponding insurance page
        // is enabled; explicit attributes can still exercise the denied path.
        $user->forceFill(array_merge(['can_access_insurance' => true], $attributes));
        $user->fakeRole = $role;

        return $user;
    }

    /** @return string[] */
    private function toolNames(string $role): array
    {
        return array_map(
            fn (array $d) => $d['function']['name'],
            $this->registry()->definitionsForUser($this->fakeUser($role))
        );
    }

    public function test_every_tool_definition_is_well_formed(): void
    {
        foreach ($this->registry()->definitionsForUser($this->fakeUser('CEO')) as $definition) {
            $this->assertSame('function', $definition['type']);

            $fn = $definition['function'];
            $this->assertArrayHasKey('name', $fn);
            $this->assertArrayHasKey('parameters', $fn);
            $this->assertSame('object', $fn['parameters']['type']);

            // The description is the only thing the model reads when choosing a
            // tool. A one-liner like "lista leads" gets the tool called for the
            // wrong question, so require a real sentence.
            $this->assertGreaterThan(
                40,
                strlen($fn['description']),
                "Tool {$fn['name']} needs a descriptive, model-facing description."
            );
        }
    }

    /**
     * LF-101007 (quality round 31, DEV 16/11): «taxa de juro média dos processos
     * aprovados este mês» → the CEO got two processes approved in August called
     * «aprovados este mês» and the mean of eleven bank offers as «a taxa média».
     * list_processes has no date filter and get_fine_summary returns offers, not
     * the contracted rate; the descriptions are the only place that is said.
     */
    public function test_process_list_and_fine_descriptions_say_what_they_cannot_answer(): void
    {
        $descriptions = [];
        foreach ($this->registry()->definitionsForUser($this->fakeUser('CEO')) as $definition) {
            $descriptions[$definition['function']['name']] = $definition['function']['description'];
        }

        $this->assertStringContainsString('não há filtro por data', $descriptions['list_processes']);
        $this->assertStringContainsString('NÃO diga que os processos são desse período', $descriptions['list_processes']);
        $this->assertStringContainsString('NÃO faça a média dos cenários', $descriptions['get_fine_summary']);
        $this->assertStringContainsString('não a taxa contratada', $descriptions['get_fine_summary']);
        // Merge-up with LF-1862: the rows now carry deed_date, so a deed period is answerable.
        $this->assertStringContainsString('deed_date', $descriptions['list_processes']);
        $this->assertStringContainsString('«escriturados este mês»', $descriptions['list_processes']);
    }

    /**
     * LF-101011 (8/12 demo, DEV 16/11): «O que tenho para hoje?» listed the last
     * ten notifications and ended with ten «MailboxNewEmailNotification» lines.
     * The answer is the «Para hoje» bubble: same service, same people.
     */
    public function test_the_day_digest_is_offered_to_whoever_sees_the_bubble(): void
    {
        foreach (['CEO', 'Consultant', 'Trainee', 'CreditTeamManager', 'FinancialDirector'] as $role) {
            $this->assertContains('get_day_digest', $this->toolNames($role), $role);
        }
        $this->assertNotContains('get_day_digest', $this->toolNames(\App\Support\VisualDesignerAccess::ROLE));

        $description = collect($this->registry()->definitionsForUser($this->fakeUser('CEO')))
            ->firstWhere('function.name', 'get_day_digest')['function']['description'];
        $this->assertStringContainsString('«o que tenho para hoje?»', $description);
        $this->assertStringContainsString('Use-a PRIMEIRO', $description);
    }

    public function test_the_day_digest_returns_the_bubble_lines_without_hosts_or_severity_codes(): void
    {
        $this->app->instance(\App\Services\MidaDigest\MidaDigestService::class, new class extends \App\Services\MidaDigest\MidaDigestService {
            public function forUser(User $user): array
            {
                return [
                    ['key' => 'overdue', 'text' => 'Tem 4 apólices com recibos em atraso.', 'url' => 'https://lf.example/lembretes/apolices-em-risco?card=overdue', 'severity' => 'warn'],
                    ['key' => 'notifications', 'text' => 'Tem 12 notificações por ler.', 'url' => 'https://lf.example/notificacoes', 'severity' => 'info'],
                ];
            }
        });

        $result = $this->registry()->execute('get_day_digest', [], $this->fakeUser('CEO'));

        $this->assertTrue($result['ok'], json_encode($result));
        $content = json_decode($result['content'], true);
        $this->assertSame(2, $content['returned']);
        $this->assertSame(['text' => 'Tem 4 apólices com recibos em atraso.', 'url' => '/lembretes/apolices-em-risco', 'warning' => true], $content['items'][0]);
        $this->assertSame('/notificacoes', $content['items'][1]['url']);
        $this->assertStringNotContainsString('Notification', $result['content']);
    }

    public function test_tool_names_are_unique_for_a_role(): void
    {
        $names = $this->toolNames('CEO');

        $this->assertSame(array_values(array_unique($names)), $names);
    }

    public function test_official_source_searches_are_available_to_every_profile_without_changing_existing_search_tools(): void
    {
        foreach (['CEO', 'Consultant', 'Trainee', 'Trainer', 'MarketingDirector'] as $role) {
            $names = $this->toolNames($role);
            $this->assertContains('search_dre', $names, $role);
            $this->assertContains('search_asf', $names, $role);
            $this->assertContains('search_bdp', $names, $role);
            $this->assertContains('search_impic', $names, $role);
            $this->assertContains('search_product_docs', $names, $role);
            $this->assertContains('search_user_manual', $names, $role);
        }
    }

    public function test_a_ceo_sees_the_new_read_tools(): void
    {
        $names = $this->toolNames('CEO');

        foreach ([
            'get_commission_summary', 'list_commission_months', 'list_commission_policies',
            'get_wallet_status', 'get_debt_and_retention', 'get_policy_risk_counts',
            'list_at_risk_policies', 'search_policy_holder', 'get_process_pipeline_counts',
            'get_process_documents_status', 'get_fine_summary', 'list_leads',
            'get_leads_pipeline_counts', 'list_team_members', 'get_production_summary',
            'list_upcoming_trainings', 'list_required_documents',
        ] as $tool) {
            $this->assertContains($tool, $names);
        }
        $this->assertNotContains('get_academy_progress', $names, 'The CEO has no personal trainee-progress page.');
    }

    public function test_a_consultant_gets_the_self_service_tools_but_no_team_or_fine_tools(): void
    {
        $names = $this->toolNames('Consultant');

        // Self-service: everything a consultant can legitimately ask about is
        // scoped inside the tool, so the tool itself is offered.
        $this->assertContains('get_commission_summary', $names);
        $this->assertContains('get_wallet_status', $names);
        $this->assertContains('list_leads', $names);
        $this->assertNotContains('get_academy_progress', $names);
        $this->assertNotContains('list_upcoming_trainings', $names);

        // A consultant has no downline and no bank-manager screens.
        $this->assertNotContains('list_team_members', $names);
        $this->assertNotContains('get_fine_summary', $names);
    }

    public function test_a_trainee_gets_no_credit_process_tools(): void
    {
        $names = $this->toolNames('Trainee');

        $this->assertNotContains('list_processes', $names);
        $this->assertNotContains('get_process_pipeline_counts', $names);
        $this->assertNotContains('get_process_documents_status', $names);
        $this->assertNotContains('list_team_members', $names);
        // LF-101033: the required-documents list follows the process screens.
        $this->assertNotContains('list_required_documents', $names);

        // But the academy tools, which are what a trainee actually needs, are there.
        $this->assertContains('get_academy_progress', $names);
        $this->assertContains('list_upcoming_trainings', $names);
    }

    public function test_only_credit_roles_get_the_fine_tool(): void
    {
        foreach (['CreditManager', 'CEO', 'OperationsDirector', 'FinancialDirector'] as $role) {
            $this->assertContains('get_fine_summary', $this->toolNames($role), $role);
        }

        // CreditTeamManager is deliberately excluded: her UI scope is per assigned
        // process and we do not reproduce that check in the tool.
        foreach (['Consultant', 'TeamDirector', 'CreditTeamManager', 'Trainer'] as $role) {
            $this->assertNotContains('get_fine_summary', $this->toolNames($role), $role);
        }
    }

    public function test_team_tools_are_offered_only_to_roles_with_a_downline(): void
    {
        foreach (['TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'CEO'] as $role) {
            $this->assertContains('list_team_members', $this->toolNames($role), $role);
        }

        foreach (['Consultant', 'Trainee', 'Trainer', 'RealEstateAgent', 'MarketingDirector'] as $role) {
            $this->assertNotContains('list_team_members', $this->toolNames($role), $role);
        }
    }

    public function test_the_case_manager_reads_and_annotates_processes_like_the_route_but_does_not_edit(): void
    {
        // LF-100350 (rewrites the LF-100316 test, which pinned the old Mida
        // list ON PURPOSE): /processos shows her the stages of her assigned
        // cases and canEditProposal lets her add notes to them, so the Mida
        // offers the pipeline and the note too. Moving stage, priority or
        // assignment stays outside PROCESS_EDIT_ROLES, as on the platform.
        $user = $this->fakeUser('CreditTeamManager');
        $names = $this->toolNames('CreditTeamManager');
        foreach (['list_processes', 'get_process', 'get_process_documents_status',
            'get_process_pipeline_counts', 'add_process_note'] as $tool) {
            $this->assertContains($tool, $names);
        }
        foreach (['update_process_priority', 'update_process_stage', 'assign_process', 'get_fine_summary',
            'update_process_funding_details', 'update_process_pending_side',
            'add_process_account_holder', 'update_process_credit_manager'] as $tool) {
            $this->assertNotContains($tool, $names);
            $this->assertFalse($this->registry()->execute($tool, [], $user)['ok'], $tool);
        }
        $write = $this->registry()->availableWriteTools($user);
        $this->assertContains('add_process_note', $write);
        $this->assertNotContains('get_process_documents_status', $write);
        $this->assertContains('create_credit_process', $write);
    }

    public function test_write_tool_list_matches_the_role(): void
    {
        $consultant = $this->registry()->availableWriteTools($this->fakeUser('Consultant'));

        // A consultant may annotate his processes and leads and clear his own
        // notifications, but may not move a stage or cancel a policy.
        $this->assertContains('add_process_note', $consultant);
        $this->assertContains('add_lead_note', $consultant);
        $this->assertContains('mark_notification_read', $consultant);
        $this->assertNotContains('update_process_stage', $consultant);
        $this->assertNotContains('cancel_policy', $consultant);

        $admin = $this->registry()->availableWriteTools($this->fakeUser('AdministrativeCoordinator'));
        $this->assertContains('cancel_policy', $admin);
        $this->assertContains('reactivate_policy', $admin);
    }

    public function test_every_write_tool_requires_dry_run_in_its_schema(): void
    {
        $writeTools = $this->registry()->availableWriteTools($this->fakeUser('CEO'));
        $this->assertNotEmpty($writeTools);

        $definitions = collect($this->registry()->definitionsForUser($this->fakeUser('CEO')))
            ->keyBy(fn (array $d) => $d['function']['name']);

        foreach ($writeTools as $tool) {
            $fn = $definitions[$tool]['function'];

            $this->assertContains('dry_run', $fn['parameters']['required'] ?? [], "{$tool} must require dry_run.");
            $this->assertArrayHasKey('dry_run', $fn['parameters']['properties']);
        }
    }

    /**
     * The preview step is the whole safety net of the write protocol, so its
     * default must be "preview". Anything but an explicit false — a missing key,
     * a null, the string "false" a model might emit — has to keep the call dry.
     */
    public function test_dry_run_fails_safe_towards_preview(): void
    {
        $isDryRun = new ReflectionMethod(MidaToolRegistry::class, 'isDryRun');
        $isDryRun->setAccessible(true);

        $registry = $this->registry();

        $this->assertTrue($isDryRun->invoke($registry, []));
        $this->assertTrue($isDryRun->invoke($registry, ['dry_run' => true]));
        $this->assertTrue($isDryRun->invoke($registry, ['dry_run' => null]));
        $this->assertTrue($isDryRun->invoke($registry, ['dry_run' => 'false']));
        $this->assertTrue($isDryRun->invoke($registry, ['dry_run' => 0]));

        $this->assertFalse($isDryRun->invoke($registry, ['dry_run' => false]));
    }

    // ------------------------------------------------------- wave 8: acções --

    public function test_only_the_process_creating_roles_get_create_credit_process(): void
    {
        foreach (['CreditManager', 'CEO', 'OperationsDirector', 'Coordinator',
            'NationalCoordinator', 'JuniorDistrictDirector', 'TeamDirector', 'CreditTeamManager'] as $role) {
            $this->assertContains('create_credit_process', $this->toolNames($role), $role);
        }

        // A Consultant creates processes through the session-driven emission
        // wizard, which no tool can drive; a Trainee is always in mock mode.
        foreach (['Consultant', 'AdministrativeCoordinator', 'Trainee', 'Trainer', 'RealEstateAgent'] as $role) {
            $this->assertNotContains('create_credit_process', $this->toolNames($role), $role);
        }
    }

    public function test_the_gc_assignment_tool_mirrors_its_route_middleware(): void
    {
        // Route: role:CreditManager,CEO,JuniorDistrictDirector. A tool bypasses
        // route middleware, so the catalog is the only thing enforcing it.
        foreach (['CreditManager', 'CEO', 'JuniorDistrictDirector'] as $role) {
            $this->assertContains('update_process_credit_manager', $this->toolNames($role), $role);
        }

        foreach (['TeamDirector', 'Coordinator', 'NationalCoordinator', 'OperationsDirector',
            'Consultant', 'AdministrativeCoordinator'] as $role) {
            $this->assertNotContains('update_process_credit_manager', $this->toolNames($role), $role);
        }
    }

    public function test_a_consultant_gets_the_lead_action_tools_but_not_the_process_ones(): void
    {
        $write = $this->registry()->availableWriteTools($this->fakeUser('Consultant'));

        foreach (['create_lead', 'update_lead_status', 'record_lead_contact_attempt', 'claim_lead', 'convert_lead'] as $tool) {
            $this->assertContains($tool, $write, $tool);
        }

        foreach (['create_credit_process', 'update_process_funding_details',
            'update_process_pending_side', 'add_process_account_holder'] as $tool) {
            $this->assertNotContains($tool, $write, $tool);
        }
    }

    public function test_the_closing_stages_are_offered_with_the_reason_field(): void
    {
        $definitions = collect($this->registry()->definitionsForUser($this->fakeUser('CreditManager')))
            ->keyBy(fn (array $d) => $d['function']['name']);

        $properties = $definitions['update_process_stage']['function']['parameters']['properties'];

        // The stage list must be an enum, so the model cannot invent a stage, and
        // cancel_reason must exist — closing a process without one is refused by
        // the controller and the reason travels in the e-mail to the client.
        $this->assertContains('Cancelado', $properties['stage']['enum']);
        $this->assertContains('Escriturado', $properties['stage']['enum']);
        $this->assertArrayHasKey('cancel_reason', $properties);
    }

    /**
     * The multi-step form protocol. It runs before any write, so its two answers
     * — "ask the user for this" and "that value is not allowed" — must never be
     * confused with a completed action.
     */
    public function test_collect_fields_asks_for_missing_required_fields_without_writing(): void
    {
        $collect = new ReflectionMethod(MidaToolRegistry::class, 'collectFields');
        $collect->setAccessible(true);

        $spec = [
            'client_name' => ['label' => 'Nome do cliente', 'required' => true],
            'priority' => ['label' => 'Prioridade', 'allowed' => ['alta', 'media', 'baixa']],
        ];

        $result = $collect->invoke($this->registry(), 'a_tool', $spec, ['priority' => 'media']);
        $payload = json_decode($result['content'], true);

        $this->assertTrue($result['ok']);
        $this->assertSame('missing_fields', $payload['status']);
        $this->assertSame('client_name', $payload['missing_fields'][0]['field']);
        $this->assertSame('Nome do cliente', $payload['missing_fields'][0]['label']);
        $this->assertSame(['priority' => 'media'], $payload['already_collected']);

        // Nothing left to ask → the tool proceeds to its own dry run.
        $this->assertNull($collect->invoke($this->registry(), 'a_tool', $spec, ['client_name' => 'Maria']));
    }

    public function test_collect_fields_rejects_a_value_outside_the_allowed_set(): void
    {
        $collect = new ReflectionMethod(MidaToolRegistry::class, 'collectFields');
        $collect->setAccessible(true);

        $result = $collect->invoke($this->registry(), 'a_tool', [
            'priority' => ['label' => 'Prioridade', 'allowed' => ['alta', 'media', 'baixa']],
        ], ['priority' => 'urgentíssima']);

        $payload = json_decode($result['content'], true);

        $this->assertSame('invalid_fields', $payload['status']);
        $this->assertSame(['alta', 'media', 'baixa'], $payload['invalid_fields'][0]['allowed']);
    }

    /** A conditionally required field (2nd holder) only becomes required on demand. */
    public function test_collect_fields_supports_conditionally_required_fields(): void
    {
        $collect = new ReflectionMethod(MidaToolRegistry::class, 'collectFields');
        $collect->setAccessible(true);

        $spec = [
            'has_second_holder' => ['label' => 'Tem 2.º titular?'],
            'second_holder_name' => [
                'label' => 'Nome do 2.º titular',
                'required' => fn (array $a) => ($a['has_second_holder'] ?? false) === true,
            ],
        ];

        $this->assertNull($collect->invoke($this->registry(), 'a_tool', $spec, []));

        $result = $collect->invoke($this->registry(), 'a_tool', $spec, ['has_second_holder' => true]);
        $payload = json_decode($result['content'], true);
        $this->assertSame('second_holder_name', $payload['missing_fields'][0]['field']);
    }

    public function test_execute_refuses_a_tool_the_role_may_not_use(): void
    {
        $result = $this->registry()->execute('get_fine_summary', ['process_id' => 1], $this->fakeUser('Consultant'));

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('permissão', $result['content']);
    }

    public function test_execute_rejects_an_unknown_tool(): void
    {
        $result = $this->registry()->execute('drop_everything', [], $this->fakeUser('CEO'));

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('desconhecida', $result['content']);
    }

    /** LF-101025 — the trainee's own Academy pages: «Os Meus Documentos», «Os Meus Testes», «O meu contrato». */
    public function test_the_trainee_academy_reads_follow_the_trainee_pages(): void
    {
        foreach (['list_my_academy_documents', 'list_my_quizzes', 'get_my_consultant_contract'] as $tool) {
            $this->assertContains($tool, $this->toolNames('Trainee'), "Trainee {$tool}");
            $this->assertNotContains($tool, $this->registry()->availableWriteTools($this->fakeUser('Trainee')), "{$tool} only reads");
            foreach (['CEO', 'CreditManager', 'AcademyDirector', 'Trainer', 'OperationsDirector'] as $role) {
                $this->assertNotContains($tool, $this->toolNames($role), "{$role} {$tool}");
            }
        }
        // Who was a trainee and was converted keeps reading the contract (the menu's
        // rule, ConsultantContractAccess::allows: a contract on the account), nothing
        // else of the trainee area; the same role never converted gets no contract.
        foreach (\App\Models\AcademyTrainee::POST_TRAINEE_ROLES as $role) {
            $converted = array_map(fn (array $d) => $d['function']['name'],
                $this->registry()->definitionsForUser($this->fakeUser($role, ['academy_contract_id' => 1])));
            $this->assertContains('get_my_consultant_contract', $converted, "converted {$role}");
            $this->assertNotContains('list_my_quizzes', $converted, $role);
            $this->assertNotContains('list_my_academy_documents', $converted, $role);
            $this->assertNotContains('get_my_consultant_contract', $this->toolNames($role), "{$role} never converted");
        }
    }

    /** LF-101025 — the trainer's home and the videos' Q&A page reach the routes' roles only. */
    public function test_the_trainer_academy_reads_follow_the_trainer_routes(): void
    {
        foreach (['get_trainer_dashboard', 'list_video_questions'] as $tool) {
            foreach (['Trainer', 'AcademyDirector', 'CEO', 'SuperAdmin'] as $role) {
                $this->assertContains($tool, $this->toolNames($role), "{$role} {$tool}");
            }
            foreach (['Trainee', 'Consultant', 'CreditManager', 'OperationsDirector'] as $role) {
                $this->assertNotContains($tool, $this->toolNames($role), "{$role} {$tool}");
            }
            $this->assertNotContains($tool, $this->registry()->availableWriteTools($this->fakeUser('Trainer')), "{$tool} only reads");
        }
    }

    /** LF-101025 — the Academy management pages: the read group of routes/academy.php, nothing wider. */
    public function test_the_academy_management_reads_follow_the_academy_routes(): void
    {
        foreach (['get_academy_overview', 'list_academy_classes', 'list_academy_trainees'] as $tool) {
            foreach (['AcademyDirector', 'CEO', 'SuperAdmin', 'OperationsDirector', 'NationalCoordinator', 'Coordinator', 'NorthCoordinator', 'AdministrativeCoordinator'] as $role) {
                $this->assertContains($tool, $this->toolNames($role), "{$role} {$tool}");
            }
            foreach (['Trainer', 'Trainee', 'Consultant', 'CreditManager', 'TeamDirector', 'FinancialDirector'] as $role) {
                $this->assertNotContains($tool, $this->toolNames($role), "{$role} {$tool}");
            }
            $this->assertNotContains($tool, $this->registry()->availableWriteTools($this->fakeUser('CEO')), "{$tool} only reads");
        }
    }
}
