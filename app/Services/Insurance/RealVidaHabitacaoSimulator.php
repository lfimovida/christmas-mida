<?php

namespace App\Services\Insurance;

use App\Exceptions\InsurerHttpException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Real Vida "Vida Habitação" (RealHabitação) simulator — the SOAP service the
 * public/staff VH simulator already uses, extracted so the Mapa de Simulações
 * can quote the life premium itself.
 *
 * Why the map needs it (Excel row 340 / LF-100079): the life-insurance figure in
 * a bank's FINE is NEVER used — "o seguro de vida aplicado é o nosso". The
 * Seguro de Vida row of the map is either quoted here, from our own simulator,
 * or left blank for the GC to fill by hand; the bank's number never lands on it.
 *
 * The SOAP request/response handling is the one previously inlined in
 * SimulateController (ObterResultadosSimulacaoRVHObjJson); it is unchanged, only
 * moved, so both callers stay on the same contract.
 */
class RealVidaHabitacaoSimulator
{
    private const ENDPOINT = 'https://online.realvidaseguros.pt/apiSimuladorRH/WsSimuladorRH.asmx';
    private const SOAP_ACTION = 'http://tempuri.org/ObterResultadosSimulacaoRVHObjJson';

    /** Provenance tag written on the map cell this service fills. */
    public const SOURCE = 'simulador_lf';

    /**
     * The insurer's ceiling for PrazoAnos ("Prazo (anos) máximo do empréstimo :
     * 57"). Quoted here so the unit-conversion guard below can be read without
     * the SOAP fault next to it.
     */
    public const MAX_TERM_YEARS = 57;

    /**
     * The insurer's ranges for the loan rate it projects the capital with
     * (LF-1529, measured 28/10/2026): «O valor da taxa Euribor 12 Meses deve
     * ser maior ou igual a 0 % e menor ou igual que 5 %» and «Valor de Spread
     * inválido. Por favor insira um valor entre 0 e 2.5%».
     */
    public const MAX_EURIBOR = 5.0;
    public const MAX_SPREAD = 2.5;

    /**
     * Optional covers of the RealHabitação tariff, by the names the VH simulator
     * form already sends in `risks` (config/lf.php `vh_coverages`). The base
     * plan (Morte + Invalidez Absoluta e Definitiva + the two "oferta" covers)
     * is always on; these two are the ITP60/DoencasGraves flags of the SOAP.
     */
    public const RISK_ITP60 = 'Invalidez Total e Permanente 60%';
    public const RISK_DOENCAS_GRAVES = 'Doenças Graves';

    /**
     * Fraccionamento by `payment_splittings.rv_code` (the codes the VH form
     * sends as `parcel`), plus 68 — the internal "débito directo mensal" code
     * the Mapa de Simulações uses. Before LF-1145 only 77 and 68 were mapped,
     * and 77 (= Mensal in the table) was sent as "Anual": the public simulator
     * never noticed because it divides PremioTotalAnual itself, but every saved
     * `simulations.premium_fractioned` for a monthly VH quote held the ANNUAL
     * premium, and Trimestral/Semestral went out as Mensal.
     */
    public const FRACCIONAMENTO_BY_CODE = [
        77 => 'Mensal',
        84 => 'Trimestral',
        83 => 'Semestral',
        65 => 'Anual',
        68 => 'Mensal',
    ];

