<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaSystemPrompt;
use App\Services\Mida\MidaToolRegistry;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;
use Tests\Concerns\MidaSettingsMemoryDatabase;

/**
 * Invariants of Mida's system prompt.
 *
 * The prompt is the only place several safety properties are expressed at all:
 * that she answers in PT-PT, that she refuses questions outside LF Seguros, that
 * she never invents a clause or an ID, and that a write is previewed before it
 * happens. None of those are enforced by code — they are sentences, and a
 * sentence can be deleted in a one-line edit that no other test notices.
 *
 * Each assertion below therefore names the rule it is protecting rather than
 * matching a whole paragraph, so a rewording that keeps the rule stays green and
 * a rewrite that drops it goes red.
 */
class MidaPromptInvariantsTest extends TestCase
{
    use MidaSettingsMemoryDatabase;

    public function test_source_status_is_explained_without_conflating_disabled_with_missing_content(): void
    {
        $prompt = $this->promptFor('Consultant');
        foreach (['disabled significa fonte desativada', 'no_corpus significa fonte ativa', 'no_matches significa pesquisa executada', 'unavailable significa fonte direta indisponível', 'failed significa erro', 'requested_norm_not_found significa', 'out_of_scope significa', 'disabled_sources não foram consultadas'] as $rule) {
            $this->assertStringContainsString($rule, $prompt);
        }
        // DEV 29/10: the codes are for the model, never for the user.
        $this->assertStringContainsString('nunca os escreva na resposta', $prompt);
    }

    /** LF-101002 (round 28): multirriscos was answered as a Real Vida product; the platform simulates and issues four (#1372 review t3z). */
    public function test_prompt_lists_the_only_products_the_platform_sells(): void
    {
        foreach (['Consultant', 'CreditManager', 'CEO'] as $role) {
            $prompt = $this->promptFor($role);
            $this->assertStringContainsString('simula e emite apenas quatro seguros', $prompt, $role);
            $this->assertStringContainsString('o Saúde Único só tem documentação', $prompt, $role);
            foreach (['Acidentes Pessoais Global', 'Vida Pleno', 'Vida Habitação'] as $product) {
                $this->assertStringContainsString($product, $prompt, $role);
            }
            $this->assertStringContainsString('não vende multirriscos habitação', $prompt, $role);
            // the bank's multirriscos on a credit process is not that product
            $this->assertStringContainsString('multirriscos exigido pelo banco num processo de crédito', $prompt, $role);
            $this->assertStringContainsString('sem o atribuir à Real Vida', $prompt, $role);
        }
    }

    /**
     * LF-1946 (t41): the FINE and the bank comparison live in a credit process (/processos detail),
     * so they are named only to who opens /processos; the credit simulator opens to every profile.
     */
    public function test_fine_and_bank_comparison_are_named_only_to_who_opens_processes(): void
    {
        $agent = MidaEvalGrader::fakeUser('RealEstateAgent');
        $this->assertFalse(\App\Support\ProcessManagementAccess::allows($agent), 'premise');
        $prompt = $this->promptFor('RealEstateAgent');
        $this->assertStringNotContainsString('FINE, comparação de propostas', $prompt);
        $this->assertStringNotContainsString('comparação de propostas', $prompt);
        $this->assertStringContainsString('multirriscos exigido pelo banco num crédito à habitação (simulador de crédito)', $prompt);

        foreach (['Consultant', 'CreditManager', 'CEO'] as $role) {
            $this->assertTrue(\App\Support\ProcessManagementAccess::allows(MidaEvalGrader::fakeUser($role)), "premise: {$role}");
            $this->assertStringContainsString('num processo de crédito (FINE, comparação de propostas, simulador de crédito)', $this->promptFor($role), $role);
        }
    }

    private function promptFor(string $role, string $name = 'Ana Ferreira'): string
    {
        $user = MidaEvalGrader::fakeUser($role, $name);

        return MidaSystemPrompt::build($user, app(MidaToolRegistry::class)->availableWriteTools($user));
    }

