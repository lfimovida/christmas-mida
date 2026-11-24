<?php

namespace Tests\Feature\Mida;

use App\Services\Mida\MidaSystemPrompt;
use App\Support\ReviewProposalsAccess;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;

/**
 * LF-100990 (ronda de qualidade 22): «como anulo a proposta?» era respondido
 * de cor, com botões inventados e para qualquer perfil; «propostas de seguro
 * em curso» era respondido com apólices (list_policies).
 */
class MidaInsuranceProposalsMapTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    private const LINE = 'Propostas de seguro (não são apólices';

    private function mapFor(string $role, bool $insurance = true): string
    {
        $user = MidaEvalGrader::fakeUser($role);
        $user->forceFill(['can_access_insurance' => $insurance]);

        return MidaSystemPrompt::platformMap($user);
    }

    public function test_the_line_is_in_the_map_iff_the_role_reviews_proposals_and_cancel_steps_only_for_editors(): void
    {
        $seen = ['with' => 0, 'without' => 0, 'editor' => 0, 'nonEditor' => 0];
        foreach ([...MidaEvalGrader::ALL_ROLES, 'CreditTeamManager'] as $role) {
            foreach ([true, false] as $insurance) {
                $user = MidaEvalGrader::fakeUser($role);
                $user->forceFill(['can_access_insurance' => $insurance]);
                $map = MidaSystemPrompt::platformMap($user);
                $label = "{$role} (seguros: ".($insurance ? 'sim' : 'não').')';

                if (! ReviewProposalsAccess::allows($user)) {
                    $this->assertStringNotContainsString(self::LINE, $map, $label);
                    $this->assertStringNotContainsString('Cancelar Proposta', $map, $label);
                    $seen['without']++;

                    continue;
                }
                $seen['with']++;
                $this->assertStringContainsString(self::LINE, $map, $label);
                $this->assertMatchesRegularExpression('/[Nn]unca responda (a perguntas sobre propostas de seguro )?com apólices \(list_policies\)/u', $map, $label);
                if (in_array($role, MidaSystemPrompt::INSURANCE_PROPOSAL_EDITORS, true)) {
                    $this->assertStringContainsString('«Cancelar Proposta»', $map, $label);
                    $this->assertStringNotContainsString('Este perfil não cancela', $map, $label);
                    $seen['editor']++;
                } else {
                    $this->assertStringNotContainsString('«Cancelar Proposta»', $map, $label);
                    $this->assertStringContainsString('Este perfil não cancela propostas de seguro', $map, $label);
                    $seen['nonEditor']++;
                }
            }
        }
        foreach ($seen as $kind => $n) {
            $this->assertGreaterThan(0, $n, "nenhum perfil exercitou o caso {$kind}");
        }
    }

    /**
     * LF-101152 (Francisco's post-merge review of #1338): the line said «Não tem
     * ferramenta que liste propostas de seguro» while list_insurance_proposals
     * (LF-1953, #1643) was offered, so Mida refused the client's question. The
     * map names the tool exactly when the registry offers it to that user, and
     * says «não tem ferramenta» only when it does not.
     */
    public function test_the_map_and_the_offered_tools_never_contradict_on_insurance_proposals(): void
    {
        $registry = app(\App\Services\Mida\MidaToolRegistry::class);
        $seen = ['tool' => 0, 'noTool' => 0];
        foreach ([...MidaEvalGrader::ALL_ROLES, 'CreditTeamManager', 'Trainee'] as $role) {
            foreach ([true, false] as $insurance) {
                $user = MidaEvalGrader::fakeUser($role);
                $user->forceFill(['can_access_insurance' => $insurance]);
                $label = "{$role} (seguros: ".($insurance ? 'sim' : 'não').')';
                $offered = in_array('list_insurance_proposals', array_map(
                    fn (array $d) => $d['function']['name'] ?? $d['name'] ?? null,
                    $registry->definitionsForUser($user),
                ), true);
                $this->assertSame($offered, MidaSystemPrompt::listsInsuranceProposals($user), $label.': the prompt gate is the tool gate');
                $map = MidaSystemPrompt::platformMap($user);
                if (! str_contains($map, self::LINE)) {
                    $this->assertFalse($offered, $label.': tool offered but the map has no proposals line');

                    continue;
                }
                if ($offered) {
                    $this->assertStringContainsString('use list_insurance_proposals', $map, $label);
                    $this->assertStringNotContainsString('Não tem ferramenta que liste propostas', $map, $label);
                    $seen['tool']++;
                } else {
                    $this->assertStringContainsString('Não tem ferramenta que liste propostas', $map, $label);
                    $this->assertStringNotContainsString('list_insurance_proposals', $map, $label);
                    $seen['noTool']++;
                }
            }
        }
        foreach ($seen as $kind => $n) {
            $this->assertGreaterThan(0, $n, "nenhum perfil exercitou o caso {$kind}");
        }
    }

    /**
     * A lista de quem cancela é a do controlador: as duas guardas
     * (cancelar e mudar o estado) têm de continuar a dizer o mesmo.
     */
    public function test_the_editor_list_matches_the_controller_guards(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/ProposalsController.php'));
        foreach (['cancelInsuranceProposal', 'reviewInsuranceProposalPost', 'reactivateInsuranceProposal'] as $method) {
            $this->assertMatchesRegularExpression("/function {$method}\\(/", $source, $method);
            $body = substr($source, strpos($source, "function {$method}("), 2500);
            $this->assertSame(1, preg_match('/!\\s*in_array\\(\\$user_role,\\s*\\[([^\\]]+)\\]\\)/', $body, $m), "guarda de {$method}");
            $roles = array_map(fn ($r) => trim($r, " '\""), explode(',', $m[1]));
            sort($roles);
            $editors = MidaSystemPrompt::INSURANCE_PROPOSAL_EDITORS;
            sort($editors);
            $this->assertSame($editors, $roles, "{$method} admite outros perfis do que a Mida diz");
        }
    }

    public function test_cancel_questions_get_the_manual_hint(): void
    {
        config(['guided_tours.enabled' => true]);
        foreach ([
            'Um cliente desistiu do seguro. Como anulo a proposta?',
            'como cancelo uma proposta de seguro?',
            'Como reativo uma proposta cancelada?',
            'como anular a apólice de vida?',
        ] as $q) {
            $this->assertSame(MidaSystemPrompt::HOW_TO_HINT, MidaSystemPrompt::howToHint($q), $q);
        }
    }
}
