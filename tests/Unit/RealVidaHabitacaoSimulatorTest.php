<?php

namespace Tests\Unit;

use App\Services\Fine\FineFieldMapper;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Os dois defeitos que a validação do #190 apanhou: enquanto existiram, o botão
 * "Simular o nosso seguro" NUNCA conseguiu devolver um prémio — em processo
 * nenhum — e a linha 340 ("o seguro aplicado é o nosso") ficava por cumprir na
 * metade que interessa.
 */
class RealVidaHabitacaoSimulatorTest extends TestCase
{
    /**
     * Defeito 1 — o segurador exige "Data Início do Contrato maior que data
     * actual". Enviávamos hoje, e recebíamos sempre a recusa.
     */
    public function test_the_start_date_is_always_in_the_future(): void
    {
        Carbon::setTestNow('2026-08-24 10:00:00');

        $tomorrow = '2026-08-25';

        // Sem data: amanhã.
        $this->assertSame($tomorrow, RealVidaHabitacaoSimulator::futureStartDate(null));
        // Hoje é recusado pelo segurador: também vira amanhã.
        $this->assertSame($tomorrow, RealVidaHabitacaoSimulator::futureStartDate('2026-08-24'));
        // Uma data passada idem.
        $this->assertSame($tomorrow, RealVidaHabitacaoSimulator::futureStartDate('2020-01-01'));
        // Lixo não parseável não pode rebentar a simulação.
        $this->assertSame($tomorrow, RealVidaHabitacaoSimulator::futureStartDate('não é uma data'));
        // Uma data futura explícita é respeitada.
        $this->assertSame('2026-10-01', RealVidaHabitacaoSimulator::futureStartDate('2026-10-01'));

        Carbon::setTestNow();
    }

    /**
     * Defeito 2 — a linha "Duração" do mapa está em anos quando vem da FINE e
     * em meses nos mapas antigos preenchidos à mão. 480 meses seguiam como 480
     * ANOS e o segurador respondia "Prazo (anos) máximo do empréstimo : 57".
     */
    public function test_the_map_duration_reaches_the_insurer_in_years(): void
    {
        $max = RealVidaHabitacaoSimulator::MAX_TERM_YEARS;

        // Mapa antigo, em meses.
        $this->assertSame(40, FineFieldMapper::durationToYears('480', $max));
        $this->assertSame(37, FineFieldMapper::durationToYears('444', $max));
        // Mapa preenchido pela FINE, já em anos.
        $this->assertSame(37, FineFieldMapper::durationToYears('37', $max));
        $this->assertSame(30, FineFieldMapper::durationToYears('30', $max));
        // Formatação PT da célula.
        $this->assertSame(37, FineFieldMapper::durationToYears('37 anos', $max));
        $this->assertSame(30, FineFieldMapper::durationToYears('30,0', $max));
        // Célula vazia / sem valor não vira 0 anos.
        $this->assertNull(FineFieldMapper::durationToYears('', $max));
        $this->assertNull(FineFieldMapper::durationToYears(null, $max));
        $this->assertNull(FineFieldMapper::durationToYears('0', $max));

        // Seja qual for a origem, o que sai cabe no tecto do segurador.
        foreach (['480', '444', '37', '360', '30'] as $cell) {
            $this->assertLessThanOrEqual($max, FineFieldMapper::durationToYears($cell, $max));
        }
    }

    /**
     * A mina: env() dentro de um serviço. Funciona hoje só porque ninguém corre
     * `config:cache` — nesse dia o Laravel salta o LoadEnvironmentVariables, as
     * credenciais viriam vazias, a cotação falharia em TODOS os processos e a
     * célula do Seguro de Vida ficaria em branco em todos eles ao mesmo tempo
     * (que é exatamente o H1 deste PR, mas em massa).
     *
     * O teste corre sem nenhuma variável de ambiente correspondente e com a
     * config posta à mão: só passa se a leitura for por config().
     */
    public function test_the_insurer_credentials_come_from_config_not_from_env(): void
    {
        foreach (['RV_USERNAME_VH', 'RV_USERNAME', 'RV_PASSWORD_VH', 'RV_PASSWORD'] as $var) {
            putenv($var);
            unset($_ENV[$var], $_SERVER[$var]);
        }

        config([
            'services.real_vida.vh.username' => 'utilizador-de-config',
            'services.real_vida.vh.password' => 'palavra-de-config',
        ]);

        \Illuminate\Support\Facades\Http::fake([
            '*' => \Illuminate\Support\Facades\Http::response('<soap/>', 200),
        ]);

        try {
            (new RealVidaHabitacaoSimulator())->simulate([
                'numPessoas'      => 1,
                'prazo'           => 30,
                'capital'         => 100000,
                'dataNascimento1' => '1980-01-01',
            ]);
        } catch (\Throwable $e) {
            // A resposta falsa não é um envelope SOAP válido — o que interessa
            // aqui é o que foi ENVIADO.
        }

        \Illuminate\Support\Facades\Http::assertSent(function ($request) {
            $body = (string) $request->body();

            return str_contains($body, 'utilizador-de-config')
                && str_contains($body, 'palavra-de-config');
        });
    }
}