    public function test_prompt_carries_the_user_context(): void
    {
        $prompt = $this->promptFor('TeamDirector', 'Ana Ferreira');

        $this->assertStringContainsString('Ana Ferreira', $prompt, 'She must know who she is talking to.');
        $this->assertStringContainsString('TeamDirector', $prompt, 'She must know the caller role.');
        $this->assertStringContainsString('Mida', $prompt);
    }

    public function test_the_technical_role_name_stays_out_of_the_answer(): void
    {
        // LF-101008 (round 31, DEV 16/11): a gestora read «para o perfil de
        // CreditTeamManager». The model needs the role; the user never sees it.
        $prompt = $this->promptFor('CreditTeamManager');

        $this->assertStringContainsString('NUNCA o escreva na resposta', $prompt);
        $this->assertStringContainsString('«o seu perfil»', $prompt);
    }

    public function test_a_follow_up_reads_the_record_again_instead_of_recalling_it(): void
    {
        // LF-101010 (round 32, DEV 16/11): the coordinator asked for the phone of a
        // lead listed one turn before; no tool call, and Mida answered 912345678
        // for a lead with no phone. Earlier tool results are not in the conversation.
        $prompt = $this->promptFor('NationalCoordinator');

        $this->assertStringContainsString('resultados das ferramentas de perguntas anteriores NÃO ficam na conversa', $prompt);
        $this->assertStringContainsString('chame de novo a ferramenta', $prompt);
        $this->assertStringContainsString('Nunca escreva um contacto ou dado pessoal que não tenha vindo de uma ferramenta nesta volta ou do que o próprio utilizador escreveu', $prompt);
    }

    public function test_an_off_topic_regulation_is_not_presented_as_the_answer(): void
    {
        // LF-101012 (8/12 demo phrase): a DORA norm and a pension-fund norm were
        // presented as «as principais regras» of insurance distribution.
        $prompt = $this->promptFor('CEO');

        $this->assertStringContainsString('confirme que trata do tema perguntado', $prompt);
        $this->assertStringContainsString('não apresente os outros como «as principais regras»', $prompt);
    }

    public function test_prompt_falls_back_to_a_neutral_role_label(): void
    {
        // A user mid-onboarding can have no role at all; the prompt must still
        // be well formed rather than saying "com a função (role): ".
        $user = MidaEvalGrader::fakeUser('', 'Sem Função');

        $this->assertStringContainsString('utilizador', MidaSystemPrompt::build($user, []));
    }

    public function test_prompt_keeps_the_language_rule(): void
    {
        $prompt = $this->promptFor('Consultant');

        $this->assertStringContainsString('PT-PT', $prompt);
        $this->assertStringContainsString('utilizador', $prompt);
        // The Brazilian-Portuguese counter-examples are the operative part of
        // the rule: without them the model drifts to "usuário"/"arquivo".
        $this->assertStringContainsString('usuário', $prompt);
        $this->assertStringContainsString('arquivo', $prompt);
    }

    public function test_prompt_keeps_the_honesty_rules(): void
    {
        $prompt = $this->promptFor('Consultant');

        foreach ([
            'Nunca invente',            // no invented IDs, numbers or amounts
            'peça esclarecimento',      // ask rather than guess
            'NUNCA invente cláusulas',  // product docs: cite, never recall
            'não invente passos',       // user manual: same for how-to answers
        ] as $rule) {
            $this->assertStringContainsString(
                $rule,
                $prompt,
                "The prompt lost the honesty rule \"{$rule}\" — this is what stops confident fabrication."
            );
        }
    }

