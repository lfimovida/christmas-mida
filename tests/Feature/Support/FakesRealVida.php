<?php

namespace Tests\Feature\Support;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

/**
 * Respostas falsas da Real Vida para os testes dos simuladores públicos
 * (LF-1153 / LF-1154 / LF-100259). A seguradora real nunca é chamada:
 * autenticação e as três cotações (Vida Pleno, Acidentes Pessoais, Vida
 * Habitação/SOAP) são todas `Http::fake()`.
 *
 * `fakeRealVida($overrides)` regista PRIMEIRO os padrões do teste: no
 * `Http::fake()` do Laravel ganha o primeiro padrão registado que casa com
 * o URL, por isso um `'*sims/apg/quote*' => 400` do teste tem de vir antes
 * do OK por omissão.
 */
trait FakesRealVida
{
    /** URL da cotação Vida Pleno (a versão 71/72 vem do número de pessoas). */
    protected const VP_QUOTE = '*sims/fulllife/*';

    protected const PA_QUOTE = '*sims/apg/quote*';

    protected const VH_QUOTE = '*apiSimuladorRH*';

    /** Forma real de uma resposta do fulllife (PrintableVPResult lê estes campos). */
    protected function vpQuote(array $overrides = []): array
    {
        return array_merge([
            'capital' => 150000,
            'numAno' => 1,
            'premioComercialAnual' => 98.40,
            'custpApolice' => 5.00,
            'inem' => 4.92,
            'premioTotal' => 112.32,
            'premioTotalFrac' => 9.36,
            'listoCoberturasRVP' => [['nome' => 'Morte'], ['nome' => 'Invalidez Absoluta e Definitiva']],
        ], $overrides);
    }

    /** Forma real de um QuoteDto da APG: um plano por tamanho, `value` por período. */
    protected function paQuote(array $overrides = []): array
    {
        $plan = fn (string $name, float $value) => [
            'name' => $name,
            'value' => $value,
            'options' => [['name' => 'Despesas de Tratamento', 'value' => 1.10, 'options' => null]],
        ];

        return array_merge([
            'results' => [$plan('S', 8.50), $plan('M', 12.00), $plan('L', 15.75), $plan('XL', 21.30)],
            'message' => null,
        ], $overrides);
    }

    /**
     * Envelope SOAP do simulador RVH. `$projection` = [[ano, capital, prémio], …]
     * torna-se o DetalheSimulacaoProjectado, que é onde o VH devolve o capital.
     */
    protected function vhSoap(bool $sucesso = true, string $descErro = '', array $projection = [], string $annual = '123.45', string $fractioned = '10.29'): string
    {
        $rows = '';
        foreach ($projection as [$year, $capital, $premium]) {
            $rows .= "<DetalheSimulacaoProjectado><ano>{$year}</ano><Capital>{$capital}</Capital><PremioTotal>{$premium}</PremioTotal></DetalheSimulacaoProjectado>";
        }
        $projectionXml = $rows === '' ? '' : "<DetalheSimulacaoProjectado>{$rows}</DetalheSimulacaoProjectado>";

        return '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            . '<ObterResultadosSimulacaoRVHObjJsonResponse xmlns="http://tempuri.org/">'
            . '<ObterResultadosSimulacaoRVHObjJsonResult>'
            . '<Sucesso>' . ($sucesso ? 'true' : 'false') . '</Sucesso>'
            . '<DescErro>' . htmlspecialchars($descErro, ENT_XML1) . '</DescErro>'
            . "<PremioTotalAnual>{$annual}</PremioTotalAnual><PremioTotalFracionado>{$fractioned}</PremioTotalFracionado>"
            . $projectionXml
            . '</ObterResultadosSimulacaoRVHObjJsonResult>'
            . '</ObterResultadosSimulacaoRVHObjJsonResponse></soap:Body></soap:Envelope>';
    }

    /** Regista os padrões do teste antes dos OK por omissão (ver o docblock). */
    protected function fakeRealVida(array $overrides = []): void
    {
        Http::preventStrayRequests();
        Http::fake($overrides + [
            '*authentication/authenticate*' => Http::response(['token' => 'fake-token'], 200),
            self::VP_QUOTE => Http::response($this->vpQuote(), 200),
            self::PA_QUOTE => Http::response($this->paQuote(), 200),
            self::VH_QUOTE => Http::response($this->vhSoap(true, '', [[1, 150000, 123.45]]), 200, ['Content-Type' => 'text/xml']),
        ]);
    }

    /** O que o SimulatorVP.jsx envia (público): capital acima do mínimo do produto. */
    protected function vpPayload(array $overrides = []): array
    {
        return array_merge([
            'policyHolderNIF' => '',
            'policyHolderNIFIsForeign' => false,
            'numberOfInsurances' => 1,
            'birthDay1Insurance' => '1980-05-01T00:00:00.000Z',
            'birthDay2Insurance' => '',
            'capital' => 150000,
            'deadLine' => 1,
            'parcel' => 77,
            'date' => now()->addDays(2)->format('Y-m-d') . 'T00:00:00.000Z',
            'paymentType' => 1,
            'risks' => [0, 3],
            'email' => '',
            'phone' => '',
            'marketing_consent' => false,
        ], $overrides);
    }

    /** O que o SimulatorPersonalAccidents.jsx envia (público). */
    protected function paPayload(array $overrides = []): array
    {
        return array_merge([
            'birthday' => '1980-05-01T00:00:00.000Z',
            'payment' => 77,
            'version' => 29,
            'professionCode' => null,
            'professionRisk' => null,
            'quoteQuestions' => [],
            'email' => '',
            'phone' => '',
            'marketing_consent' => false,
        ], $overrides);
    }

    /** O que o SimulatorVH.jsx envia (público). */
    protected function vhPayload(array $overrides = []): array
    {
        return array_merge([
            'numPessoas' => 1,
            'dataNascimento1' => '1980-05-01',
            'dataNascimento2' => '',
            'capitalEmDivida' => 150000,
            'prazo' => 30,
            'projeccao' => 30,
            'spread' => '1',
            'euribor' => '2.217',
            'parcel' => 77,
            'risks' => [],
            'capitalAtualizado' => true,
            'dataInicio' => now()->addDays(2)->format('Y-m-d'),
            'email' => '',
            'phone' => '',
            'marketing_consent' => false,
        ], $overrides);
    }

    /** Nem a autenticação nem a cotação: a recusa aconteceu antes de gastar um token. */
    protected function assertRealVidaNotCalled(): void
    {
        Http::assertNothingSent();
    }

    /** O corpo que o controlador enviou à cotação que casa com `$urlPart`. */
    protected function sentTo(string $urlPart): ?array
    {
        $sent = null;
        Http::assertSent(function (ClientRequest $request) use (&$sent, $urlPart) {
            if (! str_contains($request->url(), $urlPart)) {
                return false;
            }
            $sent = $request->data();

            return true;
        });

        return $sent;
    }
}