    /**
     * Quote the MONTHLY life premium for a credit process.
     *
     * The premium is the insurer's FIRST-YEAR premium (RealHabitação is
     * re-priced every year with the insured's age and the outstanding capital)
     * divided by 12 — exactly what Real Vida's own simulator shows as "Valor a
     * pagar mensalmente" and what the GCs used to copy by hand into the map.
     *
     * Covers (LF-1145): before this, the map quoted Morte + IAD only, with the
     * capital frozen at the loan amount. The GCs' manual quotes to clients
     * (GC 202 → 30,34 €, GC 234 → 7,22 €, both matched to the cent by the SOAP)
     * carry ITP 60% + Doenças Graves and the capital tracking the loan — the
     * "Solução Recomendada … com Doenças Graves" of Real Vida's simulator. The
     * defaults below reproduce that; Admin → Configurações Gerais can switch
     * each cover off without a deploy (GeneralSetting::lifeQuoteOptions()).
     *
     * @param  array{birth_date_1:string, birth_date_2?:?string, capital:float|int|string, term_years:int, spread?:float|int|string|null, euribor?:float|int|string|null, start_date?:?string, itp60?:bool, doencas_graves?:bool, update_capital?:bool}  $input
     * @return array{monthly: float, annual: ?float, coverages: list<string>, coverages_label: string, projection: array, raw: array}
     *
     * @throws RuntimeException when the inputs are insufficient or the simulator refuses.
     */
    public function quoteMonthly(array $input): array
    {
        $capital = (float) ($input['capital'] ?? 0);
        $termYears = (int) ($input['term_years'] ?? 0);
        $options = self::optionsFrom($input);

        if (empty($input['birth_date_1'])) {
            throw new RuntimeException('Falta a data de nascimento do titular para simular o seguro de vida.');
        }
        if ($capital <= 0) {
            throw new RuntimeException('Falta o montante do empréstimo para simular o seguro de vida.');
        }
        if ($termYears <= 0) {
            throw new RuntimeException('Falta a duração do empréstimo (anos) para simular o seguro de vida.');
        }
        if ($termYears > self::MAX_TERM_YEARS) {
            // Sempre em ANOS aqui: quem chama converte (ver
            // ProcessManagementController::quoteLifeInsurance). Um prazo acima do
            // tecto do segurador é um erro de unidade ou de dados, e vale mais
            // dizê-lo do que devolver o SOAP fault do segurador.
            throw new RuntimeException(sprintf(
                'A duração do empréstimo (%d anos) excede o máximo do simulador (%d anos). Confirme a linha "Duração" do mapa.',
                $termYears,
                self::MAX_TERM_YEARS
            ));
        }

        $formData = [
            // O segurador exige uma data de início ESTRITAMENTE futura ("Data
            // Início do Contrato tem de ser maior que data actual"): com "hoje"
            // TODAS as simulações eram recusadas, em todos os processos
            // (validação #190). Amanhã é o primeiro valor que aceita.
            'dataInicio' => self::futureStartDate($input['start_date'] ?? null),
            'dataNascimento1' => $input['birth_date_1'],
            'dataNascimento2' => $input['birth_date_2'] ?? null,
            'numPessoas' => ! empty($input['birth_date_2']) ? 2 : 1,
            'capitalEmDivida' => number_format($capital, 2, '.', ''),
            'spread' => (string) ($input['spread'] ?? 0),
            'euribor' => (string) ($input['euribor'] ?? 0),
            'prazo' => $termYears,
            'projeccao' => $termYears,
            // Débito directo => prémio fracionado mensal, que é como o mapa de
            // simulações apresenta os seguros (a par da prestação mensal).
            'parcel' => 68,
            // Coberturas opcionais e actualização do capital em dívida (LF-1145).
            'risks' => self::risksFor($options),
            'capitalAtualizado' => $options['update_capital'],
        ];

        $result = $this->simulate($formData);

        if (isset($result['sucesso']) && $result['sucesso'] === false) {
            $message = trim(strip_tags(str_replace(['<br />', '<br>'], ' ', (string) ($result['descErro'] ?? ''))));
            throw new RuntimeException($message !== '' ? $message : 'O simulador da Real Vida não devolveu uma simulação.');
        }

        $monthly = (float) ($result['premioTotalFracionado'] ?? 0);
        $annual = isset($result['premioTotalAnual']) ? (float) $result['premioTotalAnual'] : null;

        if ($monthly <= 0 && $annual > 0) {
            $monthly = round($annual / 12, 2);
        }
        if ($monthly <= 0) {
            throw new RuntimeException('O simulador da Real Vida não devolveu um prémio válido.');
        }

        return [
            'monthly' => round($monthly, 2),
            'annual' => $annual,
            'coverages' => self::coveragesFor($options),
            'coverages_label' => self::coveragesLabel($options),
            'projection' => $result['detalheSimulacaoProjectado'] ?? [],
            'raw' => $result,
        ];
    }

