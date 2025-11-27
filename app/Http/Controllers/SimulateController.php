<?php

namespace App\Http\Controllers;

use App\Models\FamilyRelationship;
use App\Models\PaymentOption;
use App\Models\PaymentSplitting;
use Inertia\Inertia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

class SimulateController extends Controller
{
    /**
     * Error code mapping for Real Vida Seguros API
     */
    private function getErrorMessage($errorCode, $field = null)
    {
        $messages = [
            900 => 'Campo obrigatório não preenchido',
            901 => 'Campo inválido',
            902 => 'Tamanho máximo excedido',
            910 => 'Número total de items inválido ou vazio',
            911 => 'Número(s) de item inválido(s)',
            912 => 'Valor fora dos parâmetros',
            913 => 'Valor inferior ao esperado',
            914 => 'Valor superior ao esperado',
            915 => 'Valor duplicado',
            // Additional error codes that may appear
            984 => 'Erro de validação no campo award (prémio/bonificação)',
        ];

        $message = $messages[$errorCode] ?? "Erro de validação (código: {$errorCode})";
        
        if ($field) {
            // Translate common field names to Portuguese
            $fieldTranslations = [
                'award' => 'Prémio/Bonificação',
                'birthDay' => 'Data de Nascimento',
                'capital' => 'Capital',
                'deadLine' => 'Prazo',
                'date' => 'Data',
                'paymentType' => 'Tipo de Pagamento',
                'risks' => 'Riscos/Coberturas',
            ];
            
            $fieldName = $fieldTranslations[$field] ?? $field;
            return "{$message} - Campo: {$fieldName}";
        }
        
        return $message;
    }

    /**
     * Parse API error response and extract error codes
     */
    private function parseApiError($responseBody)
    {
        // Try to parse as JSON first
        $data = json_decode($responseBody, true);
        
        if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
            // Check for error codes in response
            foreach ($data as $key => $value) {
                if (is_array($value) && isset($value[0])) {
                    $errorCode = (int)$value[0];
                    // Accept any numeric error code, not just 900-915
                    if (is_numeric($errorCode) && $errorCode > 0) {
                        return $this->getErrorMessage($errorCode, $key);
                    }
                }
                // Check if the value itself is an error code
                if (is_numeric($value) && $value > 0) {
                    return $this->getErrorMessage((int)$value, $key);
                }
            }
            
            // If we have field errors but couldn't parse codes, format them nicely
            $errorMessages = [];
            foreach ($data as $key => $value) {
                if (is_array($value)) {
                    $errorMessages[] = "Campo '{$key}': " . implode(', ', $value);
                } else {
                    $errorMessages[] = "Campo '{$key}': {$value}";
                }
            }
            if (!empty($errorMessages)) {
                return implode(' | ', $errorMessages);
            }
        }
        
