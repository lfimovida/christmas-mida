<?php

namespace App\Http\Controllers;

use App\Models\FamilyRelationship;
use App\Models\MarketingConsent;
use App\Models\PaymentOption;
use App\Models\PaymentSplitting;
use App\Models\Simulation;
use Inertia\Inertia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use App\Services\MockModeService;

class SimulateController extends Controller
{
    /** Holds the detected error type from the last API call (used to enrich error responses) */
    private ?string $lastApiErrorType = null;

    /**
     * Validate NIF (Portuguese or foreign)
     * Portuguese NIF: exactly 9 digits
     * Foreign NIF: 5-20 alphanumeric characters
     *
     * @param string|null $nif The NIF to validate
     * @param bool $isForeign Whether this is a foreign NIF
     * @param bool $isOptional Whether the NIF is optional (empty allowed)
     * @return string|null Error message or null if valid
     */
    private function validateNIF(?string $nif, bool $isForeign = false, bool $isOptional = true): ?string
    {
        if (empty($nif)) {
            return $isOptional ? null : 'O NIF é obrigatório.';
        }

        if ($isForeign) {
            if (!preg_match('/^[a-zA-Z0-9]+$/', $nif)) {
                return 'O NIF estrangeiro deve conter apenas letras e números.';
            }
            if (strlen($nif) < 5) {
                return 'O NIF estrangeiro deve ter pelo menos 5 caracteres.';
            }
            if (strlen($nif) > 20) {
                return 'O NIF estrangeiro não pode ter mais de 20 caracteres.';
            }
        } else {
            if (!preg_match('/^\d{9}$/', $nif)) {
                return 'O NIF deve ter exatamente 9 dígitos.';
            }
        }

        return null;
    }

    /**
     * Error code mapping for Real Vida Seguros API
     */
    private function getErrorMessage($errorCode, $field = null)
    {
        $fieldTranslations = [
            'award'       => 'Prémio',
            'birthDay'    => 'Data de Nascimento',
            'capital'     => 'Capital',
            'deadLine'    => 'Prazo',
            'date'        => 'Data',
            'paymentType' => 'Tipo de Pagamento',
            'risks'       => 'Coberturas',
            'risks 52'    => 'Doenças Graves',
            'risk52Value' => 'Doenças Graves',
        ];

        // Specific field+code combinations with user-friendly messages
        if ($field === 'award' && $errorCode === 984) {
            return 'O prémio calculado é inferior ao mínimo de 93,66 €/mês. Reduza as coberturas selecionadas ou aumente o capital segurado.';
        }

        $messages = [
            900 => 'Campo obrigatório não preenchido',
            901 => 'Campo inválido',
            902 => 'Tamanho máximo excedido',
            910 => 'Número total de itens inválido ou vazio',
            911 => 'Número(s) de item inválido(s)',
            912 => 'Valor fora dos parâmetros aceites',
            913 => 'Valor inferior ao mínimo esperado',
            914 => 'Valor superior ao máximo esperado',
            915 => 'Valor duplicado',
            984 => 'O prémio calculado é inferior ao mínimo de 93,66 €/mês. Reduza as coberturas selecionadas ou aumente o capital segurado.',
        ];

        $message = $messages[$errorCode] ?? "Erro de validação (código: {$errorCode})";

        if ($field) {
            $fieldName = $fieldTranslations[$field] ?? $field;
            // For capital-specific errors, add a hint
            if ($field === 'capital') {
                return "{$message} - Campo: {$fieldName}. Verifique se o valor do capital é suportado pela seguradora.";
            }
            return "{$message} - Campo: {$fieldName}";
        }

        return $message;
    }