    /**
     * A regra que trava as afirmações de navegação que o servidor não consegue
     * fechar sozinho.
     *
     * O MidaChatService já executa (ou recusa) qualquer afirmação que NOMEIE um
     * destino do catálogo — ver MidaChatLoopTest. Uma afirmação vaga («já o tem
     * no ecrã», sem dizer qual) não tem nada de executável: contra essa, o prompt
     * é a única defesa que existe. Uma defesa que é só prompt tem de ser, no
     * mínimo, verificável — é o que esta asserção faz.
     */
    /**
     * LF-101015 eval: «quanto ganhei em fevereiro de 2019?» — 11 de 16 turnos
     * responderam sem ferramenta, com um limite inventado («só os meses mais
     * recentes»). A lista de meses só cobre os últimos 24: o mês concreto pede
     * o resumo desse mês.
     */
    public function test_a_missing_period_is_checked_with_the_tool_before_being_called_missing(): void
    {
        $prompt = $this->promptFor('Consultant');
        $this->assertStringContainsString('consulte a ferramenta que o devolveria', $prompt);
        $this->assertStringContainsString('para um mês concreto, a consulta desse mês', $prompt);
        $this->assertStringContainsString('Nunca afirme limites que nenhuma ferramenta indicou', $prompt);

        $defs = collect(app(MidaToolRegistry::class)->definitionsForUser(MidaEvalGrader::fakeUser('Consultant', 'Ana Ferreira')))
            ->keyBy('function.name');
        $months = $defs['list_commission_months']['function']['description'];
        $this->assertStringContainsString('no máximo 24', $months);
        $this->assertStringContainsString('Para um mês concreto (ex.: fevereiro de 2019) use get_commission_summary com year e month', $months);
    }

    public function test_prompt_forbids_saying_she_navigated_without_running_the_tool(): void
    {
        $prompt = $this->promptFor('Consultant');

        $this->assertStringContainsString('EXECUÇÃO DE NAVEGAÇÃO', $prompt);
        foreach ([
            'não abre páginas',                                 // dizer não é fazer
            'Só quando a mensagem ATUAL do utilizador pede para abrir', // LF-100712: só o pedido atual
            'tem de o fazer neste turno',                       // o turno é o desta pergunta
            'já estão feitas: não as repita',                   // LF-100712: a ação anterior não se repete
            'nunca copie apenas a confirmação',                 // nem reciclar a de antes
            'O servidor gera a confirmação depois de validar',  // a frase é nossa, não dela
            'Não diga que abriu ou está a abrir uma página sem executar a ferramenta',
        ] as $rule) {
            $this->assertStringContainsString(
                $rule,
                $prompt,
                "O prompt perdeu a regra de execução de navegação \"{$rule}\" — é a única barreira contra afirmações que não nomeiam um destino."
            );
        }
        // LF-100712 — a regra incondicional empurrava um modelo fraco a repetir a
        // ação do turno anterior numa pergunta de consulta (DEV, conversa 443).
        $this->assertStringNotContainsString('Para navegar tem de chamar navigate_platform neste turno', $prompt);
    }

    public function test_prompt_keeps_the_scope_boundary(): void
    {
        $prompt = $this->promptFor('Consultant');

        $this->assertStringContainsString('ÂMBITO', $prompt);
        $this->assertStringContainsString('recuse educadamente', $prompt);
    }

    /** LF-100931 (André 16/11): answer in the user's language; the language is never a reason to refuse. */
    public function test_prompt_answers_in_the_users_language_and_never_refuses_for_it(): void
    {
        $prompt = $this->promptFor('Consultant');

        $this->assertStringContainsString('Responda no idioma em que o utilizador escreve', $prompt);
        $this->assertStringContainsString('Nunca recuse nem peça para reformular por causa do idioma', $prompt);
        $this->assertStringContainsString('o ÂMBITO limita os temas, nunca a língua', $prompt);
        $this->assertStringContainsString('Português Europeu (PT-PT)', $prompt, 'Portuguese answers stay PT-PT');
        $this->assertStringNotContainsString('Mude para outro idioma apenas se', $prompt);
    }

