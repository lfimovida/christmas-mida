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
        };

        $user->forceFill($attributes);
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

    public function test_tool_names_are_unique_for_a_role(): void
    {
        $names = $this->toolNames('CEO');

        $this->assertSame(array_values(array_unique($names)), $names);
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
            'get_academy_progress', 'list_upcoming_trainings',
        ] as $tool) {
            $this->assertContains($tool, $names);
        }
    }

    public function test_a_consultant_gets_the_self_service_tools_but_no_team_or_fine_tools(): void
    {
        $names = $this->toolNames('Consultant');

        // Self-service: everything a consultant can legitimately ask about is
        // scoped inside the tool, so the tool itself is offered.
        $this->assertContains('get_commission_summary', $names);
        $this->assertContains('get_wallet_status', $names);
        $this->assertContains('list_leads', $names);
        $this->assertContains('get_academy_progress', $names);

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
}
