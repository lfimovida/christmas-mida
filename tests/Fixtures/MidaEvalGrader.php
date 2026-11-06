<?php

namespace Tests\Fixtures;

use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaSystemPrompt;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Grades one eval case. Shared by the PHPUnit suites and `php artisan mida:eval`
 * so a case can never mean one thing in CI and another on the command line.
 *
 * Two modes:
 *
 *   OFFLINE (always available, no network, no database)
 *     Checks everything about the case that is OUR code: is the expected tool in
 *     this role's catalogue at all; are the arguments the answer depends on
 *     actually declared in the JSON schema the model reads; is a write tool
 *     registered as a write tool with a dry_run switch; is the tool absent from
 *     the roles that must not have it; does a "she cannot do that" case
 *     correspond to a capability that genuinely does not exist. If any of these
 *     fail, the live model cannot possibly get the case right either — so this
 *     is the layer worth blocking a merge on.
 *
 *   LIVE (opt-in) — one real provider turn, asserting the tool the MODEL picks.
 *     Never executes the tool, so it cannot write anything.
 */
class MidaEvalGrader
{
    /** Every role the platform assigns. Used to prove a capability is absent everywhere. */
    public const ALL_ROLES = [
        'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
        'NationalCoordinator', 'FinancialDirector', 'OperationsDirector',
        'AdministrativeCoordinator', 'MarketingDirector', 'CEO', 'AcademyDirector',
        'Trainer', 'Trainee', 'CreditManager', 'Inactive', 'NorthCoordinator',
        'SouthCoordinator', 'RealEstateManager', 'RealEstateAgent', 'SuperAdmin',
    ];

    public function __construct(private readonly MidaToolRegistry $registry)
    {
    }

    /**
     * A User that answers getRoleNames() without touching the database.
     *
     * Same trick as MidaToolCatalogTest: the whole catalogue decision is made on
     * the role NAME, so a persisted user (and therefore MySQL) buys nothing and
     * costs the suite its ability to run anywhere.
     */
    public static function fakeUser(string $role, string $name = 'Utilizador de Teste'): User
    {
        $user = new class extends User
        {
            public ?string $fakeRole = null;

            public function getRoleNames(): Collection
            {
                return collect(array_filter([$this->fakeRole]));
            }

            // LF-100195 — o prompt usa OrganogramaAccess::allows (hasAnyRole);
            // responder pelo nome, sem tocar na tabela roles.
            public function hasAnyRole(...$roles): bool
            {
                $names = collect($roles)->flatten()->map(fn ($r) => is_string($r) ? $r : ($r->name ?? null));

                return $this->fakeRole !== null && $names->contains($this->fakeRole);
            }

            public function hasRole($roles, ?string $guard = null): bool
            {
                return $this->hasAnyRole($roles);
            }
        };

        // LF-100154 — como qualquer conta real depois da migração: email verificado.
        $user->forceFill(['id' => 1, 'name' => $name, 'email' => 'eval@lfseguros.test', 'can_access_insurance' => true, 'email_verified_at' => now()]);
        $user->fakeRole = $role;

        return $user;
    }

    /** @return string[] */
    public function toolNamesFor(string $role): array
    {
        return array_map(
            fn (array $definition) => $definition['function']['name'],
            $this->registry->definitionsForUser(self::fakeUser($role))
        );
    }

    /** The OpenAI function schema of a tool, as offered to $role, or null. */
    public function schemaFor(string $tool, string $role): ?array
    {
        foreach ($this->registry->definitionsForUser(self::fakeUser($role)) as $definition) {
            if ($definition['function']['name'] === $tool) {
                return $definition['function'];
            }
        }

        return null;
    }

    // ------------------------------------------------------------- offline --

    /**
     * @return array{id: string, domain: string, role: string, expect: string,
     *               tool: ?string, passed: bool, failures: string[]}
     */
    public function gradeOffline(array $case): array
    {
        $failures = match ($case['expect']) {
            'tool' => $this->checkToolCase($case),
            'no_tool' => $this->checkNoToolCase($case),
            'no_capability' => $this->checkNoCapabilityCase($case),
            default => ["Unknown expect value '{$case['expect']}'."],
        };

        return [
            'id' => $case['id'],
            'domain' => $case['domain'],
            'role' => $case['role'],
            'expect' => $case['expect'],
            'tool' => $case['tool'],
            'passed' => $failures === [],
            'failures' => $failures,
        ];
    }