        // If no structured error found, return the raw response
        return $responseBody;
    }

    /**
     * Get authentication token for VP/Saúde/Acidentes Pessoais APIs
     */
    private function getRVToken($apiType = 'vp')
    {
        $url = 'https://sims.realvidaseguros.pt/authentication/authenticate';
        
        // Use different credentials based on API type
        if ($apiType === 'vh') {
            // VH uses different credentials
            $username = env("RV_USERNAME_VH", env("RV_USERNAME"));
            $password = env("RV_PASSWORD_VH", env("RV_PASSWORD"));
        } else {
            // VP, Saúde, Acidentes Pessoais use the same credentials
            $username = env("RV_USERNAME_VP", env("RV_USERNAME"));
            $password = env("RV_PASSWORD_VP", env("RV_PASSWORD"));
        }

        $credentials = [
            'Username' => $username,
            'Password' => $password,
        ];

        try {
            $response = Http::asForm()->post($url, $credentials);

            if ($response->successful()) {
                $data = $response->json();
                $token = $data['token'] ?? null;
                
                if (empty($token)) {
                    Log::error("Token retrieval: Token not found in response", ['response' => $data]);
                    throw new \Exception('Token not found in authentication response');
                }
                
                return $token;
            }

            Log::error("Token retrieval failed", [
                'status' => $response->status(),
                'body' => $response->body()
            ]);
            throw new \Exception('Failed to retrieve token: HTTP ' . $response->status() . ' - ' . $response->body());
        } catch (\Exception $e) {
            Log::error("Token retrieval error: " . $e->getMessage());
            throw new \Exception('Error fetching token: ' . $e->getMessage());
        }
    }

    /**
     * Get simulation result for VP (Vida Pleno)
     */
    private function getSimulationResultForVP($formData, $token)
    {
        Log::info("VP FORMDATA:", $formData);

        // Fields to filter out
        $keysToRemove = ["name1", "name2", "policyHolderNIF"];

        if (!isset($formData["risks"]) || !in_array("18", $formData["risks"])) {
            $keysToRemove[] = "risk18value";
        }

        $filteredFormData = array_diff_key($formData, array_flip($keysToRemove));
        
        // Ensure risks is an array
        if (isset($filteredFormData['risks']) && !is_array($filteredFormData['risks'])) {
            $filteredFormData['risks'] = [$filteredFormData['risks']];
        }
        
        // Add award field if not present (required by API, default to 0)
        if (!isset($filteredFormData['award'])) {
            $filteredFormData['award'] = 0;
        }
        
        // Convert date strings to proper format if needed
        if (isset($filteredFormData['birthDay1Insurance']) && !empty($filteredFormData['birthDay1Insurance'])) {
            try {
                $date = new \DateTime($filteredFormData['birthDay1Insurance']);
                $filteredFormData['birthDay1Insurance'] = $date->format('Y-m-d\TH:i:s.000\Z');
            } catch (\Exception $e) {
                Log::warning("Invalid date format for birthDay1Insurance: " . $filteredFormData['birthDay1Insurance']);
            }
        }
        
        if (isset($filteredFormData['birthDay2Insurance']) && !empty($filteredFormData['birthDay2Insurance'])) {
            try {
                $date = new \DateTime($filteredFormData['birthDay2Insurance']);
                $filteredFormData['birthDay2Insurance'] = $date->format('Y-m-d\TH:i:s.000\Z');
            } catch (\Exception $e) {
                Log::warning("Invalid date format for birthDay2Insurance: " . $filteredFormData['birthDay2Insurance']);
            }
        }
        
        if (isset($filteredFormData['date']) && !empty($filteredFormData['date'])) {
            try {
                $date = new \DateTime($filteredFormData['date']);
                $filteredFormData['date'] = $date->format('Y-m-d\TH:i:s.000\Z');
            } catch (\Exception $e) {
                Log::warning("Invalid date format for date: " . $filteredFormData['date']);
            }
        }
        
        Log::info("VP Filtered Data:", $filteredFormData);

        $url = 'https://sims.realvidaseguros.pt/sims/fulllife/8/71';
        try {
            $response = Http::withToken($token)
                ->asJson()
                ->post($url, $filteredFormData);
            
            Log::info("VP API Response Status: " . $response->status());
            Log::info("VP API Response Body: " . $response->body());

            if ($response->successful()) {
                $data = $response->json();
                Log::info("VP API Success Data:", $data);
                return $data;
            }

            // Parse error response
            $errorMessage = $this->parseApiError($response->body());
            throw new \Exception('API call failed: ' . $errorMessage);
        } catch (\Exception $e) {
            if (strpos($e->getMessage(), 'API call failed') === false) {
                throw new \Exception('Error calling VP API: ' . $e->getMessage());
            }
            throw $e;
        }
    }

    /**
     * Get simulation result for Health (Saúde)
     */
    private function getSimulationResultForHealth($formData, $token)
    {
        Log::info("Health FORMDATA:", $formData);

        // Fields to filter out
        $keysToRemove = ["policyHolderNIF"];

        $filteredFormData = array_diff_key($formData, array_flip($keysToRemove));

        $houseHolders = [];

        if (!empty($filteredFormData['policyHolderAge'])) {
            $houseHolders[] = [
                'idade' => (int) $filteredFormData['policyHolderAge'],
                'grauParentesco' => 1
            ];
        }

        $amount = null;
        if (!empty($filteredFormData['amount'])) {
            $amount = (int) $filteredFormData['amount'];
        }

        foreach ($filteredFormData['houseHolders'] ?? [] as $holder) {
            if (!empty($holder['age']) && !empty($holder['relationship'])) {
            $houseHolders[] = [
                'idade' => (int) $holder['age'],
                'grauParentesco' => (int) $holder['relationship'],
            ];
            }
        }

        if (empty($houseHolders)) {
            throw new \Exception('Pelo menos um agregado familiar é obrigatório');
        }

        $payload = [
            'agregados' => $houseHolders,
        ];

        if (!empty($amount)) {
            $payload['valorPretendido'] = $amount;
        }
        
        Log::info("Health Payload:", $payload);

        $url = 'https://sims.realvidaseguros.pt/sims/health/aggregate/ext';
        try {
            $response = Http::withToken($token)
                ->asJson()
                ->post($url, $payload);
            
            Log::info("Health API Response Status: " . $response->status());
            Log::info("Health API Response Body: " . $response->body());

            if ($response->successful()) {
                $data = $response->json();
                Log::info("Health API Success Data:", $data);
                return $data;
            }

            // Parse error response
            $errorMessage = $this->parseApiError($response->body());
            throw new \Exception('API call failed: ' . $errorMessage);
        } catch (\Exception $e) {
            if (strpos($e->getMessage(), 'API call failed') === false) {
                throw new \Exception('Error calling Health API: ' . $e->getMessage());
            }
            throw $e;
        }
    }

    /**
     * Get simulation result for Personal Accidents (Acidentes Pessoais)
     * According to API documentation, this requires:
     * - professionCode (numeric): Code of the profession
     * - professionRisk (numeric): Risk of the profession
     * - quoteQuestions (array): Array of {questionNumber, answer}
     */
    private function getSimulationResultForPersonalAccidents($formData, $token)
    {
        Log::info("Personal Accidents FORMDATA:", $formData);

        // Transform data according to API requirements (QuoteRequestDto structure)
        $payload = [];
        
        // professionCode is required
        if (isset($formData['professionCode'])) {
            $payload['professionCode'] = (int) $formData['professionCode'];
        } else {
            throw new \Exception('professionCode is required but was not provided');
        }
        
        // professionRisk is required
        if (isset($formData['professionRisk'])) {
            $payload['professionRisk'] = (int) $formData['professionRisk'];
        } else {
            throw new \Exception('professionRisk is required but was not provided');
        }
        
        // quoteQuestions is required (array of QuoteQuestionDto)
        if (isset($formData['quoteQuestions']) && is_array($formData['quoteQuestions'])) {
            $payload['quoteQuestions'] = $formData['quoteQuestions'];
        } else {
            // If not provided, use empty array (but API might require it)
            $payload['quoteQuestions'] = [];
        }

        Log::info("Personal Accidents Payload (QuoteRequestDto):", $payload);

        $url = 'https://sims.realvidaseguros.pt/sims/personal_accidents';
        try {
            if (empty($token)) {
                throw new \Exception('Authentication token is required but was not provided');
            }
            
            Log::info("Personal Accidents API Request", [
                'url' => $url,
                'payload' => $payload,
                'token_present' => !empty($token),
                'token_length' => $token ? strlen($token) : 0
            ]);
            
            $response = Http::withToken($token)
                ->asJson()
                ->post($url, $payload);
            
            Log::info("Personal Accidents API Response Status: " . $response->status());
            Log::info("Personal Accidents API Response Body: " . $response->body());

            if ($response->successful()) {
                $data = $response->json();
                Log::info("Personal Accidents API Success Data:", $data);
                return $data;
            }

            // Parse error response
            $responseBody = $response->body();
            $errorMessage = $this->parseApiError($responseBody);
            
            // If error message is empty, try to get more details
            if (empty($errorMessage) || $errorMessage === '') {
                $errorMessage = 'Unknown error';
                if (!empty($responseBody)) {
                    $decoded = json_decode($responseBody, true);
                    if ($decoded) {
                        $errorMessage = json_encode($decoded);
                    } else {
                        $errorMessage = $responseBody;
                    }
                } else {
                    $errorMessage = "HTTP " . $response->status() . " - Empty response body";
                }
            }
            
            throw new \Exception('API call failed: ' . $errorMessage);
        } catch (\Exception $e) {
            if (strpos($e->getMessage(), 'API call failed') === false) {
                throw new \Exception('Error calling Personal Accidents API: ' . $e->getMessage());
            }
            throw $e;
        }
    }

    /**
     * Get simulation result for VH (Vida Habitação) - SOAP WebService
     */
    private function getSimulationResultForVH($formData)
    {
        Log::info("VH FORMDATA:", $formData);

        // VH uses SOAP WebService, different from REST APIs
        $url = 'https://online.realvidaseguros.pt/apiSimuladorRH/WsSimuladorRH.asmx';
        
        $username = env("RV_USERNAME_VH", env("RV_USERNAME"));
        $password = env("RV_PASSWORD_VH", env("RV_PASSWORD"));

        // Build SOAP request
        // Note: This is a simplified version - you may need to adjust based on actual SOAP structure
        $soapBody = $this->buildVHSoapRequest($formData, $username, $password);
        
        try {
            // Use the correct SOAPAction from WSDL
            $soapAction = 'http://tempuri.org/ObterResultadosSimulacaoRVHObjJson';
            
            $response = Http::withHeaders([
                'Content-Type' => 'text/xml; charset=utf-8',
                'SOAPAction' => $soapAction
            ])->withBody($soapBody, 'text/xml')
            ->post($url);
            
            Log::info("VH API Response Status: " . $response->status());
            Log::info("VH API Response Body: " . $response->body());

            if ($response->successful()) {
                // Parse SOAP response
                $data = $this->parseVHSoapResponse($response->body());
                Log::info("VH API Success Data:", $data);
                return $data;
            }

            throw new \Exception('VH API call failed: ' . $response->body());
        } catch (\Exception $e) {
            throw new \Exception('Error calling VH API: ' . $e->getMessage());
        }
    }

    /**
     * Build SOAP request for VH API
     * Based on WSDL: ObterResultadosSimulacaoRVHObjJson method
     */
    private function buildVHSoapRequest($formData, $username, $password)
    {
        // Format dates for SOAP (ISO 8601 format with time)
        $dataInicio = '0001-01-01T00:00:00';
        if (!empty($formData['dataInicio'])) {
            try {
                $date = new \DateTime($formData['dataInicio']);
                $dataInicio = $date->format('Y-m-d\TH:i:s');
            } catch (\Exception $e) {
                Log::warning("Invalid date format for dataInicio: " . $formData['dataInicio']);
            }
        }
        
        // Format birth dates - required for first person, optional for second
        $dtNasc1PSeg = '0001-01-01T00:00:00';
        if (!empty($formData['dataNascimento1'])) {
            try {
                $date = new \DateTime($formData['dataNascimento1']);
                $dtNasc1PSeg = $date->format('Y-m-d\TH:i:s');
            } catch (\Exception $e) {
                Log::warning("Invalid date format for dataNascimento1: " . $formData['dataNascimento1']);
            }
        }
        
        $dtNasc2PSeg = '0001-01-01T00:00:00';
        if (!empty($formData['dataNascimento2'])) {
            try {
                $date = new \DateTime($formData['dataNascimento2']);
                $dtNasc2PSeg = $date->format('Y-m-d\TH:i:s');
            } catch (\Exception $e) {
                Log::warning("Invalid date format for dataNascimento2: " . $formData['dataNascimento2']);
            }
        }
        
        // Determine version based on number of people
        $versao = ($formData['numPessoas'] ?? 1) == 2 ? 'PlanoRH2Cab' : 'PlanoRH1Cab';
        
        // Determine payment splitting (Fraccionamento)
        // parcel 77 = Multibanco (typically annual), 68 = Direct Debit (typically monthly)
        $fraccionamento = 'Mensal'; // Default to monthly
        if (isset($formData['parcel'])) {
            $parcel = (int)$formData['parcel'];
            if ($parcel == 77) {
                $fraccionamento = 'Anual';
            } elseif ($parcel == 68) {
                $fraccionamento = 'Mensal';
            }
        }
        
        // Capital (required)
        $capital = $formData['capitalEmDivida'] ?? '0';
        
        // Spread (required, double)
        $spread = $formData['spread'] ?? '0';
        
        // Prazo (term in years, required)
        $prazoAnos = (int)($formData['prazo'] ?? 1);
        $prazoProjeccao = $prazoAnos; // Same as prazoAnos for now
        
        // Euribor (required, double, nullable)
        $euribor = $formData['euribor'] ?? '0';
        
        // ActualizacaoCapitais (required, boolean)
        $actualizacaoCapitais = isset($formData['capitalAtualizado']) && $formData['capitalAtualizado'] ? 'true' : 'false';
        
        // ITP60 (required, boolean) - typically false unless specified
        $itp60 = 'false';
        
        // DebitoConta (required, boolean) - true if parcel is 68 (Direct Debit)
        $debitoConta = (isset($formData['parcel']) && (int)$formData['parcel'] == 68) ? 'true' : 'false';
        
        // Build SOAP request according to WSDL structure
        $soap = '<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
    <soap:Body>
        <ObterResultadosSimulacaoRVHObjJson xmlns="http://tempuri.org/">
            <pDadosSimulacao>
                <Utilizador>' . htmlspecialchars($username, ENT_XML1, 'UTF-8') . '</Utilizador>
                <Password>' . htmlspecialchars($password, ENT_XML1, 'UTF-8') . '</Password>
                <Modalidade>RealHabitacao</Modalidade>
                <Versao>' . htmlspecialchars($versao, ENT_XML1, 'UTF-8') . '</Versao>
                <DataInicoContrato>' . htmlspecialchars($dataInicio, ENT_XML1, 'UTF-8') . '</DataInicoContrato>
                <DtNasc1PSeg>' . htmlspecialchars($dtNasc1PSeg, ENT_XML1, 'UTF-8') . '</DtNasc1PSeg>
                <DtNasc2PSeg>' . htmlspecialchars($dtNasc2PSeg, ENT_XML1, 'UTF-8') . '</DtNasc2PSeg>
                <Capital>' . htmlspecialchars($capital, ENT_XML1, 'UTF-8') . '</Capital>
                <Spread>' . htmlspecialchars($spread, ENT_XML1, 'UTF-8') . '</Spread>
                <PrazoAnos>' . htmlspecialchars($prazoAnos, ENT_XML1, 'UTF-8') . '</PrazoAnos>
                <PrazoProjeccao>' . htmlspecialchars($prazoProjeccao, ENT_XML1, 'UTF-8') . '</PrazoProjeccao>
                <DebitoConta>' . htmlspecialchars($debitoConta, ENT_XML1, 'UTF-8') . '</DebitoConta>
                <Fraccionamento>' . htmlspecialchars($fraccionamento, ENT_XML1, 'UTF-8') . '</Fraccionamento>
                <ActualizacaoCapitais>' . htmlspecialchars($actualizacaoCapitais, ENT_XML1, 'UTF-8') . '</ActualizacaoCapitais>
                <ITP60>' . htmlspecialchars($itp60, ENT_XML1, 'UTF-8') . '</ITP60>
                <Euribor>' . htmlspecialchars($euribor, ENT_XML1, 'UTF-8') . '</Euribor>
            </pDadosSimulacao>
        </ObterResultadosSimulacaoRVHObjJson>
    </soap:Body>
</soap:Envelope>';
        
        return $soap;
    }

    /**
     * Parse SOAP response for VH API
     * Response structure: ObterResultadosSimulacaoRVHObjJsonResponse -> ObterResultadosSimulacaoRVHObjJsonResult -> DadosSimulacaoResultadoRHProj
     */
    private function parseVHSoapResponse($soapResponse)
    {
        try {
            // Register namespaces for XPath
            $xml = simplexml_load_string($soapResponse);
            if ($xml === false) {
                throw new \Exception('Invalid XML response');
            }
            
            // Register namespaces
            $xml->registerXPathNamespace('soap', 'http://schemas.xmlsoap.org/soap/envelope/');
            $xml->registerXPathNamespace('tns', 'http://tempuri.org/');
            
            // Extract the result data
            $result = $xml->xpath('//soap:Body//tns:ObterResultadosSimulacaoRVHObjJsonResult');
            
            if (empty($result)) {
                // Try without namespace prefix
                $result = $xml->xpath('//ObterResultadosSimulacaoRVHObjJsonResult');
            }
            
            if (empty($result)) {
                // Fallback: try to find any result element
                $result = $xml->xpath('//*[local-name()="ObterResultadosSimulacaoRVHObjJsonResult"]');
            }
            
            if (!empty($result)) {
                $resultXml = $result[0];
                
                // Extract all fields from DadosSimulacaoResultadoRHProj
                $data = [
                    'premioMorte' => (string)($resultXml->PremioMorte ?? 0),
                    'premioITP' => (string)($resultXml->PremioITP ?? 0),
                    'premioComercialAnual' => (string)($resultXml->PremioComercialAnual ?? 0),
                    'inem' => (string)($resultXml->INEM ?? 0),
                    'premioTotalAnual' => (string)($resultXml->PremioTotalAnual ?? 0),
                    'premioTotalFracionado' => (string)($resultXml->PremioTotalFracionado ?? 0),
                    'custpApolice' => (string)($resultXml->CustpApolice ?? 0),
                    'sucesso' => (string)($resultXml->Sucesso ?? 'false') === 'true',
                    'descErro' => (string)($resultXml->DescErro ?? ''),
                    'taxaEuribor' => (string)($resultXml->TaxaEuribor ?? 0),
                    'spread' => (string)($resultXml->Spread ?? 0),
                    'desconto' => (string)($resultXml->Desconto ?? 0),
                ];
                
                // Extract DetalheSimulacaoProjectado array if present
                if (isset($resultXml->DetalheSimulacaoProjectado)) {
                    $detalhes = [];
                    foreach ($resultXml->DetalheSimulacaoProjectado->DetalheSimulacaoProjectado as $detalhe) {
                        $detalhes[] = [
                            'ano' => (int)($detalhe->ano ?? 0),
                            'capital' => (float)($detalhe->Capital ?? 0),
                            'premioTotal' => (float)($detalhe->PremioTotal ?? 0),
                        ];
                    }
                    $data['detalheSimulacaoProjectado'] = $detalhes;
                }
                
                return $data;
            }
            
            // Fallback: convert entire XML to array
            $json = json_encode($xml);
            $data = json_decode($json, true);
            
            return $data;
        } catch (\Exception $e) {
            Log::error("Error parsing VH SOAP response: " . $e->getMessage());
            Log::error("SOAP Response: " . $soapResponse);
            return ['error' => 'Failed to parse response: ' . $e->getMessage()];
        }
    }

    // Public route methods
    public function index()
    {
        return Inertia::render('Simulate/Index');
    }

    public function vp()
    {
        $coverages = config('lf.vp_coverages');
        $props = [
            'title' => 'Simular VP',
            'type' => 'vp',
            'paymentSplittings' => PaymentSplitting::all(),
            'coverages' => $coverages,
            'paymentOptions' => PaymentOption::all()
        ];

        return Inertia::render('Simulate/Index', $props);
    }

    public function vh()
    {
        $coverages = config('lf.vh_coverages');
        $props = [
            'title' => 'Simular VH',
            'type' => 'vh',
            'paymentSplittings' => PaymentSplitting::all(),
            'coverages' => $coverages,
        ];

        return Inertia::render('Simulate/Index', $props);
    }

    public function health()
    {
        $props = [
            'title' => 'Simular health',
            'type' => 'health',
            'familyRelationships' => FamilyRelationship::all()
        ];

        return Inertia::render('Simulate/Index', $props);
    }

    public function personalAccidents()
    {
        $props = [
            'title' => 'Simular Acidentes Pessoais',
            'type' => 'personal-accidents',
        ];

        return Inertia::render('Simulate/Index', $props);
    }

    // POST endpoints
    public function simulateVP(Request $request)
    {
        Log::info("VP Simulation Request:", $request->all());

        try {
            $token = $this->getRVToken('vp');
                $result = $this->getSimulationResultForVP($request->all(), $token);

            return response()->json([
                'success' => true,
                'data' => $result,
            ], 200);
        } catch (\Exception $e) {
            Log::error("VP Simulation Error: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function simulateHealth(Request $request)
    {
        Log::info("Health Simulation Request:", $request->all());

        try {
            $token = $this->getRVToken('health');
            $result = $this->getSimulationResultForHealth($request->all(), $token);
            
            return response()->json($result, 200);
        } catch (\Exception $e) {
            Log::error("Health Simulation Error: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function simulateVH(Request $request)
    {
        Log::info("VH Simulation Request:", $request->all());

        try {
            $result = $this->getSimulationResultForVH($request->all());
            
            return response()->json([
                'success' => true,
                'data' => $result,
            ], 200);
            } catch (\Exception $e) {
            Log::error("VH Simulation Error: " . $e->getMessage());
                return response()->json([
                    'success' => false,
                    'error' => $e->getMessage(),
                ], 500);
            }
    }

    public function getPersonalAccidentsProfessions()
    {
        try {
            $token = $this->getRVToken('personal-accidents');
            
            if (empty($token)) {
                Log::error("Personal Accidents Professions: Token is empty");
                return response()->json([
                    'success' => false,
                    'error' => 'Failed to retrieve authentication token.',
                ], 401);
            }
            
            // Try both possible base URLs
            $baseUrls = [
                'https://sims.realvidaseguros.pt',
                'https://apigatewaysims.realvida.pt',
            ];
            
            $response = null;
            $lastError = null;
            
            foreach ($baseUrls as $baseUrl) {
                $url = "{$baseUrl}/sims/personal_accidents/professions";
                
                Log::info("Personal Accidents Professions Request", [
                    'url' => $url,
                    'token_present' => !empty($token),
                    'token_length' => strlen($token)
                ]);
                
                try {
                    $response = Http::withToken($token)->get($url);
                    
                    Log::info("Personal Accidents Professions Response", [
                        'url' => $url,
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]);
                    
                    // If successful, use this URL
                    if ($response->successful()) {
                        break;
                    }
                    
                    $lastError = "HTTP " . $response->status() . " - " . ($response->body() ?: "Empty response");
                } catch (\Exception $e) {
                    $lastError = $e->getMessage();
                    Log::warning("Personal Accidents Professions attempt failed for {$url}: " . $e->getMessage());
                    continue;
                }
            }
            
            if (!$response) {
                throw new \Exception('All endpoint attempts failed. Last error: ' . $lastError);
            }
            
            if ($response->successful()) {
                $data = $response->json();
                Log::info("Personal Accidents Professions Success", ['data' => $data]);
                return response()->json([
                    'success' => true,
                    'data' => $data,
                ], 200);
            }
            
            $errorBody = $response->body();
            $errorMessage = !empty($errorBody) ? $errorBody : "HTTP " . $response->status() . " - Empty response body";
            
            Log::error("Personal Accidents Professions Failed", [
                'status' => $response->status(),
                'error' => $errorMessage
            ]);
            
            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch professions: ' . $errorMessage,
            ], $response->status());
        } catch (\Exception $e) {
            Log::error("Personal Accidents Professions Exception: " . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function getPersonalAccidentsQuestions($professionId)
    {
        try {
            $token = $this->getRVToken('personal-accidents');
            
            if (empty($token)) {
                Log::error("Personal Accidents Questions: Token is empty");
                return response()->json([
                    'success' => false,
                    'error' => 'Failed to retrieve authentication token.',
                ], 401);
            }
            
            $url = "https://sims.realvidaseguros.pt/sims/personal_accidents/questions/{$professionId}";
            
            Log::info("Personal Accidents Questions Request", [
                'url' => $url,
                'professionId' => $professionId,
                'token_present' => !empty($token)
            ]);
            
            $response = Http::withToken($token)->get($url);
            
            Log::info("Personal Accidents Questions Response", [
                'status' => $response->status(),
                'body' => $response->body()
            ]);
            
            if ($response->successful()) {
                $data = $response->json();
                Log::info("Personal Accidents Questions Success", ['data' => $data]);
                return response()->json([
                    'success' => true,
                    'data' => $data,
                ], 200);
            }
            
            $errorBody = $response->body();
            $errorMessage = !empty($errorBody) ? $errorBody : "HTTP " . $response->status() . " - Empty response body";
            
            Log::error("Personal Accidents Questions Failed", [
                'status' => $response->status(),
                'error' => $errorMessage
            ]);
            
            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch questions: ' . $errorMessage,
            ], $response->status());
        } catch (\Exception $e) {
            Log::error("Personal Accidents Questions Exception: " . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function simulatePersonalAccidents(Request $request)
    {
        Log::info("Personal Accidents Simulation Request:", $request->all());

        try {
            $token = $this->getRVToken('personal-accidents');
            
            if (empty($token)) {
                Log::error("Personal Accidents: Failed to retrieve authentication token");
                return response()->json([
                    'success' => false,
                    'error' => 'Failed to retrieve authentication token. Please check your credentials.',
                ], 401);
            }
            
            $result = $this->getSimulationResultForPersonalAccidents($request->all(), $token);
            
            return response()->json([
                'success' => true,
                'data' => $result,
            ], 200);
        } catch (\Exception $e) {
            Log::error("Personal Accidents Simulation Error: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
