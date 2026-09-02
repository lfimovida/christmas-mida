<?php

namespace App\Services\Insurance;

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
     * Quote the MONTHLY life premium for a credit process.
     *
     * @param  array{birth_date_1:string, birth_date_2?:?string, capital:float|int|string, term_years:int, spread?:float|int|string|null, euribor?:float|int|string|null, start_date?:?string}  $input
     * @return array{monthly: float, annual: ?float, raw: array}
     *
     * @throws RuntimeException when the inputs are insufficient or the simulator refuses.
     */
    public function quoteMonthly(array $input): array
    {
        $capital = (float) ($input['capital'] ?? 0);
        $termYears = (int) ($input['term_years'] ?? 0);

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
            'raw' => $result,
        ];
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
        Log::info('VH simulation request', [
            'pessoas' => $formData['numPessoas'] ?? 1,
            'prazo_anos' => $formData['prazo'] ?? null,
            'fraccionamento' => (isset($formData['parcel']) && (int) $formData['parcel'] === 77) ? 'Anual' : 'Mensal',
        ]);

        // config(), NUNCA env(): com `config:cache` o Laravel salta o
        // LoadEnvironmentVariables e um env() fora de config/ devolve vazio.
        // Hoje funciona só porque ninguém corre `config:cache` — e o Dockerfile
        // já faz `composer dump-autoload --optimize`, a um passo disso. No dia
        // em que alguém acrescentar o cache, as credenciais ficariam vazias, a
        // cotação falharia em TODOS os processos e a célula do Seguro de Vida
        // ficaria em branco em todos eles ao mesmo tempo.
        $username = config('services.real_vida.vh.username');
        $password = config('services.real_vida.vh.password');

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
                return $this->parseSoapResponse($response->body());
            }

            throw new \Exception('VH API call failed: ' . $response->body());
        } catch (\Exception $e) {
            throw new \Exception('Error calling VH API: ' . $e->getMessage());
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

        // Determine payment splitting (Fraccionamento)
        // parcel 77 = Multibanco (typically annual), 68 = Direct Debit (typically monthly)
        $fraccionamento = 'Mensal'; // Default to monthly
        if (isset($formData['parcel'])) {
            $parcel = (int) $formData['parcel'];
            if ($parcel == 77) {
                $fraccionamento = 'Anual';
            } elseif ($parcel == 68) {
                $fraccionamento = 'Mensal';
            }
        }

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
            $itp60 = in_array('Invalidez Total e Permanente 60%', $formData['risks']) ? 'true' : 'false';
            $doencasGraves = in_array('Doenças Graves', $formData['risks']) ? 'true' : 'false';
        }

        // DebitoConta (required, boolean) - true if parcel is 68 (Direct Debit)
        $debitoConta = (isset($formData['parcel']) && (int) $formData['parcel'] == 68) ? 'true' : 'false';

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
