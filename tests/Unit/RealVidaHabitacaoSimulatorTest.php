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
     * Revisão LF-1163 — a unidade escrita na célula manda: «48 meses» são 4
     * anos (antes seguia como 48, por estar abaixo do tecto), «37 anos» são 37.
     */
    public function test_a_unit_written_in_the_cell_wins_over_the_guess(): void
    {
        $max = RealVidaHabitacaoSimulator::MAX_TERM_YEARS;

        // Meses, abaixo e acima do tecto, com e sem acento, singular e plural.
        $this->assertSame(4, FineFieldMapper::durationToYears('48 meses', $max));
        $this->assertSame(4, FineFieldMapper::durationToYears('48 Meses', $max));
        $this->assertSame(3, FineFieldMapper::durationToYears('36 meses', $max));
        $this->assertSame(40, FineFieldMapper::durationToYears('480 meses', $max));
        $this->assertSame(1, FineFieldMapper::durationToYears('12 mês', $max));
        $this->assertSame(1, FineFieldMapper::durationToYears('12 mes', $max));
        // Anos ficam anos, mesmo os que um número solto faria passar por meses.
        $this->assertSame(48, FineFieldMapper::durationToYears('48 anos', $max));
        $this->assertSame(1, FineFieldMapper::durationToYears('1 ano', $max));
        $this->assertSame(30, FineFieldMapper::durationToYears('30 Anos', $max));
        // Sem unidade, a regra antiga.
        $this->assertSame(48, FineFieldMapper::durationToYears('48', $max));
        $this->assertSame(40, FineFieldMapper::durationToYears(480, $max));
        // Dois números continuam a ser ilegíveis, com ou sem unidades.
        $this->assertNull(FineFieldMapper::durationToYears('30 anos (360 meses)', $max));
    }

    /**
     * Envelope SOAP com a forma REAL da resposta do WsSimuladorRH (campos e
     * ordem tal como vieram nas cotações de leitura de 03/09/2026 — LF-1145).
     */
    private function soapResponse(array $f): string
    {
        $rows = '';
        foreach ($f['detalhe'] ?? [] as [$ano, $capital, $premio]) {
            $rows .= "<DetalheSimulacaoProjectado><ano>$ano</ano><Capital>$capital</Capital><PremioTotal>$premio</PremioTotal></DetalheSimulacaoProjectado>";
        }

        return '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema"><soap:Body><ObterResultadosSimulacaoRVHObjJsonResponse xmlns="http://tempuri.org/"><ObterResultadosSimulacaoRVHObjJsonResult>'
            . "<PremioMorte>{$f['morte']}</PremioMorte><PremioITP>{$f['itp']}</PremioITP><PremioDg>{$f['dg']}</PremioDg>"
            . "<PremioComercialAnual>{$f['comercial']}</PremioComercialAnual><INEM>{$f['inem']}</INEM>"
            . "<PremioTotalAnual>{$f['anual']}</PremioTotalAnual><PremioTotalFracionado>{$f['fracionado']}</PremioTotalFracionado>"
            . '<CustpApolice>5.13</CustpApolice><Sucesso>true</Sucesso><DescErro />'
            . "<DetalheSimulacaoProjectado>$rows</DetalheSimulacaoProjectado>"
            . "<TaxaEuribor>{$f['euribor']}</TaxaEuribor><Spread>{$f['spread']}</Spread><Desconto>0</Desconto>"
            . '</ObterResultadosSimulacaoRVHObjJsonResult></ObterResultadosSimulacaoRVHObjJsonResponse></soap:Body></soap:Envelope>';
    }

    /** O que vai dentro de <pDadosSimulacao> no último pedido enviado. */
    private function sentField(string $tag): ?string
    {
        $value = null;
        \Illuminate\Support\Facades\Http::assertSent(function ($request) use ($tag, &$value) {
            if (preg_match("#<$tag>(.*?)</$tag>#", (string) $request->body(), $m)) {
                $value = $m[1];
            }

            return true;
        });

        return $value;
    }

    /**
     * LF-1145 — o defeito: o mapa cotava só Morte + IAD, com o capital fixo, e
     * escrevia 5,73 €/mês onde a GC, à mão, obtinha 10,59 € para o MESMO
     * cliente (200 000 €, 28 anos, 31 a.). Números reais da API (03/09/2026):
     * Morte 67,088 + ITP 50,304 + DG 6,608 + INEM 3,10 = 127,10 €/ano → 10,59.
     * A cotação por omissão tem de pedir as três opções e ler o fracionado.
     */
    public function test_by_default_the_map_quotes_itp60_and_doencas_graves_with_the_capital_following_the_loan(): void
    {
        config(['services.real_vida.vh.username' => 'u', 'services.real_vida.vh.password' => 'p']);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response($this->soapResponse([
            'morte' => '67.088', 'itp' => '50.304', 'dg' => '6.608', 'comercial' => '124', 'inem' => '3.10',
            'anual' => '127.10', 'fracionado' => '10.59', 'euribor' => '3.05', 'spread' => '0.75',
            'detalhe' => [[1, '200000', '127.1'], [2, '195872.6105557002', '134.97']],
        ]))]);

        $quote = (new RealVidaHabitacaoSimulator())->quoteMonthly([
            'birth_date_1' => '1995-06-02',
            'capital' => 200000,
            'term_years' => 28,
            'spread' => 0.75,
            'euribor' => 3.05,
        ]);

        $this->assertSame(10.59, $quote['monthly']);
        $this->assertSame(127.10, $quote['annual']);
        $this->assertSame(['Morte', 'Invalidez Absoluta e Definitiva', 'Invalidez Total e Permanente 60%', 'Doenças Graves'], $quote['coverages']);
        $this->assertSame(
            'Morte, Invalidez Absoluta e Definitiva, Invalidez Total e Permanente 60% e Doenças Graves — capital atualizado com o empréstimo',
            $quote['coverages_label']
        );
        $this->assertCount(2, $quote['projection']);
        $this->assertSame(134.97, $quote['projection'][1]['premioTotal']);

        // O pedido que sai: as três opções ligadas, mensal por débito directo,
        // capital e prazo tal como a coluna do mapa os tem.
        $this->assertSame('true', $this->sentField('ITP60'));
        $this->assertSame('true', $this->sentField('DoencasGraves'));
        $this->assertSame('true', $this->sentField('ActualizacaoCapitais'));
        $this->assertSame('Mensal', $this->sentField('Fraccionamento'));
        $this->assertSame('true', $this->sentField('DebitoConta'));
        $this->assertSame('200000.00', $this->sentField('Capital'));
        $this->assertSame('28', $this->sentField('PrazoAnos'));
        $this->assertSame('PlanoRH1Cab', $this->sentField('Versao'));
    }

    /**
     * A cotação manual da GC 202 (e-mail de 29/07/2026: «Seguro de Vida
     * Habitação, na Real Vida Seguros, ficaria 30.34€/mês»), reproduzida ao
     * cêntimo pelo SOAP com estas opções: 254 588,58 €, 35 anos, 2 titulares
     * (1989 e 1991) → 363,518 €/ano → 30,29 (a diferença de 0,05 é a data da
     * cotação). Sem ITP/DG, o mesmo pedido devolvia 17,28 — o valor «errado».
     */
    public function test_two_holders_reproduce_the_gcs_manual_quote(): void
    {
        config(['services.real_vida.vh.username' => 'u', 'services.real_vida.vh.password' => 'p']);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response($this->soapResponse([
            'morte' => '202.248', 'itp' => '131.264', 'dg' => '21.136', 'comercial' => '354.648', 'inem' => '8.87',
            'anual' => '363.518', 'fracionado' => '30.29', 'euribor' => '2.8', 'spread' => '0.65',
            'detalhe' => [[1, '254588.58', '363.51']],
        ]))]);

        $quote = (new RealVidaHabitacaoSimulator())->quoteMonthly([
            'birth_date_1' => '1989-08-01',
            'birth_date_2' => '1991-12-05',
            'capital' => 254588.58,
            'term_years' => 35,
            'spread' => 0.65,
            'euribor' => 2.8,
        ]);

        $this->assertSame(30.29, $quote['monthly']);
        $this->assertSame('PlanoRH2Cab', $this->sentField('Versao'));
        $this->assertSame('254588.58', $this->sentField('Capital'));
        $this->assertSame('1991-12-05T00:00:00', $this->sentField('DtNasc2PSeg'));
    }

    /**
     * As opções são da L&F (Configurações Gerais), não do código: desligadas,
     * o pedido sai sem elas e o valor volta ao de só Morte + IAD com capital
     * fixo — 68,768 €/ano → 5,73 (números reais, o valor que estava no mapa).
     */
    public function test_the_covers_can_be_switched_off_by_the_caller(): void
    {
        config(['services.real_vida.vh.username' => 'u', 'services.real_vida.vh.password' => 'p']);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response($this->soapResponse([
            'morte' => '67.088', 'itp' => '0', 'dg' => '0', 'comercial' => '67.088', 'inem' => '1.68',
            'anual' => '68.768', 'fracionado' => '5.73', 'euribor' => '3.05', 'spread' => '0.75',
            'detalhe' => [[1, '200000', '68.77'], [2, '200000', '74.14']],
        ]))]);

        $quote = (new RealVidaHabitacaoSimulator())->quoteMonthly([
            'birth_date_1' => '1995-06-02',
            'capital' => 200000,
            'term_years' => 28,
            'itp60' => false,
            'doencas_graves' => false,
            'update_capital' => false,
        ]);

        $this->assertSame(5.73, $quote['monthly']);
        $this->assertSame(['Morte', 'Invalidez Absoluta e Definitiva'], $quote['coverages']);
        $this->assertSame('Morte e Invalidez Absoluta e Definitiva — capital fixo no montante do empréstimo', $quote['coverages_label']);
        $this->assertSame('false', $this->sentField('ITP60'));
        $this->assertSame('false', $this->sentField('DoencasGraves'));
        $this->assertSame('false', $this->sentField('ActualizacaoCapitais'));
    }

    /**
     * Os códigos de fracionamento são os rv_code da tabela payment_splittings
     * (77 Mensal, 84 Trimestral, 83 Semestral, 65 Anual). Antes, 77 saía como
     * "Anual" e tudo o resto como "Mensal": o simulador público não dava por
     * isso (divide o anual no browser) mas `simulations.premium_fractioned`
     * guardava o prémio ANUAL nas simulações mensais. O 68 é o código interno
     * do mapa (débito directo mensal) e mantém-se. O prémio não muda com o
     * fracionamento (cotações reais: 341,852/ano → 85,46 trim., 170,92 sem.).
     */
    public function test_fraccionamento_follows_the_payment_splitting_codes(): void
    {
        $this->assertSame('Mensal', RealVidaHabitacaoSimulator::fraccionamentoFor(77));
        $this->assertSame('Mensal', RealVidaHabitacaoSimulator::fraccionamentoFor('77'));
        $this->assertSame('Trimestral', RealVidaHabitacaoSimulator::fraccionamentoFor(84));
        $this->assertSame('Semestral', RealVidaHabitacaoSimulator::fraccionamentoFor(83));
        $this->assertSame('Anual', RealVidaHabitacaoSimulator::fraccionamentoFor(65));
        $this->assertSame('Mensal', RealVidaHabitacaoSimulator::fraccionamentoFor(68));
        $this->assertSame('Mensal', RealVidaHabitacaoSimulator::fraccionamentoFor(null));
        $this->assertSame('Mensal', RealVidaHabitacaoSimulator::fraccionamentoFor(''));

        $sim = new RealVidaHabitacaoSimulator();
        $base = ['numPessoas' => 1, 'prazo' => 30, 'capitalEmDivida' => '100000.00', 'dataNascimento1' => '1980-01-01'];

        foreach ([77 => ['Mensal', 'true'], 84 => ['Trimestral', 'true'], 83 => ['Semestral', 'true'], 65 => ['Anual', 'false'], 68 => ['Mensal', 'true']] as $code => [$fracc, $debito]) {
            $xml = $sim->buildSoapRequest($base + ['parcel' => $code], 'u', 'p');
            $this->assertStringContainsString("<Fraccionamento>$fracc</Fraccionamento>", $xml, "parcel $code");
            $this->assertStringContainsString("<DebitoConta>$debito</DebitoConta>", $xml, "parcel $code");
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

    /**
     * LF-1529 — a TAN reaches the insurer as Euribor + spread, inside Real
     * Vida's ranges (Euribor 0–5%, spread 0–2,5%), adding up to the TAN
     * whenever the ranges allow it.
     */
    public function test_a_tan_is_split_into_euribor_and_spread_within_the_insurers_limits(): void
    {
        $cases = [
            'variable: the Euribor without the spread' => [3.622, 0.9, 2.722, 0.9],
            'fixed 5,1% without spread (prod proposal 293)' => [5.1, null, 5.0, 0.1],
            'fixed 5,1% with a spread cell' => [5.1, 0.9, 4.2, 0.9],
            'spread above 2,5% is capped, the rest goes as Euribor' => [4.0, 3.0, 1.5, 2.5],
            'TAN above 7,5%: quoted at both limits' => [8.0, 1.0, 5.0, 2.5],
            'TAN below its spread: no negative Euribor' => [0.5, 0.9, 0.0, 0.5],
            'negative spread is not sent' => [3.0, -0.2, 3.0, 0.0],
            'empty TAN keeps the spread' => [null, 0.9, 0.0, 0.9],
            'nothing at all' => [null, null, 0.0, 0.0],
        ];

        foreach ($cases as $label => [$tan, $spread, $euribor, $expectedSpread]) {
            $this->assertEqualsWithDelta(
                ['euribor' => $euribor, 'spread' => $expectedSpread],
                RealVidaHabitacaoSimulator::ratesFor($tan, $spread),
                0.00001,
                $label
            );
        }
    }
}