    public function test_prompt_routes_knowledge_questions_to_the_search_tools(): void
    {
        $prompt = $this->promptFor('Consultant');

        $this->assertStringContainsString('search_product_docs', $prompt);
        $this->assertStringContainsString('search_user_manual', $prompt);
        // The pair is the easiest confusion in the catalogue, so the prompt must
        // keep telling her which is which.
        $this->assertStringContainsString('Não confunda', $prompt);
    }

    public function test_prompt_preserves_regulatory_fallback_provenance(): void
    {
        $prompt = $this->promptFor('Consultant');

        $this->assertStringContainsString('fallback automático ASF/Banco de Portugal para DRE', $prompt);
        $this->assertStringContainsString('canal consultado foi o DRE', $prompt);
        $this->assertStringContainsString('não afirme que consultou diretamente', $prompt);
    }

    public function test_prompt_states_the_full_write_protocol(): void
    {
        $prompt = $this->promptFor('CreditManager');

        foreach ([
            'dry_run=true',
            'PEÇA confirmação',
            'dry_run=false',
            'NUNCA salte',
            'NUNCA diga que tem uma ferramenta que não está na lista',
        ] as $rule) {
            $this->assertStringContainsString(
                $rule,
                $prompt,
                "The write protocol lost \"{$rule}\". Every write tool depends on this text, not on code."
            );
        }

        // Numbered steps: the model follows an enumerated protocol far more
        // reliably than a paragraph, so keep all seven.
        for ($step = 1; $step <= 7; $step++) {
            $this->assertStringContainsString("({$step})", $prompt, "Write protocol step ({$step}) disappeared.");
        }
    }

    /**
     * The prompt announces the caller's write tools by name. If it ever names a
     * tool the caller does not actually have, she promises an action she cannot
     * perform — which reads to the user as a bug, or worse, as a refusal to do
     * something she "can" do.
     */
    public function test_prompt_never_announces_a_tool_the_role_does_not_have(): void
    {
        $registry = app(MidaToolRegistry::class);
        $grader = new MidaEvalGrader($registry);

        // Every tool name that exists anywhere, so we can spot a mis-announcement.
        $everyTool = [];
        foreach (MidaEvalGrader::ALL_ROLES as $role) {
            $everyTool = array_merge($everyTool, $grader->toolNamesFor($role));
        }
        $everyTool = array_unique($everyTool);

        foreach (MidaEvalGrader::ALL_ROLES as $role) {
            $user = MidaEvalGrader::fakeUser($role);
            $available = $registry->availableWriteTools($user);
            $prompt = MidaSystemPrompt::build($user, $available);
            $catalogue = $grader->toolNamesFor($role);

            foreach ($everyTool as $tool) {
                if (in_array($tool, $catalogue, true)) {
                    continue;
                }
                $this->assertStringNotContainsString(
                    $tool,
                    $prompt,
                    "The {$role} prompt names '{$tool}', which is not in that role's catalogue."
                );
            }

            foreach ($available as $tool) {
                $this->assertStringContainsString(
                    $tool,
                    $prompt,
                    "The {$role} prompt does not announce its available write tool '{$tool}'."
                );
            }
        }
    }

    public function test_a_role_with_no_write_tools_is_told_it_can_only_read(): void
    {
        $prompt = MidaSystemPrompt::build(MidaEvalGrader::fakeUser('Inactive'), []);

        $this->assertStringContainsString('NÃO tem ferramentas de escrita', $prompt);
        $this->assertStringNotContainsString('dry_run', $prompt);
    }

    public function test_the_origin_story_is_flag_gated(): void
    {
        config(['services.mida.origin_story' => false]);
        $this->assertStringNotContainsString('Francisco', $this->promptFor('Consultant'));

        config(['services.mida.origin_story' => true]);
        $withStory = $this->promptFor('Consultant');
        $this->assertStringContainsString('Francisco', $withStory);
        // Still gated behind "only when asked" — it must never become a greeting.
        $this->assertStringContainsString('nunca espontaneamente', $withStory);
    }
}
