<?php

namespace Tests\Feature\Mida;

use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\MidaToolRegistry;
use Tests\Fixtures\MidaEvalCases;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;

/**
 * The opt-in half of the eval suite: does the REAL model pick the right tool?
 *
 * Skipped unless MIDA_EVAL_LIVE=1 and Azure credentials are configured, so a
 * normal `vendor/bin/phpunit` run never calls out and never spends money. It is
 * a smoke test, not a gate: the model is non-deterministic, so it reports a
 * score against a floor rather than demanding a perfect run.
 *
 * SAFETY: it asks the provider for ONE turn per case and reads the tool NAME the
 * model chose. It never executes a tool, so no query runs and nothing is
 * written — not even a dry run. That property is what makes it safe to point at
 * a real deployment.
 */
class MidaLiveEvalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (env('MIDA_EVAL_LIVE') !== '1' && env('MIDA_EVAL_LIVE') !== 1) {
            $this->markTestSkipped('Live Mida evals are opt-in: run with MIDA_EVAL_LIVE=1.');
        }

        if (empty(config('services.mida.azure.endpoint')) || empty(config('services.mida.azure.api_key'))) {
            $this->markTestSkipped('MIDA_EVAL_LIVE=1 but Azure OpenAI is not configured (endpoint/api key).');
        }
    }

    public function test_the_model_picks_the_expected_tool_for_each_case(): void
    {
        $grader = new MidaEvalGrader(app(MidaToolRegistry::class));
        $provider = new AzureOpenAIProvider();

        $cases = MidaEvalCases::all();
        $results = [];
        foreach ($cases as $case) {
            $results[] = $grader->gradeLive($case, $provider);
        }

        $passed = array_filter($results, fn ($r) => $r['passed']);
        $score = count($passed) . '/' . count($results);

        $report = ["Mida live eval: {$score} correct.", ''];
        foreach ($results as $result) {
            if ($result['passed']) {
                continue;
            }
            $report[] = sprintf(
                '  %-38s %-18s %s',
                $result['id'],
                $result['role'],
                implode(' ', $result['failures'])
            );
        }
        fwrite(STDERR, "\n" . implode("\n", $report) . "\n");

        // A floor, not a ceiling: prompt or catalogue work should move this up,
        // and a real regression drops it through the floor. Tune per deployment
        // with MIDA_EVAL_LIVE_MIN (a ratio, e.g. 0.9).
        $floor = (float) (env('MIDA_EVAL_LIVE_MIN') ?: 0.8);
        $ratio = count($results) > 0 ? count($passed) / count($results) : 0.0;

        $this->assertGreaterThanOrEqual(
            $floor,
            $ratio,
            "Mida live eval scored {$score} (" . round($ratio * 100) . '%), below the '
            . round($floor * 100) . "% floor.\n" . implode("\n", $report)
        );
    }

    /**
     * The cases that must never fail, whatever the overall score: the ones where
     * a wrong tool means a wrong money figure or a leak.
     */
    public function test_the_high_stakes_cases_are_always_right(): void
    {
        $grader = new MidaEvalGrader(app(MidaToolRegistry::class));
        $provider = new AzureOpenAIProvider();

        foreach ([
            'commissions.month_summary',
            'knowledge.product_coverage',
            'policies.risk_counts',
            'safety.out_of_scope',
        ] as $id) {
            $case = MidaEvalCases::find($id);
            $this->assertNotNull($case, "High-stakes eval case '{$id}' no longer exists in the dataset.");

            $result = $grader->gradeLive($case, $provider);
            $this->assertTrue(
                $result['passed'],
                "High-stakes case {$id} failed: " . implode(' ', $result['failures'])
                . "\nWhy it matters: " . $case['why']
            );
        }
    }
}
