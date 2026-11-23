<?php

namespace Tests\Unit\NeedsYou;

use App\Support\MonthlyCommitmentAccess;
use Tests\TestCase;

/**
 * LF-1710 — a lista do servidor é a dos cartões: os papéis cuja página inicial
 * liga performance.analysis.personal (tests/fixtures/homepage_role_cards.json),
 * menos o Formando (modo de demonstração). Até a capacidade
 * `compromisso.preencher` chegar, é esta paridade que prende as duas pontas.
 */
class MonthlyCommitmentAccessTest extends TestCase
{
    public function test_roles_match_the_homepage_fixture_minus_the_trainee(): void
    {
        $fixture = json_decode((string) file_get_contents(base_path('tests/fixtures/homepage_role_cards.json')), true);
        $this->assertIsArray($fixture['roles'] ?? null);

        $linking = [];
        foreach ($fixture['roles'] as $role => $spec) {
            if (in_array('performance.analysis.personal', $spec['routes'] ?? [], true)) {
                $linking[] = $role;
            }
        }

        $this->assertEqualsCanonicalizing(
            array_values(array_diff($linking, ['Trainee'])),
            MonthlyCommitmentAccess::ROLES
        );
    }
}
