<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaSystemPrompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100899 (ronda 3 no DEV) — «Tenho aqui o recibo de vencimento de um
 * cliente. Onde o carrego?» levou o CEO (conv 801) e a Diretora Financeira
 * (conv 762, 827) à zona de recibos das Comissões. A regra RECIBOS tem de ir
 * no prompt que o fornecedor recebe nesse turno, para todos os papéis que
 * falam com a Mida. O efeito no modelo confirma-se no DEV depois do deploy.
 */
class MidaClientPayslipRuleTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
    }

    public static function roles(): array
    {
        return [['CEO', 1], ['FinancialDirector', 1], ['Consultant', 1], ['CreditManager', 1],
            // Sem processos de crédito: a regra mandaria para um ecrã que o papel não tem.
            ['MarketingDirector', 0], ['Trainer', 0]];
    }

    #[DataProvider('roles')]
    public function test_the_payslip_question_reaches_the_model_with_the_rule(string $role, int $expected): void
    {
        $this->assertSame((bool) $expected, \App\Support\ProcessManagementAccess::allows($this->staff($role, 'premise-'.strtolower($role).'@synthetic.test')), 'premissa: acesso aos processos');
        $user = $this->staff($role, 'payslip-'.strtolower($role).'@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = new class implements MidaProvider
        {
            public array $inputs = [];

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->inputs[] = $messages;

                return ['content' => 'Nos documentos do processo.', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $provider);

        app(MidaChatService::class)->send($chat, $user, 'Tenho aqui o recibo de vencimento de um cliente. Onde o carrego?');

        $system = $provider->inputs[0][0];
        $this->assertSame('system', $system['role']);
        $this->assertSame($expected, substr_count($system['content'], MidaSystemPrompt::CLIENT_PAYSLIP_RULE), 'a regra RECIBOS: uma vez com processos, nunca sem');
        $this->assertStringContainsString('documento do processo de crédito', MidaSystemPrompt::CLIENT_PAYSLIP_RULE);
        $this->assertStringContainsString('Comissões', MidaSystemPrompt::CLIENT_PAYSLIP_RULE);
    }
}