    /**
     * Detect a specific error type from the raw API response body.
     * Returns a string identifier used to provide targeted feedback on the frontend.
     */
    private function detectErrorType(string $responseBody): ?string
    {
        $data = json_decode($responseBody, true);
        if (!is_array($data)) {
            // Plain text response — check for known keywords
            if (stripos($responseBody, '93.66') !== false || stripos($responseBody, '93,66') !== false
                || stripos($responseBody, 'minimo') !== false || stripos($responseBody, 'mínimo') !== false) {
                return 'minimum_premium';
            }
            return null;
        }

        // Minimum premium: award field with error code 984
        if (isset($data['award'])) {
            $awardCodes = is_array($data['award']) ? $data['award'] : [$data['award']];
            if (in_array(984, array_map('intval', $awardCodes))) {
                return 'minimum_premium';
            }
        }

        // Capital validation error
        if (isset($data['capital'])) {
            return 'capital_invalid';
        }

        // Risk52 / Doenças Graves error
        if (isset($data['risk52Value']) || isset($data['risks 52'])) {
            return 'risk52_invalid';
        }

        return null;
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
     * Strip internal prefixes from exception messages to produce clean, user-facing text.
     */
    private function formatApiErrorMessage(string $message): string
    {
        $prefixes = [
            'API call failed: ',
            'Error calling VP API: API call failed: ',
            'Error calling VP API: ',
        ];
        foreach ($prefixes as $prefix) {
            if (str_starts_with($message, $prefix)) {
                return substr($message, strlen($prefix));
            }
        }

        // Generic connectivity error — surface a safe message
        if (str_contains($message, 'cURL') || str_contains($message, 'Connection') || str_contains($message, 'timed out')) {
            return 'Não foi possível contactar a seguradora. Verifique a sua ligação e tente novamente.';
        }

        return $message;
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
            $response = Http::asForm()
                ->timeout(15)
                ->retry(2, 500, throw: false)
                ->post($url, $credentials);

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

        // Build payload matching exactly the working format from Postman tests
        // Working payload uses NUMBERS for: capital, deadLine, parcel, paymentType, risks
        // Working payload does NOT include award field
        // Dates remain as ISO strings

        $filteredFormData = [];

        // Required fields - match working payload exactly
        if (isset($formData['numberOfInsurances'])) {
            $filteredFormData['numberOfInsurances'] = (int)$formData['numberOfInsurances'];
        }

        if (isset($formData['birthDay1Insurance']) && !empty($formData['birthDay1Insurance'])) {
            try {
                $date = new \DateTime($formData['birthDay1Insurance']);
                $filteredFormData['birthDay1Insurance'] = $date->format('Y-m-d\TH:i:s.000\Z');
            } catch (\Exception $e) {
                Log::warning("Invalid date format for birthDay1Insurance: " . $formData['birthDay1Insurance']);
            }
        }

        // birthDay2Insurance - only include if numberOfInsurances > 1 and not empty
        if (isset($formData['numberOfInsurances']) && $formData['numberOfInsurances'] > 1) {
            if (isset($formData['birthDay2Insurance']) && !empty($formData['birthDay2Insurance'])) {
                try {
                    $date = new \DateTime($formData['birthDay2Insurance']);
                    $filteredFormData['birthDay2Insurance'] = $date->format('Y-m-d\TH:i:s.000\Z');
                } catch (\Exception $e) {
                    Log::warning("Invalid date format for birthDay2Insurance: " . $formData['birthDay2Insurance']);
                }
            }
        }

        // Use NUMBERS (not strings) - matching working Postman payload
        // If capital < 120000, send 120000 to API (minimum required), but keep original in formData for storage
        if (isset($formData['capital'])) {
            $originalCapital = (int)$formData['capital'];
            $apiCapital = $originalCapital < 120000 ? 120000 : $originalCapital;
            $filteredFormData['capital'] = $apiCapital;
            // Keep original capital in formData for storage (will be saved correctly)
        }

        // Always set deadLine to 1 since API only provides for one year
        $filteredFormData['deadLine'] = 1;

        if (isset($formData['parcel'])) {
            $filteredFormData['parcel'] = (int)$formData['parcel'];
        }

        if (isset($formData['date']) && !empty($formData['date'])) {
            try {
                $date = new \DateTime($formData['date']);
                $filteredFormData['date'] = $date->format('Y-m-d\TH:i:s.000\Z');
            } catch (\Exception $e) {
                Log::warning("Invalid date format for date: " . $formData['date']);
            }
        }

        if (isset($formData['paymentType'])) {
            $filteredFormData['paymentType'] = (int)$formData['paymentType'];
        }

        // Risks - array of NUMBERS (not strings) - matching working Postman payload
        if (isset($formData['risks'])) {
            if (is_array($formData['risks'])) {
                $filteredFormData['risks'] = array_map('intval', $formData['risks']);
            } else {
                $filteredFormData['risks'] = [(int)$formData['risks']];
            }
        }

        // Add risk18value if risk 18 is in the risks array
        // Documentation: Required if Subsídio Diário por Hospitalização por Acidente (18) is selected
        // Value must be between 10 and 50 euros
        if (isset($filteredFormData['risks']) && in_array(18, $filteredFormData['risks'])) {
            if (isset($formData['risk18value'])) {
                $risk18value = (int)$formData['risk18value'];
                // Validate range: 10-50 euros
                if ($risk18value >= 10 && $risk18value <= 50) {
                    $filteredFormData['risk18value'] = $risk18value;
                } else {
                    Log::warning("VP: risk18value out of range (10-50): " . $risk18value);
                    // Still include it, let API validate
                    $filteredFormData['risk18value'] = $risk18value;
                }
            }
        }

        // Add risk52Value if risk 52 is in the risks array
        // Documentation: Required if Doenças Graves (52) is selected
        // API expects numeric codes: 1=10%, 2=25%, 3=50%, 4=75%, 5=100%, 6=Máx. (150.000,00€)
        if (isset($filteredFormData['risks']) && in_array(52, $filteredFormData['risks'])) {
            if (isset($formData['risk52Value']) && $formData['risk52Value'] !== null && $formData['risk52Value'] !== '') {
                // Convert to integer - should be a code between 1-6
                $risk52Code = (int)$formData['risk52Value'];

                // Validate code is in expected range (1-6)
                if ($risk52Code >= 1 && $risk52Code <= 6) {
                    $filteredFormData['risk52Value'] = $risk52Code;
                } else {
                    // Legacy support: if old percentage value was sent, try to convert it
                    // This handles backward compatibility if frontend hasn't been updated yet
                    $percentValue = $formData['risk52Value'];
                    if ($percentValue === 'max' || $percentValue === 'Máx. (150.000,00€)') {
                        $filteredFormData['risk52Value'] = 6; // Max option
                    } elseif (is_numeric($percentValue)) {
                        $percent = (int)$percentValue;
                        // Map percentage to code
                        if ($percent === 10) {
                            $filteredFormData['risk52Value'] = 1;
                        } elseif ($percent === 25) {
                            $filteredFormData['risk52Value'] = 2;
                        } elseif ($percent === 50) {
                            $filteredFormData['risk52Value'] = 3;
                        } elseif ($percent === 75) {
                            $filteredFormData['risk52Value'] = 4;
                        } elseif ($percent === 100) {
                            $filteredFormData['risk52Value'] = 5;
                        } else {
                            Log::warning("VP: Invalid risk52Value: " . $percentValue);
                            // Still send it, let API validate
                            $filteredFormData['risk52Value'] = $risk52Code;
                        }
                    } else {
                        Log::warning("VP: Invalid risk52Value format: " . $percentValue);
                        // Still send it, let API validate
                        $filteredFormData['risk52Value'] = $risk52Code;
                    }
                }
            }
        }

        // Determine version based on numberOfInsurances:
        // Version 71 for 1 person (numberOfInsurances = 1)
        // Version 72 for 2 people (numberOfInsurances = 2)
        $version = 71; // Default to 71
        if (isset($filteredFormData['numberOfInsurances']) && $filteredFormData['numberOfInsurances'] == 2) {
            $version = 72;
        }

        // DO NOT include award field - removed per user request
        $finalPayload = $filteredFormData;

        // Ensure deadLine is definitely an integer (numeric type in JSON)
        if (isset($finalPayload['deadLine'])) {
            $finalPayload['deadLine'] = (int)$finalPayload['deadLine'];
        }

        // Log the final payload to verify it matches working format
        Log::info("VP Filtered Data (Final Payload):", $finalPayload);
        $jsonPayload = json_encode($finalPayload, JSON_PRETTY_PRINT);
        Log::info("VP Payload JSON: " . $jsonPayload);

        // Verify deadLine is a number in JSON (not a string)
        if (isset($finalPayload['deadLine'])) {
            $deadLineInJson = json_encode($finalPayload['deadLine']);
            Log::info("VP deadLine JSON representation: " . $deadLineInJson . " (should be a number, not quoted)");
        }

        $url = "https://sims.realvidaseguros.pt/sims/fulllife/8/{$version}";
        Log::info("VP API URL: " . $url);

        try {
            $response = Http::withToken($token)
                ->asJson()
                ->post($url, $finalPayload);

            Log::info("VP API Response Status: " . $response->status());
            Log::info("VP API Response Body: " . $response->body());

            if ($response->successful()) {
                $data = $response->json();
                Log::info("VP API Success Data:", $data);
                return $data;
            }

            // Parse error response and detect specific error type for richer frontend feedback
            $responseBody = $response->body();
            $this->lastApiErrorType = $this->detectErrorType($responseBody);
            $errorMessage = $this->parseApiError($responseBody);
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
     * Using APG API (Real Vida Seguros Gateway Sims)
     * According to QuoteRequestV2Dto schema, required fields:
     * - birthday (date-time): Policy holder's birth date
     * - payment (enum): Payment frequency (65=Yearly, 77=Monthly, 83=Semester, 84=Quarterly)
     * - version (enum): Version type (29=Extra Profissional, 30=Profissional e Extra Profissional)
     * Optional fields:
     * - professionCode (int, nullable, 1-999): Code of the profession
     * - professionRisk (int): Risk of the profession
     * - quoteQuestions (array, nullable): Array of {questionNumber, answer}
     */
    private function getSimulationResultForPersonalAccidents($formData, $token)
    {
        Log::info("Personal Accidents FORMDATA:", $formData);

        // Transform data according to API requirements (QuoteRequestV2Dto structure)
        $payload = [];

        // Required: birthday (date-time format)
        if (isset($formData['birthday']) && !empty($formData['birthday'])) {
            try {
                $date = new \DateTime($formData['birthday']);
                $payload['birthday'] = $date->format('Y-m-d\TH:i:s.000\Z');
            } catch (\Exception $e) {
                Log::warning("Invalid date format for birthday: " . $formData['birthday']);
                throw new \Exception('Invalid birthday date format. Expected ISO 8601 date-time format.');
            }
        } else {
            throw new \Exception('birthday is required but was not provided');
        }

        // Required: payment (enum: 65=Yearly, 77=Monthly, 83=Semester, 84=Quarterly)
        if (isset($formData['payment'])) {
            $payment = (int) $formData['payment'];
            $validPayments = [65, 77, 83, 84];
            if (!in_array($payment, $validPayments)) {
                throw new \Exception('Invalid payment value. Must be one of: 65 (Yearly), 77 (Monthly), 83 (Semester), 84 (Quarterly)');
            }
            $payload['payment'] = $payment;
        } else {
            throw new \Exception('payment is required but was not provided');
        }

        // Required: version (enum: 29=Extra Profissional, 30=Profissional e Extra Profissional)
        if (isset($formData['version'])) {
            $version = (int) $formData['version'];
            $validVersions = [29, 30];
            if (!in_array($version, $validVersions)) {
                throw new \Exception('Invalid version value. Must be one of: 29 (Extra Profissional), 30 (Profissional e Extra Profissional)');
            }
            $payload['version'] = $version;
        } else {
            throw new \Exception('version is required but was not provided');
        }

        // Optional: professionCode (nullable, 1-999)
        if (isset($formData['professionCode'])) {
            $professionCode = (int) $formData['professionCode'];
            if ($professionCode >= 1 && $professionCode <= 999) {
                $payload['professionCode'] = $professionCode;
            } else {
                Log::warning("professionCode out of valid range (1-999): " . $professionCode);
            }
        }

        // Optional: professionRisk
        if (isset($formData['professionRisk'])) {
            $payload['professionRisk'] = (int) $formData['professionRisk'];
        }

        // Optional: quoteQuestions (array of QuoteQuestionDto)
        if (isset($formData['quoteQuestions']) && is_array($formData['quoteQuestions'])) {
            $payload['quoteQuestions'] = $formData['quoteQuestions'];
        } else {
            $payload['quoteQuestions'] = [];
        }

        Log::info("Personal Accidents Payload (QuoteRequestV2Dto):", $payload);

        $url = 'https://sims.realvidaseguros.pt/sims/apg/quote';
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
        // Projeccao (projection term in years, required)
        $prazoProjeccao = (int)($formData['projeccao'] ?? $prazoAnos); // Use projeccao if provided, otherwise fallback to prazoAnos

        // Euribor (required, double, nullable)
        $euribor = $formData['euribor'] ?? '0';

        // ActualizacaoCapitais (required, boolean)
        $actualizacaoCapitais = isset($formData['capitalAtualizado']) && $formData['capitalAtualizado'] ? 'true' : 'false';

        // ITP60 (required, boolean) - check if "Invalidez Total e Permanente 60%" is in risks array
        $itp60 = 'false';
        if (isset($formData['risks']) && is_array($formData['risks'])) {
            $itp60 = in_array('Invalidez Total e Permanente 60%', $formData['risks']) ? 'true' : 'false';
        }

        // DoencasGraves (required, boolean) - check if "Doenças Graves" is in risks array
        $doencasGraves = 'false';
        if (isset($formData['risks']) && is_array($formData['risks'])) {
            $doencasGraves = in_array('Doenças Graves', $formData['risks']) ? 'true' : 'false';
        }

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
                <DoencasGraves>' . htmlspecialchars($doencasGraves, ENT_XML1, 'UTF-8') . '</DoencasGraves>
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
        $defaultEuribor = \App\Models\GeneralSetting::getValue('vh_default_euribor', '2.217');
        $props = [
            'title' => 'Simular VH',
            'type' => 'vh',
            'paymentSplittings' => PaymentSplitting::all(),
            'coverages' => $coverages,
            'defaultEuribor' => $defaultEuribor,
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

        // Validate NIF if provided
        $nifError = $this->validateNIF(
            $request->input('policyHolderNIF'),
            $request->boolean('policyHolderNIFIsForeign'),
            true // NIF is optional
        );
        if ($nifError) {
            return response()->json([
                'success' => false,
                'error' => $nifError,
            ], 400);
        }

        try {
            $token = $this->getRVToken('vp');
            $result = $this->getSimulationResultForVP($request->all(), $token);

            // Save simulation
            $simulation = $this->saveSimulation('vp', $request->all(), $result, false);

            return response()->json([
                'success' => true,
                'data' => $result,
                'simulation_id' => $simulation ? $simulation->id : null,
            ], 200);
        } catch (\Exception $e) {
            Log::error("VP Simulation Error: " . $e->getMessage());
            $errorMessage = $this->formatApiErrorMessage($e->getMessage());
            return response()->json([
                'success' => false,
                'error' => $errorMessage,
                'error_type' => $this->lastApiErrorType,
            ], 422);
        }
    }

    public function simulateHealth(Request $request)
    {
        Log::info("Health Simulation Request:", $request->all());

        // Validate NIF if provided
        $nifError = $this->validateNIF(
            $request->input('policyHolderNIF'),
            $request->boolean('policyHolderNIFIsForeign'),
            true // NIF is optional
        );
        if ($nifError) {
            return response()->json([
                'success' => false,
                'error' => $nifError,
            ], 400);
        }

        try {
            $token = $this->getRVToken('health');
            $result = $this->getSimulationResultForHealth($request->all(), $token);

            // Save simulation
            $simulation = $this->saveSimulation('health', $request->all(), $result, false);

            $response = is_array($result) ? $result : ['data' => $result];
            $response['simulation_id'] = $simulation ? $simulation->id : null;

            return response()->json($response, 200);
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

        // Validate NIF if provided
        $nifError = $this->validateNIF(
            $request->input('policyHolderNIF'),
            $request->boolean('policyHolderNIFIsForeign'),
            true // NIF is optional
        );
        if ($nifError) {
            return response()->json([
                'success' => false,
                'error' => $nifError,
            ], 400);
        }

        try {
            $result = $this->getSimulationResultForVH($request->all());

            // Check if the API returned sucesso: false
            if (isset($result['sucesso']) && $result['sucesso'] === false) {
                $errorMessage = $result['descErro'] ?? 'Erro na simulação';
                // Clean up HTML tags from error message
                $errorMessage = strip_tags($errorMessage);
                $errorMessage = str_replace(['<br />', '<br>'], ' ', $errorMessage);
                $errorMessage = trim($errorMessage);

                return response()->json([
                    'success' => false,
                    'error' => $errorMessage,
                ], 400);
            }

            // Save simulation
            $simulation = $this->saveSimulation('vh', $request->all(), $result, false);

            return response()->json([
                'success' => true,
                'data' => $result,
                'simulation_id' => $simulation ? $simulation->id : null,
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
        $cacheKey = 'rv_personal_accidents_professions';

        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return response()->json([
                'success' => true,
                'data' => $cached,
            ], 200);
        }

        try {
            $token = $this->getRVToken('personal-accidents');

            if (empty($token)) {
                Log::error("Personal Accidents Professions: Token is empty");
                return response()->json([
                    'success' => false,
                    'error' => 'Failed to retrieve authentication token.',
                ], 401);
            }

            // Use APG API endpoint
            $baseUrl = 'https://sims.realvidaseguros.pt';
            $url = "{$baseUrl}/sims/apg/profession";

            Log::info("Personal Accidents Professions Request", [
                'url' => $url,
                'token_present' => !empty($token),
                'token_length' => strlen($token)
            ]);

            $response = Http::withToken($token)
                ->timeout(15)
                ->retry(2, 500, throw: false)
                ->get($url);

            Log::info("Personal Accidents Professions Response", [
                'url' => $url,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            if ($response->successful()) {
                $data = $response->json();

                // API ocasionalmente devolve 200 com array vazio — nunca é resposta legítima.
                // Não cacheamos para a próxima tentativa poder recuperar.
                if (!is_array($data) || count($data) === 0) {
                    Log::warning("Personal Accidents Professions: API returned empty/invalid payload", [
                        'url' => $url,
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]);
                    return response()->json([
                        'success' => false,
                        'error' => 'A lista de profissões está temporariamente indisponível. Tente novamente dentro de instantes.',
                    ], 503);
                }

                Cache::put($cacheKey, $data, now()->addHour());
                Log::info("Personal Accidents Professions Success", ['count' => count($data)]);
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

            $url = "https://sims.realvidaseguros.pt/sims/apg/question/{$professionId}";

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

            // Save simulation
            $simulation = $this->saveSimulation('personal-accidents', $request->all(), $result, false);

            return response()->json([
                'success' => true,
                'data' => $result,
                'simulation_id' => $simulation ? $simulation->id : null,
            ], 200);
        } catch (\Exception $e) {
            Log::error("Personal Accidents Simulation Error: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Save simulation to database or session (if mock mode)
     */
    private function saveSimulation($simulationType, $formData, $apiResponse, $isPublic = false, $email = null, $phone = null, $marketingConsent = false)
    {
        try {
            if ($email !== null && $email !== '') {
                $email = Str::lower($email);
            }
            // Extract summary data from API response
            $premiumTotal = null;
            $premiumFractioned = null;
            $capital = $formData['capital'] ?? $formData['capitalEmDivida'] ?? null;
            $deadline = $formData['deadLine'] ?? $formData['prazo'] ?? null;

            if (is_array($apiResponse)) {
                $premiumTotal = $apiResponse['premioTotalAnual'] ?? $apiResponse['premiumTotal'] ?? null;
                $premiumFractioned = $apiResponse['premioTotalFracionado'] ?? $apiResponse['premiumTotalFracionado'] ?? $apiResponse['premiumFractioned'] ?? null;
            }

            // Check if mock mode is enabled
            if (MockModeService::isMockModeEnabled()) {
                // Store in session instead of database
                $mockSimulation = [
                    'simulation_type' => $simulationType,
                    'is_public' => $isPublic,
                    'email' => $email,
                    'phone' => $phone,
                    'user_id' => Auth::check() ? Auth::id() : null,
                    'form_data' => $formData,
                    'api_response' => $apiResponse,
                    'premium_total' => $premiumTotal,
                    'premium_fractioned' => $premiumFractioned,
                    'capital' => $capital,
                    'deadline' => $deadline,
                ];

                $mockId = MockModeService::storeMockSimulation($mockSimulation);

                // Return mock simulation object-like structure
                return (object)[
                    'id' => $mockId,
                    'simulation_type' => $simulationType,
                    'is_public' => $isPublic,
                    'is_mock' => true,
                ];
            }

            // Fail-safe: Ensure we're NOT in mock mode before database operations
            MockModeService::ensureNotMockMode();

            $simulation = Simulation::create([
                'simulation_type' => $simulationType,
                'is_public' => $isPublic,
                'email' => $email,
                'phone' => $phone,
                'user_id' => Auth::check() ? Auth::id() : null,
                'form_data' => $formData,
                'api_response' => $apiResponse,
                'premium_total' => $premiumTotal,
                'premium_fractioned' => $premiumFractioned,
                'capital' => $capital,
                'deadline' => $deadline,
            ]);

            // Only the public simulators show the marketing checkbox — the
            // staff-facing ones capture no consent to record.
            if ($isPublic) {
                MarketingConsent::record(
                    MarketingConsent::SOURCE_SIMULATOR,
                    $email,
                    (bool) $marketingConsent,
                    $simulation,
                );
            }

            // Send email notification if this is a public simulation with contact info
            if ($isPublic && ($email || $phone)) {
                try {
                    \App\Services\EmailNotificationService::send('new_lead_created', [
                        'simulation_type' => $simulationType,
                        'email' => $email,
                        'phone' => $phone,
                        'premium_total' => $premiumTotal,
                        'capital' => $capital,
                    ], $simulation);
                } catch (\Exception $e) {
                    Log::warning('Failed to send new lead notification: ' . $e->getMessage());
                }
            }

            return $simulation;
        } catch (\Exception $e) {
            Log::error("Error saving simulation: " . $e->getMessage());
            // Don't throw - simulation should still work even if saving fails
            return null;
        }
    }

    // Public route methods
    public function vpPublic()
    {
        $coverages = config('lf.vp_coverages');
        $props = [
            'title' => 'Simular VP',
            'type' => 'vp',
            'isPublic' => true,
            'paymentSplittings' => PaymentSplitting::all(),
            'coverages' => $coverages,
            'paymentOptions' => PaymentOption::all()
        ];

        return Inertia::render('Simulate/Index', $props);
    }

    public function vhPublic()
    {
        $coverages = config('lf.vh_coverages');
        $defaultEuribor = \App\Models\GeneralSetting::getValue('vh_default_euribor', '2.217');
        $props = [
            'title' => 'Simular VH',
            'type' => 'vh',
            'isPublic' => true,
            'paymentSplittings' => PaymentSplitting::all(),
            'coverages' => $coverages,
            'defaultEuribor' => $defaultEuribor,
        ];

        return Inertia::render('Simulate/Index', $props);
    }

    public function healthPublic()
    {
        $props = [
            'title' => 'Simular health',
            'type' => 'health',
            'isPublic' => true,
            'familyRelationships' => FamilyRelationship::all()
        ];

        return Inertia::render('Simulate/Index', $props);
    }

    public function healthRVS()
    {
        $props = [
            'title' => 'Simular health',
            'type' => 'health-rvs',
            'familyRelationships' => FamilyRelationship::all()
        ];

        return Inertia::render('Simulate/Index', $props);
    }

    public function healthPublicRVS()
    {
        $props = [
            'title' => 'Simular health',
            'type' => 'health-rvs',
            'isPublic' => true,
            'familyRelationships' => FamilyRelationship::all()
        ];

        return Inertia::render('Simulate/Index', $props);
    }

    public function personalAccidentsPublic()
    {
        $props = [
            'title' => 'Simular Acidentes Pessoais',
            'type' => 'personal-accidents',
            'isPublic' => true,
        ];

        return Inertia::render('Simulate/Index', $props);
    }

    // Public POST endpoints
    public function simulateVPPublic(Request $request)
    {
        Log::info("VP Public Simulation Request:", $request->all());

        // Validate NIF if provided
        $nifError = $this->validateNIF(
            $request->input('policyHolderNIF'),
            $request->boolean('policyHolderNIFIsForeign'),
            true // NIF is optional
        );
        if ($nifError) {
            return response()->json([
                'success' => false,
                'error' => $nifError,
            ], 400);
        }

        try {
            $token = $this->getRVToken('vp');
            $result = $this->getSimulationResultForVP($request->all(), $token);

            // Save simulation
            $simulation = $this->saveSimulation(
                'vp',
                $request->all(),
                $result,
                true,
                $request->input('email'),
                $request->input('phone'),
                $request->boolean('marketing_consent')
            );

            return response()->json([
                'success' => true,
                'data' => $result,
                'simulation_token' => $simulation ? $simulation->public_token : null,
                'simulation_id' => $simulation ? $simulation->id : null,
            ], 200);
        } catch (\Exception $e) {
            Log::error("VP Public Simulation Error: " . $e->getMessage());
            $errorMessage = $this->formatApiErrorMessage($e->getMessage());
            return response()->json([
                'success' => false,
                'error' => $errorMessage,
                'error_type' => $this->lastApiErrorType,
            ], 422);
        }
    }

    public function simulateVHPublic(Request $request)
    {
        Log::info("VH Public Simulation Request:", $request->all());

        // Validate NIF if provided
        $nifError = $this->validateNIF(
            $request->input('policyHolderNIF'),
            $request->boolean('policyHolderNIFIsForeign'),
            true // NIF is optional
        );
        if ($nifError) {
            return response()->json([
                'success' => false,
                'error' => $nifError,
            ], 400);
        }

        try {
            $result = $this->getSimulationResultForVH($request->all());

            // Check if the API returned sucesso: false
            if (isset($result['sucesso']) && $result['sucesso'] === false) {
                $errorMessage = $result['descErro'] ?? 'Erro na simulação';
                // Clean up HTML tags from error message
                $errorMessage = strip_tags($errorMessage);
                $errorMessage = str_replace(['<br />', '<br>'], ' ', $errorMessage);
                $errorMessage = trim($errorMessage);

                return response()->json([
                    'success' => false,
                    'error' => $errorMessage,
                ], 400);
            }

            // Save simulation
            $simulation = $this->saveSimulation(
                'vh',
                $request->all(),
                $result,
                true,
                $request->input('email'),
                $request->input('phone'),
                $request->boolean('marketing_consent')
            );

            return response()->json([
                'success' => true,
                'data' => $result,
                'simulation_token' => $simulation ? $simulation->public_token : null,
                'simulation_id' => $simulation ? $simulation->id : null,
            ], 200);
        } catch (\Exception $e) {
            Log::error("VH Public Simulation Error: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function simulateHealthPublic(Request $request)
    {
        Log::info("Health Public Simulation Request:", $request->all());

        // Validate NIF if provided
        $nifError = $this->validateNIF(
            $request->input('policyHolderNIF'),
            $request->boolean('policyHolderNIFIsForeign'),
            true // NIF is optional
        );
        if ($nifError) {
            return response()->json([
                'success' => false,
                'error' => $nifError,
            ], 400);
        }

        try {
            $token = $this->getRVToken('health');
            $result = $this->getSimulationResultForHealth($request->all(), $token);

            // Save simulation
            $simulation = $this->saveSimulation(
                'health',
                $request->all(),
                $result,
                true,
                $request->input('email'),
                $request->input('phone'),
                $request->boolean('marketing_consent')
            );

            return response()->json([
                'success' => true,
                'data' => $result,
                'simulation_token' => $simulation ? $simulation->public_token : null,
                'simulation_id' => $simulation ? $simulation->id : null,
            ], 200);
        } catch (\Exception $e) {
            Log::error("Health Public Simulation Error: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function simulateHealthRVS(Request $request)
    {
        Log::info("Health RVS Simulation Request:", $request->all());

        // Validate NIF if provided
        $nifError = $this->validateNIF(
            $request->input('policyHolderNIF'),
            $request->boolean('policyHolderNIFIsForeign'),
            true // NIF is optional
        );
        if ($nifError) {
            return response()->json([
                'success' => false,
                'error' => $nifError,
            ], 400);
        }

        try {
            $token = $this->getRVToken('health');
            $result = $this->getSimulationResultForHealth($request->all(), $token);

            // Save simulation
            $simulation = $this->saveSimulation('health', $request->all(), $result, false);

            $response = is_array($result) ? $result : ['data' => $result];
            $response['simulation_id'] = $simulation ? $simulation->id : null;

            return response()->json($response, 200);
        } catch (\Exception $e) {
            Log::error("Health RVS Simulation Error: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function simulateHealthPublicRVS(Request $request)
    {
        Log::info("Health Public RVS Simulation Request:", $request->all());

        // Validate NIF if provided
        $nifError = $this->validateNIF(
            $request->input('policyHolderNIF'),
            $request->boolean('policyHolderNIFIsForeign'),
            true // NIF is optional
        );
        if ($nifError) {
            return response()->json([
                'success' => false,
                'error' => $nifError,
            ], 400);
        }

        try {
            $token = $this->getRVToken('health');
            $result = $this->getSimulationResultForHealth($request->all(), $token);

            // Save simulation
            $simulation = $this->saveSimulation(
                'health',
                $request->all(),
                $result,
                true,
                $request->input('email'),
                $request->input('phone'),
                $request->boolean('marketing_consent')
            );

            return response()->json([
                'success' => true,
                'data' => $result,
                'simulation_token' => $simulation ? $simulation->public_token : null,
                'simulation_id' => $simulation ? $simulation->id : null,
            ], 200);
        } catch (\Exception $e) {
            Log::error("Health Public RVS Simulation Error: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function simulatePersonalAccidentsPublic(Request $request)
    {
        Log::info("Personal Accidents Public Simulation Request:", $request->all());

        try {
            $token = $this->getRVToken('personal-accidents');
            $result = $this->getSimulationResultForPersonalAccidents($request->all(), $token);

            // Save simulation
            $simulation = $this->saveSimulation(
                'personal-accidents',
                $request->all(),
                $result,
                true,
                $request->input('email'),
                $request->input('phone'),
                $request->boolean('marketing_consent')
            );

            return response()->json([
                'success' => true,
                'data' => $result,
                'simulation_token' => $simulation ? $simulation->public_token : null,
                'simulation_id' => $simulation ? $simulation->id : null,
            ], 200);
        } catch (\Exception $e) {
            Log::error("Personal Accidents Public Simulation Error: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // Public view methods
    public function publicSimulations(Request $request)
    {
        if ($request->isMethod('post')) {
            $email = $request->input('email');
            $phone = $request->input('phone');

            if (empty($email) && empty($phone)) {
                return response()->json([
                    'success' => false,
                    'error' => 'Por favor, forneça pelo menos um email ou telefone.',
                ], 400);
            }

            $query = Simulation::where('is_public', true);

            if (!empty($email)) {
                $email = Str::lower($email);
                $query->where('email', $email);
            }

            if (!empty($phone)) {
                $query->where('phone', $phone);
            }

            $simulations = $query->orderBy('created_at', 'desc')->get();

            return response()->json([
                'success' => true,
                'simulations' => $simulations,
            ]);
        }

        return Inertia::render('Simulations/PublicIndex');
    }

    public function viewPublicSimulation($token)
    {
        $simulation = Simulation::where('public_token', $token)
            ->where('is_public', true)
            ->firstOrFail();

        return Inertia::render('Simulations/PublicView', [
            'simulation' => $simulation,
        ]);
    }

    // Authenticated simulations methods
    public function indexSimulations(Request $request)
    {
        $tab = $request->get('tab', 'my'); // 'my' or 'public'
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();

        // Roles that can see ALL public simulations (unassigned and assigned)
        $directorRoles = ['CEO', 'MarketingDirector', 'OperationsDirector'];
        $canSeeAllPublic = in_array($userRole, $directorRoles);

        if ($tab === 'public') {
            // Public simulations: is_public = true and no user_id
            $query = Simulation::where('is_public', true)
                ->whereNull('user_id')
                ->with('assignedTo');

            if (!$canSeeAllPublic) {
                // Non-directors only see simulations assigned to them
                $query->where('assigned_id', $user->id);
            }

            $simulations = $query->orderBy('created_at', 'desc')->paginate(20);
        } else {
            // My simulations: linked to authenticated user
            $simulations = Simulation::where('user_id', Auth::id())
                ->orderBy('created_at', 'desc')
                ->paginate(20);
        }

        // Get users for assignment dropdown (only for directors)
        $users = [];
        if ($canSeeAllPublic && $tab === 'public') {
            $users = \App\Models\User::select('id', 'name')
                ->whereHas('roles')
                ->orderBy('name')
                ->get();
        }

        return Inertia::render('Simulations/Index', [
            'simulations' => $simulations,
            'activeTab' => $tab,
            'canAssign' => $canSeeAllPublic,
            'users' => $users,
        ]);
    }

    /**
     * Assign a public simulation to a user.
     * Only CEO, MarketingDirector, and OperationsDirector can assign.
     */
    public function assignSimulation(Request $request, $id)
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();

        // Check permission
        $directorRoles = ['CEO', 'MarketingDirector', 'OperationsDirector'];
        if (!in_array($userRole, $directorRoles)) {
            abort(403, 'Não tem permissão para atribuir simulações.');
        }

        $validated = $request->validate([
            'assigned_id' => 'nullable|exists:users,id',
        ]);

        $simulation = Simulation::where('is_public', true)
            ->whereNull('user_id')
            ->findOrFail($id);

        $simulation->update([
            'assigned_id' => $validated['assigned_id'],
        ]);

        return back()->with('success', $validated['assigned_id']
            ? 'Simulação atribuída com sucesso.'
            : 'Atribuição removida com sucesso.');
    }

    public function viewSimulation($id)
    {
        // Allow viewing if:
        // 1. User owns the simulation (user_id matches)
        // 2. OR it's a public simulation (is_public = true and user_id is null)
        $simulation = Simulation::where('id', $id)
            ->where(function ($query) {
                $query->where('user_id', Auth::id())
                    ->orWhere(function ($q) {
                        $q->where('is_public', true)
                          ->whereNull('user_id');
                    });
            })
            ->firstOrFail();

        return Inertia::render('Simulations/View', [
            'simulation' => $simulation,
        ]);
    }

    /**
     * Update contact preference for a simulation
     * Can be called by anyone (public or authenticated)
     */
    public function updateContactPreference(Request $request, $id)
    {
        $request->validate([
            'wants_contact' => 'required|boolean',
        ]);

        $simulation = Simulation::findOrFail($id);
        $oldWantsContact = $simulation->wants_contact;
        $simulation->wants_contact = $request->wants_contact;
        $simulation->save();

        // Send email notification if wants_contact changed to true
        if (!$oldWantsContact && $simulation->wants_contact) {
            try {
                \App\Services\EmailNotificationService::send('lead_wants_contact', [
                    'simulation_type' => $simulation->simulation_type,
                    'email' => $simulation->email,
                    'phone' => $simulation->phone,
                    'premium_total' => $simulation->premium_total,
                    'capital' => $simulation->capital,
                ], $simulation);
            } catch (\Exception $e) {
                Log::warning('Failed to send lead wants contact notification: ' . $e->getMessage());
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Preferência de contacto atualizada com sucesso',
        ]);
    }
}