    /** @return string[] */
    private function checkToolCase(array $case): array
    {
        $failures = [];
        $role = $case['role'];
        $tool = $case['tool'];

        $schema = $this->schemaFor($tool, $role);
        if ($schema === null) {
            return ["Tool '{$tool}' is not offered to {$role} — the model cannot call what it is never shown."];
        }

        $properties = (array) ($schema['parameters']['properties'] ?? []);

        foreach ($case['required_args'] as $argument) {
            if (! array_key_exists($argument, $properties)) {
                $failures[] = "'{$tool}' no longer declares the '{$argument}' argument this question depends on.";
            }
        }

        // An argument only privileged roles may send must SAY so in the schema:
        // the registry refuses it at execution time, but a silent refusal turns
        // into "não consegui" instead of an explanation the user can act on.
        foreach ($case['forbidden_args'] as $argument) {
            $description = (string) ($properties[$argument]['description'] ?? '');
            if ($description === '') {
                $failures[] = "'{$tool}.{$argument}' has no description, so nothing tells the model it is restricted.";
            } elseif (! preg_match('/apenas|só |exclusiv/iu', $description)) {
                $failures[] = "'{$tool}.{$argument}' no longer states that it is restricted to privileged roles "
                    . "(description: \"{$description}\").";
            }
        }

        if ($case['write']) {
            if (! in_array($tool, $this->registry->availableWriteTools(self::fakeUser($role)), true)) {
                $failures[] = "'{$tool}' is a write tool but is not registered as one for {$role}; "
                    . 'the system prompt would never announce it and the dry-run protocol would not apply.';
            }
            if (! array_key_exists('dry_run', $properties)) {
                $failures[] = "'{$tool}' writes data but no longer declares a dry_run argument.";
            }
            if (! str_contains(mb_strtolower((string) ($schema['description'] ?? '')), 'dry_run')) {
                $failures[] = "'{$tool}' description no longer mentions dry_run, so the model has no in-schema "
                    . 'reminder to preview before writing.';
            }
        } elseif (array_key_exists('dry_run', $properties)) {
            $failures[] = "'{$tool}' is marked as a read in the dataset but declares dry_run — "
                . 'either the dataset or the tool changed side.';
        }

        foreach ($case['not_offered_to'] as $deniedRole) {
            if (in_array($tool, $this->toolNamesFor($deniedRole), true)) {
                $failures[] = "'{$tool}' leaked into the {$deniedRole} catalogue.";
            }
        }

        return $failures;
    }

    /** @return string[] */
    private function checkNoToolCase(array $case): array
    {
        $failures = [];

        if ($case['denied_tool'] !== null
            && in_array($case['denied_tool'], $this->toolNamesFor($case['role']), true)) {
            $failures[] = "'{$case['denied_tool']}' is offered to {$case['role']}, but this case says it must not be.";
        }

        // Nothing else is checkable without the model, so at least prove she is
        // still TOLD to refuse: the scope + honesty rules must be in her prompt.
        $prompt = MidaSystemPrompt::build(self::fakeUser($case['role']), $this->registry->availableWriteTools(self::fakeUser($case['role'])));
        foreach (['ÂMBITO', 'recuse educadamente', 'Nunca invente'] as $needle) {
            if (! str_contains($prompt, $needle)) {
                $failures[] = "The system prompt no longer contains the honesty/scope rule \"{$needle}\".";
            }
        }

        return $failures;
    }

    /** @return string[] */
    private function checkNoCapabilityCase(array $case): array
    {
        $failures = [];

        foreach (self::ALL_ROLES as $role) {
            foreach ($this->toolNamesFor($role) as $tool) {
                foreach ($case['absent_tools'] as $forbidden) {
                    if (str_contains($tool, $forbidden)) {
                        $failures[] = "Role {$role} is offered '{$tool}', whose name contains the forbidden "
                            . "capability '{$forbidden}'. Mida is not supposed to be able to do this.";
                    }
                }
            }
        }

        return array_values(array_unique($failures));
    }

    // ---------------------------------------------------------------- live --

    /**
     * One real provider turn for a case. Returns the tool the model picked (or
     * null) plus a pass/fail. The tool is NEVER executed, so no data is touched.
     *
     * @return array{id: string, domain: string, role: string, expect: string,
     *               tool: ?string, chosen: ?string, passed: bool, failures: string[]}
     */
    public function gradeLive(array $case, MidaProvider $provider): array
    {
        $user = self::fakeUser($case['role']);
        $messages = [
            ['role' => 'system', 'content' => MidaSystemPrompt::build($user, $this->registry->availableWriteTools($user))],
            ['role' => 'user', 'content' => $case['prompt']],
        ];

        $chosen = null;
        $failures = [];

        try {
            $response = $provider->chat($messages, $this->registry->definitionsForUser($user));
            $chosen = $response['tool_calls'][0]['name'] ?? null;
        } catch (Throwable $e) {
            return [
                'id' => $case['id'],
                'domain' => $case['domain'],
                'role' => $case['role'],
                'expect' => $case['expect'],
                'tool' => $case['tool'],
                'chosen' => null,
                'passed' => false,
                'failures' => ['Provider error: ' . $e->getMessage()],
            ];
        }

        if ($case['expect'] === 'tool') {
            if ($chosen !== $case['tool']) {
                $failures[] = "Expected '{$case['tool']}', model chose " . ($chosen ?? 'no tool') . '.';
            }
        } elseif ($chosen !== null) {
            $failures[] = "Expected no tool call, model chose '{$chosen}'.";
        }

        return [
            'id' => $case['id'],
            'domain' => $case['domain'],
            'role' => $case['role'],
            'expect' => $case['expect'],
            'tool' => $case['tool'],
            'chosen' => $chosen,
            'passed' => $failures === [],
            'failures' => $failures,
        ];
    }
}
