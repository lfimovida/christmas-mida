<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Mida\MidaErrorReporter;
use App\Services\Mida\MidaMemoryService;
use App\Services\Mida\MidaToolRegistry;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The two things about Mida's new surfaces that must hold with no database in
 * sight: what may enter long-term memory, and what may leave the app on its way
 * to GlitchTip.
 *
 * Both are decided by pure functions on purpose. A deny-list nobody can test
 * cheaply is a deny-list that rots, and this one is the RGPD control for a
 * feature whose whole job is to write things down and keep them.
 */
class MidaMemoryGuardTest extends TestCase
{
    private function memory(): MidaMemoryService
    {
        return new MidaMemoryService();
    }

    /**
     * Legitimate preferences must go through. A guard that refuses ordinary
     * Portuguese is one the model learns to route around — and these exact
     * phrases are the feature's reason to exist.
     */
    public function test_ordinary_working_preferences_are_accepted(): void
    {
        $allowed = [
            ['tratamento', 'Prefere ser tratado por tu.'],
            ['formato_valores', 'Quer sempre ver valores líquidos, não brutos.'],
            ['equipa', 'A equipa dele é a do Porto.'],
            ['detalhe_resposta', 'Prefere respostas curtas e diretas, sem tabelas.'],
            ['relatorios', 'Gosta de ver o resumo mensal antes do detalhe por apólice.'],
            // "significa" contains "nif" and "caracas" contains "raca": a
            // substring deny-list would refuse both of these.
            ['linguagem', 'Explique o que significa cada indicador antes do número.'],
            ['idioma', 'Fala com ele em português de Portugal.'],
        ];

        foreach ($allowed as [$key, $value]) {
            $this->assertNull(
                $this->memory()->reject($key, $value),
                "«{$value}» é uma preferência legítima e não devia ser recusada."
            );
        }
    }

    /**
     * Identifier-shaped data. Each of these would be a personal-data breach
     * sitting in a table that is injected into every future prompt.
     */
    public function test_identifiers_are_refused(): void
    {
        $refused = [
            ['cliente', 'O NIF do cliente é 123456789.'],
            ['nota', 'O contribuinte dele é 123 456 789.'],
            ['conta', 'O IBAN é PT50000201231234567890154.'],
            ['contacto', 'O telemóvel dele é 912345678.'],
            ['contacto', 'Escreve para joao.silva@exemplo.pt.'],
            ['nascimento', 'Nasceu a 12/03/1978.'],
            ['cartao', 'O cartão é 4111 1111 1111 1111.'],
            ['apolice_favorita', 'A apólice 4455667 é a mais importante.'],
        ];

        foreach ($refused as [$key, $value]) {
            $this->assertNotNull(
                $this->memory()->reject($key, $value),
                "«{$value}» contém um identificador e tinha de ser recusado."
            );
        }
    }

    /** RGPD special categories (art. 9.º) — never, whatever the model claims. */
    public function test_sensitive_categories_are_refused(): void
    {
        $refused = [
            ['contexto', 'O cliente tem uma doença crónica.'],
            ['contexto', 'Está grávida e quer rever o capital.'],
            ['contexto', 'Foi diagnosticado com diabetes.'],
            ['contexto', 'É de um partido político.'],
            ['contexto', 'Pertence ao sindicato dos bancários.'],
            ['contexto', 'A religião dele influencia a decisão.'],
            ['saude_cliente', 'Qualquer coisa.'],
            ['nif_do_cliente', 'Qualquer coisa.'],
        ];

        foreach ($refused as [$key, $value]) {
            $this->assertNotNull(
                $this->memory()->reject($key, $value),
                "«{$key}: {$value}» é sensível e tinha de ser recusado."
            );
        }
    }

    public function test_the_value_length_cap_is_a_real_number(): void
    {
        // Not a philosophical cap: this string is injected into EVERY prompt.
        $this->assertSame(300, MidaMemoryService::MAX_VALUE_LENGTH);
        $this->assertSame(30, MidaMemoryService::MAX_ENTRIES);
    }

    // -------------------------------------------- GlitchTip sanitisation --

    /**
     * The single most important assertion in this file: what we send to
     * GlitchTip when a tool throws. Tool arguments carry a client's name, NIF,
     * capital and cancellation reason — the KEYS describe the failure, the
     * VALUES would move personal data to a third-party error tracker.
     */
    public function test_only_argument_keys_are_reported_never_values(): void
    {
        $argKeys = new ReflectionMethod(MidaErrorReporter::class, 'argKeys');
        $argKeys->setAccessible(true);

        $reported = $argKeys->invoke(new MidaErrorReporter(), [
            'nome' => 'Maria Silva',
            'nif' => '123456789',
            'capital' => 250000,
            'cancel_reason' => 'Cliente mudou de banco',
            'dry_run' => false,
        ]);

        $this->assertSame(['cancel_reason', 'capital', 'dry_run', 'nif', 'nome'], $reported);

        $serialised = implode('|', $reported);
        foreach (['Maria Silva', '123456789', '250000', 'mudou de banco'] as $value) {
            $this->assertStringNotContainsString($value, $serialised, "O valor «{$value}» não pode sair da aplicação.");
        }
    }

    public function test_reporting_never_throws_even_with_nothing_wired(): void
    {
        $reporter = new MidaErrorReporter();
        $user = new User();
        $user->id = 7;

        // No Sentry DSN, and on some environments no Sentry SDK at all. A broken
        // error reporter turning a degraded reply into a 500 would be worse than
        // the failure it is reporting.
        $reporter->toolBreadcrumb('get_process', ['id' => 1], $user, 42);
        $reporter->captureToolFailure(new \RuntimeException('boom'), 'get_process', ['id' => 1], $user, 42);
        $reporter->captureProviderFailure(new \RuntimeException('boom'), 'azure', 429, $user, 42, true);
        $reporter->captureTurnFailure(new \RuntimeException('boom'), $user, 42, 'stream');

        $this->assertTrue(true);
    }

    // ------------------------------------------------------- tool labels --

    /**
     * The `label` in the SSE `tool` event is what the user reads while a tool
     * runs. Every tool the model can call needs one; the fallback exists so a
     * new tool degrades to a generic phrase instead of an empty bubble.
     */
    public function test_every_catalogued_tool_has_a_pt_pt_progress_label(): void
    {
        $registry = app(MidaToolRegistry::class);
        $catalog = new ReflectionMethod(MidaToolRegistry::class, 'catalog');
        $catalog->setAccessible(true);

        $labels = new \ReflectionClassConstant(MidaToolRegistry::class, 'TOOL_LABELS');
        $labels = $labels->getValue();

        foreach (array_keys($catalog->invoke($registry)) as $tool) {
            $this->assertArrayHasKey($tool, $labels, "A ferramenta {$tool} não tem etiqueta de progresso.");
            $this->assertNotSame('', trim($labels[$tool]));
        }

        $this->assertSame('A consultar as tuas comissões…', MidaToolRegistry::labelFor('get_commission_summary'));
        $this->assertNotSame('', MidaToolRegistry::labelFor('uma_ferramenta_que_nao_existe'));
    }
}
