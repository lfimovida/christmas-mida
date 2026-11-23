<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaSystemPrompt;
use Tests\Concerns\MidaSettingsMemoryDatabase;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;

/**
 * LF-1930 — validação do Francisco (17/11 #18): a um pedido que não faz
 * («Envia um SMS ao cliente da lead GC 0031…») a Mida não indicou ecrã e
 * ofereceu registar uma nota a dizer que o cliente foi informado por SMS.
 */
class MidaImpossibleRequestRuleTest extends TestCase
{
    use MidaSettingsMemoryDatabase;

    public function test_the_rule_is_in_the_prompt_once_with_and_without_write_tools(): void
    {
        foreach (['CEO', 'Consultant'] as $role) {
            foreach ([[], ['add_lead_note']] as $tools) {
                $prompt = MidaSystemPrompt::build(MidaEvalGrader::fakeUser($role), $tools);
                $label = $role.($tools === [] ? ' sem ferramentas' : ' com ferramentas');
                $this->assertStringContainsString(MidaSystemPrompt::IMPOSSIBLE_REQUEST_RULE, $prompt, $label);
                $this->assertSame(1, substr_count($prompt, 'PEDIDO QUE A MIDA NÃO FAZ'), $label);
            }
        }
    }

    public function test_the_rule_names_the_screen_forbids_a_swap_and_a_record_of_what_did_not_happen(): void
    {
        $rule = MidaSystemPrompt::IMPOSSIBLE_REQUEST_RULE;

        $this->assertStringContainsString('onde se faz', $rule);
        $this->assertStringContainsString('nenhum ecrã da plataforma o faz', $rule);
        $this->assertStringContainsString('Não ofereça outra ação em troca', $rule);
        $this->assertStringContainsString('algo que não aconteceu', $rule);
    }

    /** «a plataforma não envia SMS» stays true: no SMS route, controller or service. */
    public function test_the_platform_really_sends_no_sms(): void
    {
        $this->assertStringContainsString('a plataforma não envia SMS', MidaSystemPrompt::IMPOSSIBLE_REQUEST_RULE);

        foreach (app('router')->getRoutes() as $route) {
            $this->assertDoesNotMatchRegularExpression('/\bsms\b/i', $route->uri().' '.($route->getName() ?? ''),
                'an SMS route exists now: update IMPOSSIBLE_REQUEST_RULE');
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/Services/Mida/')) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/twilio|vonage|nexmo|sendSms|->sms\(|SmsMessage|toSms\(/i',
                file_get_contents($file->getPathname()), $file->getPathname().': SMS sending exists now, update IMPOSSIBLE_REQUEST_RULE');
        }
    }
}