    /**
     * The three LF-1145 switches, from the caller's input with the insurer's
     * "recommended" set as fallback — the set the GCs' manual quotes carry.
     *
     * @return array{itp60: bool, doencas_graves: bool, update_capital: bool}
     */
    public static function optionsFrom(array $input): array
    {
        return [
            'itp60' => (bool) ($input['itp60'] ?? true),
            'doencas_graves' => (bool) ($input['doencas_graves'] ?? true),
            'update_capital' => (bool) ($input['update_capital'] ?? true),
        ];
    }

    /**
     * LF-1529 — a loan's TAN as the Euribor + spread pair the insurer accepts.
     *
     * The map and the public credit simulator hold the WHOLE rate (TAN). Sent
     * as <Euribor>, a TAN above 5% was refused (prod proposal 293, a fixed
     * offer at 5,1%) and a variable TAN carried its spread twice. The
     * first-year premium, the only figure we show, does not move with the rate
     * (same premium for Euribor 1–5%); the rate only drives the projection of
     * later years. So the TAN is kept whole where it fits — Euribor = TAN −
     * spread — and otherwise pushed inside the insurer's ranges: up to 5% as
     * Euribor, the rest as spread up to 2,5%. A TAN above 7,5% is quoted at the
     * limits rather than refused.
     *
     * @return array{euribor: float, spread: float}
     */
    public static function ratesFor(?float $tan, ?float $spread): array
    {
        $spread = min(max((float) $spread, 0.0), self::MAX_SPREAD);

        if ($tan === null) {
            return ['euribor' => 0.0, 'spread' => round($spread, 4)];
        }

        $tan = max($tan, 0.0);
        $euribor = $tan - $spread;

        if ($euribor > self::MAX_EURIBOR) {
            $euribor = self::MAX_EURIBOR;
            $spread = min($tan - $euribor, self::MAX_SPREAD);
        } elseif ($euribor < 0) {
            // A TAN below its spread (a negative Euribor): the insurer takes no
            // negative rate, so the whole TAN goes as spread.
            $euribor = 0.0;
            $spread = min($tan, self::MAX_SPREAD);
        }

        return ['euribor' => round($euribor, 4), 'spread' => round($spread, 4)];
    }

    /** `risks` entries (VH-form vocabulary) for the optional covers switched on. */
    public static function risksFor(array $options): array
    {
        $risks = [];
        if (! empty($options['itp60'])) {
            $risks[] = self::RISK_ITP60;
        }
        if (! empty($options['doencas_graves'])) {
            $risks[] = self::RISK_DOENCAS_GRAVES;
        }

        return $risks;
    }

    /** Every cover in the quote, base plan first, as the client reads them. */
    public static function coveragesFor(array $options): array
    {
        return array_merge(['Morte', 'Invalidez Absoluta e Definitiva'], self::risksFor($options));
    }

    /**
     * One line for the map cell, the PDF and the settings page, e.g.
     * "Morte, Invalidez Absoluta e Definitiva, Invalidez Total e Permanente 60%
     * e Doenças Graves — capital atualizado com o empréstimo".
     */
    public static function coveragesLabel(array $options): string
    {
        $names = self::coveragesFor($options);
        $last = array_pop($names);
        $label = $names ? implode(', ', $names) . ' e ' . $last : $last;

        return $label . (! empty($options['update_capital'])
            ? ' — capital atualizado com o empréstimo'
            : ' — capital fixo no montante do empréstimo');
    }

    /**
     * A start date the insurer accepts: strictly after today. Anything missing,
     * unparseable or already past becomes tomorrow — a rejected simulation is
     * worse than a start date one day out, which does not move the premium.
     */
    public static function futureStartDate(?string $startDate): string
    {
        $tomorrow = now()->addDay()->startOfDay();

        if (empty($startDate)) {
            return $tomorrow->format('Y-m-d');
        }

        try {
            $date = \Illuminate\Support\Carbon::parse($startDate)->startOfDay();
        } catch (\Throwable $e) {
            return $tomorrow->format('Y-m-d');
        }

        return $date->lessThan($tomorrow) ? $tomorrow->format('Y-m-d') : $date->format('Y-m-d');
    }

