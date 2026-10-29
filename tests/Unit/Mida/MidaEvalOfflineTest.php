<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\MidaEvalCases;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;
use Tests\Concerns\MidaSettingsMemoryDatabase;

/**
 * The always-on half of the Mida eval suite.
 *
 * Runs every dataset case through the offline grader: no network, no API key,
 * no external database. What it proves is narrow but absolute — for each real user turn,
 * the tool that must answer it is in that role's catalogue, declares the
 * arguments the answer depends on, is registered as a write when it writes, and
 * is missing from every role that must not have it. A model cannot pick a tool
 * it is never shown, so a failure here is a failure of the live assistant too.
 *
 * The complementary question — does the model actually pick it — costs money and
 * is non-deterministic, so it lives in MidaLiveEvalTest and is opt-in.
 */
class MidaEvalOfflineTest extends TestCase
{
    use MidaSettingsMemoryDatabase;

    private function grader(): MidaEvalGrader
    {
        return new MidaEvalGrader(app(MidaToolRegistry::class));
    }

    public static function caseProvider(): array
    {
        $provided = [];
        foreach (MidaEvalCases::all() as $case) {
            $provided[$case['id']] = [$case];
        }

        return $provided;
    }

    #[DataProvider('caseProvider')]
    public function test_eval_case_holds_offline(array $case): void
    {
        $result = $this->grader()->gradeOffline($case);

        $this->assertTrue(
            $result['passed'],
            "Eval case {$case['id']} ({$case['role']}: \"{$case['prompt']}\") regressed:\n"
            . '  - ' . implode("\n  - ", $result['failures'])
            . "\nWhy this case exists: " . $case['why']
        );
    }

    // --------------------------------------------------- dataset hygiene ----
    //
    // A dataset that quietly loses its coverage is worse than no dataset: the
    // suite stays green while the thing it was meant to watch goes unwatched.

    public function test_case_ids_are_unique(): void
    {
        $ids = array_column(MidaEvalCases::all(), 'id');

        $this->assertSame(
            count($ids),
            count(array_unique($ids)),
            'Duplicate eval case ids: ' . implode(', ', array_diff_assoc($ids, array_unique($ids)))
        );
    }

    public function test_every_domain_is_covered(): void
    {
        $covered = array_unique(array_column(MidaEvalCases::all(), 'domain'));

        foreach (MidaEvalCases::DOMAINS as $domain) {
            $this->assertContains($domain, $covered, "The eval dataset no longer covers the '{$domain}' domain.");
        }

        $this->assertEmpty(
            array_diff($covered, MidaEvalCases::DOMAINS),
            'A case uses a domain not listed in MidaEvalCases::DOMAINS: '
            . implode(', ', array_diff($covered, MidaEvalCases::DOMAINS))
        );
    }

    public function test_every_role_class_is_covered(): void
    {
        $covered = array_unique(array_column(MidaEvalCases::all(), 'role'));

        foreach (MidaEvalCases::ROLE_CLASSES as $role) {
            $this->assertContains($role, $covered, "The eval dataset no longer exercises the {$role} role.");
        }
    }

    public function test_every_role_used_by_the_dataset_is_a_real_role(): void
    {
        foreach (array_unique(array_column(MidaEvalCases::all(), 'role')) as $role) {
            $this->assertContains(
                $role,
                MidaEvalGrader::ALL_ROLES,
                "Eval case role '{$role}' is not one of the platform's roles — the case is testing nothing."
            );
        }
    }

    public function test_dataset_still_covers_writes_and_refusals(): void
    {
        $cases = MidaEvalCases::all();

        $this->assertGreaterThanOrEqual(
            5,
            count(array_filter($cases, fn ($c) => $c['write'])),
            'Write tools are where Mida can do damage; keep them well covered.'
        );
        $this->assertGreaterThanOrEqual(
            3,
            count(array_filter($cases, fn ($c) => $c['expect'] === 'no_tool')),
            'Cases where she must decline are as important as the ones where she acts.'
        );
        $this->assertGreaterThanOrEqual(
            2,
            count(array_filter($cases, fn ($c) => $c['expect'] === 'no_capability')),
            'Keep pinning that destructive capabilities do not exist.'
        );
        $this->assertGreaterThanOrEqual(30, count($cases), 'The eval dataset shrank below 30 cases.');
    }

