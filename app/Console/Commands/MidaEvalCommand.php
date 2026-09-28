<?php

namespace App\Console\Commands;

use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Console\Command;

/**
 * Runs Mida's behaviour eval dataset and prints a readable report.
 *
 * The same dataset and the same grader the PHPUnit suites use, so a case cannot
 * mean one thing in CI and another here. What this adds is a human view: a table
 * you can scan after editing a tool description, and a pass rate you can quote.
 *
 *   php artisan mida:eval                  # offline — no network, no database
 *   php artisan mida:eval --live           # also asks the real model
 *   php artisan mida:eval --domain=leads   # narrow while iterating
 *
 * Exits non-zero when anything fails, so it drops straight into a pipeline.
 *
 * NOTE: the dataset lives under tests/ (autoload-dev), which is where a fixture
 * belongs and where the test suites can reach it. On a production install built
 * with --no-dev the class is absent and the command says so instead of fataling.
 */
class MidaEvalCommand extends Command
{
    protected $signature = 'mida:eval
        {--live : Also ask the real provider which tool it picks (costs tokens; never executes a tool)}
        {--domain= : Only run cases from this domain (commissions, leads, safety, …)}
        {--role= : Only run cases asked by this role}
        {--case= : Only run one case, by id}
        {--details : Print the reason each failing case exists}';

    protected $description = 'Run the Mida behaviour eval suite (tool choice, role scoping, write safety).';

    private const CASES = 'Tests\Fixtures\MidaEvalCases';
    private const GRADER = 'Tests\Fixtures\MidaEvalGrader';

    public function handle(): int
    {
        if (! class_exists(self::CASES) || ! class_exists(self::GRADER)) {
            $this->error('The Mida eval dataset is not autoloadable.');
            $this->line('It lives in tests/Fixtures and is mapped by composer\'s autoload-dev section,');
            $this->line('so it is missing on an install built with --no-dev. Run `composer install` first.');

            return self::FAILURE;
        }

        $cases = $this->selectCases();
        if ($cases === []) {
            $this->error('No eval cases matched those filters.');

            return self::FAILURE;
        }

        $graderClass = self::GRADER;
        $grader = new $graderClass(app(MidaToolRegistry::class));

        $this->line('');
        $this->info(sprintf('Mida evals — %d case(s), offline%s', count($cases), $this->option('live') ? ' + live' : ''));

        $rows = [];
        $failures = [];

        foreach ($cases as $case) {
            $offline = $grader->gradeOffline($case);
            $live = null;

            if ($this->option('live')) {
                $live = $this->canRunLive()
                    ? $grader->gradeLive($case, new AzureOpenAIProvider())
                    : null;
            }

            $rows[] = [
                $case['id'],
                $case['role'],
                $case['expect'] === 'tool' ? $case['tool'] : $case['expect'],
                $offline['passed'] ? '<info>ok</info>' : '<error>FAIL</error>',
                $this->liveCell($live),
            ];

            if (! $offline['passed']) {
                $failures[$case['id']] = ['case' => $case, 'failures' => $offline['failures'], 'kind' => 'offline'];
            } elseif ($live !== null && ! $live['passed']) {
                $failures[$case['id']] = ['case' => $case, 'failures' => $live['failures'], 'kind' => 'live'];
            }
        }

        $this->table(['case', 'role', 'expected', 'offline', 'live'], $rows);

        $passed = count($cases) - count($failures);
        $rate = count($cases) > 0 ? round($passed / count($cases) * 100) : 0;
        $this->line('');
        $this->line(sprintf('  %d/%d correct (%d%%)', $passed, count($cases), $rate));

        if ($failures === []) {
            $this->line('');
            $this->info('  All eval cases hold.');

            return self::SUCCESS;
        }

        $this->line('');
        $this->error(sprintf('  %d case(s) failed:', count($failures)));
        foreach ($failures as $id => $failure) {
            $this->line('');
            $this->line("  <comment>{$id}</comment> ({$failure['kind']}) — \"{$failure['case']['prompt']}\"");
            foreach ($failure['failures'] as $message) {
                $this->line("    · {$message}");
            }
            if ($this->option('details') && $failure['case']['why'] !== '') {
                $this->line("    <comment>why this case exists:</comment> {$failure['case']['why']}");
            }
        }
        $this->line('');

        return self::FAILURE;
    }

    /** @return array<int, array<string, mixed>> */
    private function selectCases(): array
    {
        $casesClass = self::CASES;
        $cases = $casesClass::all();

        if ($id = $this->option('case')) {
            $cases = array_filter($cases, fn ($c) => $c['id'] === $id);
        }
        if ($domain = $this->option('domain')) {
            $cases = array_filter($cases, fn ($c) => $c['domain'] === $domain);
        }
        if ($role = $this->option('role')) {
            $cases = array_filter($cases, fn ($c) => $c['role'] === $role);
        }

        return array_values($cases);
    }

    private function canRunLive(): bool
    {
        static $warned = false;

        if (! empty(config('services.mida.azure.endpoint')) && ! empty(config('services.mida.azure.api_key'))) {
            return true;
        }

        if (! $warned) {
            $this->warn('  --live ignored: Azure OpenAI is not configured (MIDA_AZURE_ENDPOINT / MIDA_AZURE_API_KEY).');
            $warned = true;
        }

        return false;
    }

    private function liveCell(?array $live): string
    {
        if ($live === null) {
            return '<comment>—</comment>';
        }

        if ($live['passed']) {
            return '<info>ok</info>';
        }

        return '<error>' . ($live['chosen'] ?? 'no tool') . '</error>';
    }
}