    /**
     * Raw VH simulation — the form-data contract of the VH simulator page.
     *
     * @throws \Exception on transport failure (kept as-is for the existing caller).
     */
    public function simulate(array $formData): array
    {
        // Deliberately NOT logging $formData: it carries both holders' dates of
        // birth and the loan amount, and the Mapa de Simulações calls this on
        // every click. Only the non-identifying shape of the request is logged.
        $requestShape = [
            'pessoas' => $formData['numPessoas'] ?? 1,
            'capital' => $formData['capitalEmDivida'] ?? null,
            'prazo_anos' => $formData['prazo'] ?? null,
            'fraccionamento' => self::fraccionamentoFor($formData['parcel'] ?? null),
            'itp60' => in_array(self::RISK_ITP60, (array) ($formData['risks'] ?? []), true),
            'doencas_graves' => in_array(self::RISK_DOENCAS_GRAVES, (array) ($formData['risks'] ?? []), true),
            'capital_atualizado' => ! empty($formData['capitalAtualizado']),
        ];
        Log::info('VH simulation request', $requestShape);

        // config(), NUNCA env(): com `config:cache` o Laravel salta o
        // LoadEnvironmentVariables e um env() fora de config/ devolve vazio.
        // Hoje funciona só porque ninguém corre `config:cache` — e o Dockerfile
        // já faz `composer dump-autoload --optimize`, a um passo disso. No dia
        // em que alguém acrescentar o cache, as credenciais ficariam vazias, a
        // cotação falharia em TODOS os processos e a célula do Seguro de Vida
        // ficaria em branco em todos eles ao mesmo tempo.
        // LF-100406: sem credenciais não se envia o SOAP (a Real Vida recusava-o
        // e o log ganhava um erro por clique); InsurerNotConfiguredException
        // é tratada por quem chama como a seguradora indisponível.
        ['username' => $username, 'password' => $password] = RealVidaCredentials::for('vh');

        $soapBody = $this->buildSoapRequest($formData, $username, $password);

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'text/xml; charset=utf-8',
                'SOAPAction' => self::SOAP_ACTION,
            ])
                // The credit path calls this synchronously from a GC's click, so
                // an unresponsive insurer must fail fast instead of holding an
                // FPM worker for Laravel's 30s default.
                ->connectTimeout(5)
                ->timeout(12)
                ->withBody($soapBody, 'text/xml')
                ->post(self::ENDPOINT);

            Log::info('VH API Response Status: ' . $response->status());

            if ($response->successful()) {
                $parsed = $this->parseSoapResponse($response->body());

                // The premium breakdown, next to the request shape, is what a
                // "valor errado" report needs (LF-1145: prod process 5003 could
                // only be reasoned about from this line). No personal data.
                Log::info('VH simulation result', $requestShape + [
                    'sucesso' => $parsed['sucesso'] ?? null,
                    'premio_morte' => $parsed['premioMorte'] ?? null,
                    'premio_itp' => $parsed['premioITP'] ?? null,
                    'premio_dg' => $parsed['premioDg'] ?? null,
                    'premio_total_anual' => $parsed['premioTotalAnual'] ?? null,
                    'premio_total_fracionado' => $parsed['premioTotalFracionado'] ?? null,
                    'desc_erro' => $parsed['descErro'] ?? null,
                ]);

                return $parsed;
            }

            // O ESTADO HTTP viaja com a excepção: quem chama classifica por
            // ele (recusa de campo / avaria deles / bug nosso) em vez de
            // adivinhar pelo texto da mensagem — revisão do #337.
            throw new InsurerHttpException(
                $response->status(),
                $response->body(),
                'VH API call failed: HTTP ' . $response->status()
            );
        } catch (InsurerHttpException $e) {
            throw $e;
        } catch (ConnectionException $e) {
            // Ligação recusada / timeout: o tipo sobrevive, para quem chama
            // saber que é transporte e não uma resposta.
            throw $e;
        } catch (\Exception $e) {
            throw new \Exception('Error calling VH API: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Build the SOAP request for the VH API (WSDL:
     * ObterResultadosSimulacaoRVHObjJson).
     */
    public function buildSoapRequest($formData, $username, $password): string
    {
        $isoDate = function ($value) {
            if (empty($value)) {
                return '0001-01-01T00:00:00';
            }
            try {
                return (new \DateTime($value))->format('Y-m-d\TH:i:s');
            } catch (\Exception $e) {
                Log::warning('Invalid date format for VH simulation: ' . $value);

                return '0001-01-01T00:00:00';
            }
        };

        $dataInicio = $isoDate($formData['dataInicio'] ?? null);
        $dtNasc1PSeg = $isoDate($formData['dataNascimento1'] ?? null);
        $dtNasc2PSeg = $isoDate($formData['dataNascimento2'] ?? null);

        // Determine version based on number of people
        $versao = ($formData['numPessoas'] ?? 1) == 2 ? 'PlanoRH2Cab' : 'PlanoRH1Cab';

        // Fraccionamento from the payment_splittings rv_code (see
        // FRACCIONAMENTO_BY_CODE for the pre-LF-1145 mix-up).
        $fraccionamento = self::fraccionamentoFor($formData['parcel'] ?? null);

        $capital = $formData['capitalEmDivida'] ?? '0';
        $spread = $formData['spread'] ?? '0';
        $prazoAnos = (int) ($formData['prazo'] ?? 1);
        $prazoProjeccao = (int) ($formData['projeccao'] ?? $prazoAnos);
        $euribor = $formData['euribor'] ?? '0';
        $actualizacaoCapitais = isset($formData['capitalAtualizado']) && $formData['capitalAtualizado'] ? 'true' : 'false';

        // ITP60 / DoencasGraves: optional covers, flagged in the risks array.
        $itp60 = 'false';
        $doencasGraves = 'false';
        if (isset($formData['risks']) && is_array($formData['risks'])) {
            $itp60 = in_array(self::RISK_ITP60, $formData['risks']) ? 'true' : 'false';
            $doencasGraves = in_array(self::RISK_DOENCAS_GRAVES, $formData['risks']) ? 'true' : 'false';
        }

        // DebitoConta (required, boolean): a fractionated premium is collected
        // by direct debit; only the annual receipt is not. Verified (LF-1145,
        // read-only quotes): the flag does not move the premium either way.
        $debitoConta = $fraccionamento === 'Anual' ? 'false' : 'true';

        return '<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
    <soap:Body>
        <ObterResultadosSimulacaoRVHObjJson xmlns="http://tempuri.org/">
            <pDadosSimulacao>
                <Utilizador>' . htmlspecialchars((string) $username, ENT_XML1, 'UTF-8') . '</Utilizador>
                <Password>' . htmlspecialchars((string) $password, ENT_XML1, 'UTF-8') . '</Password>
                <Modalidade>RealHabitacao</Modalidade>
                <Versao>' . htmlspecialchars($versao, ENT_XML1, 'UTF-8') . '</Versao>
                <DataInicoContrato>' . htmlspecialchars($dataInicio, ENT_XML1, 'UTF-8') . '</DataInicoContrato>
                <DtNasc1PSeg>' . htmlspecialchars($dtNasc1PSeg, ENT_XML1, 'UTF-8') . '</DtNasc1PSeg>
                <DtNasc2PSeg>' . htmlspecialchars($dtNasc2PSeg, ENT_XML1, 'UTF-8') . '</DtNasc2PSeg>
                <Capital>' . htmlspecialchars((string) $capital, ENT_XML1, 'UTF-8') . '</Capital>
                <Spread>' . htmlspecialchars((string) $spread, ENT_XML1, 'UTF-8') . '</Spread>
                <PrazoAnos>' . htmlspecialchars((string) $prazoAnos, ENT_XML1, 'UTF-8') . '</PrazoAnos>
                <PrazoProjeccao>' . htmlspecialchars((string) $prazoProjeccao, ENT_XML1, 'UTF-8') . '</PrazoProjeccao>
                <DebitoConta>' . htmlspecialchars($debitoConta, ENT_XML1, 'UTF-8') . '</DebitoConta>
                <Fraccionamento>' . htmlspecialchars($fraccionamento, ENT_XML1, 'UTF-8') . '</Fraccionamento>
                <ActualizacaoCapitais>' . htmlspecialchars($actualizacaoCapitais, ENT_XML1, 'UTF-8') . '</ActualizacaoCapitais>
                <ITP60>' . htmlspecialchars($itp60, ENT_XML1, 'UTF-8') . '</ITP60>
                <DoencasGraves>' . htmlspecialchars($doencasGraves, ENT_XML1, 'UTF-8') . '</DoencasGraves>
                <Euribor>' . htmlspecialchars((string) $euribor, ENT_XML1, 'UTF-8') . '</Euribor>
            </pDadosSimulacao>
        </ObterResultadosSimulacaoRVHObjJson>
    </soap:Body>
</soap:Envelope>';
    }

    /** The SOAP Fraccionamento string for a `parcel` code; unknown/blank => Mensal. */
    public static function fraccionamentoFor($parcel): string
    {
        if ($parcel === null || $parcel === '') {
            return 'Mensal';
        }

        return self::FRACCIONAMENTO_BY_CODE[(int) $parcel] ?? 'Mensal';
    }

    /**
     * Parse the VH SOAP response
     * (ObterResultadosSimulacaoRVHObjJsonResult -> DadosSimulacaoResultadoRHProj).
     */
    public function parseSoapResponse($soapResponse): array
    {
        try {
            $xml = simplexml_load_string($soapResponse);
            if ($xml === false) {
                throw new \Exception('Invalid XML response');
            }

            $xml->registerXPathNamespace('soap', 'http://schemas.xmlsoap.org/soap/envelope/');
            $xml->registerXPathNamespace('tns', 'http://tempuri.org/');

            $result = $xml->xpath('//soap:Body//tns:ObterResultadosSimulacaoRVHObjJsonResult');
            if (empty($result)) {
                $result = $xml->xpath('//ObterResultadosSimulacaoRVHObjJsonResult');
            }
            if (empty($result)) {
                $result = $xml->xpath('//*[local-name()="ObterResultadosSimulacaoRVHObjJsonResult"]');
            }

            if (! empty($result)) {
                $resultXml = $result[0];

                $data = [
                    'premioMorte' => (string) ($resultXml->PremioMorte ?? 0),
                    'premioITP' => (string) ($resultXml->PremioITP ?? 0),
                    'premioDg' => (string) ($resultXml->PremioDg ?? 0),
                    'premioComercialAnual' => (string) ($resultXml->PremioComercialAnual ?? 0),
                    'inem' => (string) ($resultXml->INEM ?? 0),
                    'premioTotalAnual' => (string) ($resultXml->PremioTotalAnual ?? 0),
                    'premioTotalFracionado' => (string) ($resultXml->PremioTotalFracionado ?? 0),
                    'custpApolice' => (string) ($resultXml->CustpApolice ?? 0),
                    'sucesso' => (string) ($resultXml->Sucesso ?? 'false') === 'true',
                    'descErro' => (string) ($resultXml->DescErro ?? ''),
                    'taxaEuribor' => (string) ($resultXml->TaxaEuribor ?? 0),
                    'spread' => (string) ($resultXml->Spread ?? 0),
                    'desconto' => (string) ($resultXml->Desconto ?? 0),
                ];

                if (isset($resultXml->DetalheSimulacaoProjectado)) {
                    $detalhes = [];
                    foreach ($resultXml->DetalheSimulacaoProjectado->DetalheSimulacaoProjectado as $detalhe) {
                        $detalhes[] = [
                            'ano' => (int) ($detalhe->ano ?? 0),
                            'capital' => (float) ($detalhe->Capital ?? 0),
                            'premioTotal' => (float) ($detalhe->PremioTotal ?? 0),
                        ];
                    }
                    $data['detalheSimulacaoProjectado'] = $detalhes;
                }

                return $data;
            }

            // Fallback: convert the whole XML to an array.
            return json_decode(json_encode($xml), true) ?: [];
        } catch (\Exception $e) {
            Log::error('Error parsing VH SOAP response: ' . $e->getMessage());

            return ['error' => 'Failed to parse response: ' . $e->getMessage()];
        }
    }
}