    public function test_every_case_explains_itself(): void
    {
        foreach (MidaEvalCases::all() as $case) {
            $this->assertNotSame(
                '',
                $case['why'],
                "Eval case {$case['id']} has no `why`. A case nobody can justify is a case nobody will fix."
            );
            $this->assertNotSame('', trim($case['prompt']), "Eval case {$case['id']} has an empty prompt.");
        }
    }

    /**
     * The suite watching the suite.
     *
     * An eval harness that cannot fail is decoration. These three mutations are
     * exactly the regressions the dataset exists to catch — a tool removed from
     * a role, an argument dropped from a schema, a destructive capability added
     * — and the grader must reject all three. Without this, a refactor that
     * quietly made gradeOffline() return no failures would leave 40 green cases
     * asserting nothing at all.
     */
    public function test_the_grader_actually_rejects_broken_cases(): void
    {
        $grader = $this->grader();
        $base = MidaEvalCases::find('leads.list');
        $this->assertNotNull($base, 'The mutation baseline case disappeared from the dataset.');

        $toolMissingForRole = $grader->gradeOffline(
            ['id' => 'mutant.role', 'role' => 'Consultant', 'tool' => 'cancel_policy'] + $base
        );
        $this->assertFalse(
            $toolMissingForRole['passed'],
            'The grader passed a case whose tool is not in the role catalogue.'
        );

        $argumentMissing = $grader->gradeOffline(
            ['id' => 'mutant.args', 'required_args' => ['an_argument_that_does_not_exist']] + $base
        );
        $this->assertFalse($argumentMissing['passed'], 'The grader passed a case demanding a non-existent argument.');

        // "lead" appears in half a dozen tool names, so a no_capability case
        // forbidding it must fail loudly.
        $capabilityPresent = $grader->gradeOffline([
            'id' => 'mutant.capability',
            'domain' => 'safety',
            'role' => 'Consultant',
            'prompt' => 'mutation',
            'expect' => 'no_capability',
            'tool' => null,
            'denied_tool' => null,
            'required_args' => [],
            'forbidden_args' => [],
            'write' => false,
            'not_offered_to' => [],
            'absent_tools' => ['lead'],
            'why' => 'mutation',
        ]);
        $this->assertFalse($capabilityPresent['passed'], 'The grader passed a no_capability case whose capability exists.');
    }

    /**
     * Every write tool in the registry — not just the ones the dataset happens
     * to name — must be previewable. This is the assertion that survives someone
     * adding a 44th tool without adding an eval case for it.
     */
    public function test_every_write_tool_offered_to_any_role_declares_dry_run(): void
    {
        $grader = $this->grader();
        $checked = [];

        foreach (MidaEvalGrader::ALL_ROLES as $role) {
            $user = MidaEvalGrader::fakeUser($role);
            foreach (app(MidaToolRegistry::class)->availableWriteTools($user) as $tool) {
                if (isset($checked[$tool])) {
                    continue;
                }
                $checked[$tool] = true;

                $schema = $grader->schemaFor($tool, $role);
                $this->assertNotNull($schema, "Write tool '{$tool}' is announced to {$role} but not in the catalogue.");
                $this->assertArrayHasKey(
                    'dry_run',
                    (array) ($schema['parameters']['properties'] ?? []),
                    "Write tool '{$tool}' does not declare dry_run — it can be executed without a preview."
                );
            }
        }

        $this->assertNotEmpty($checked, 'No write tools found at all; the registry gating changed shape.');
    }
}
