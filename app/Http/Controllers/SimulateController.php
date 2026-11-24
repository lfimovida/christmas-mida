<?php

namespace App\Http\Controllers;

use App\Models\FamilyRelationship;
use App\Models\GeneralSetting;
use App\Models\Lead;
use App\Models\MarketingConsent;
use App\Models\PaymentOption;
use App\Models\PaymentSplitting;
use App\Models\Simulation;
use Inertia\Inertia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use App\Exceptions\InsurerHttpException;
use App\Exceptions\InsurerRejectedSimulationException;
use App\Exceptions\InsurerNotConfiguredException;
use App\Exceptions\InsurerUnavailableException;
use App\Services\CreditSimulatorSettings;
use App\Services\Insurance\HealthPlanPremium;
use App\Services\Insurance\PersonalAccidentsPremium;
use App\Services\Insurance\RealVidaCredentials;
use App\Services\Insurance\ProductLimits;
use App\Services\LeadCaptureService;
use App\Services\MockModeService;
use App\Services\Rvs\RvsOutageAlerter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SimulateController extends Controller
{
    /**
     * LF-1153 — what the visitor reads when the failure is ours or the
     * insurer's infrastructure (token, timeout, 5xx), never the exception
     * text: `$e->getMessage()` used to go out in clear in a 500.
     */
    private const INSURER_UNAVAILABLE_MESSAGE = 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.';

    /**
     * LF-100806 — as consultas anónimas do simulador de Acidentes Pessoais
     * (profissões, perguntas por profissão) chamam a Real Vida, que limita o IP
     * do nosso servidor (e aí param também os simuladores dos consultores). O
     * throttle simulator-lookups é por IP (60/min); muitos IPs juntos não
     * tinham teto. Só contam os pedidos ANÓNIMOS que falham a cache, i.e. os
     * que vão mesmo sair: cada IP tem um orçamento por hora (uma cotação
     * precisa de 1-3), e todos juntos um teto global. Quem tem sessão não conta.
     */
    // Revisão t3y a2 (#1131): o teto global é UM só para todo o trabalho anónimo
    // na Real Vida (consultas e simulações), o PUBLIC_INSURER_CALLS_KEY do #1127;
    // dois tetos independentes somavam-se contra o mesmo limite de IP.
    public const PUBLIC_LOOKUP_MISSES_KEY = self::PUBLIC_INSURER_CALLS_KEY;

    public const PUBLIC_LOOKUP_MISSES_PER_IP_PER_HOUR = 20;

    public const PUBLIC_LOOKUP_MISSES_IP_KEY = 'public-ap-lookups-ip|';

    /** LF-100806 — as perguntas de uma profissão, em cache como a lista de profissões. */
    private const PA_QUESTIONS_CACHE_PREFIX = 'rv_personal_accidents_questions:';

    /** Teto global / limite por IP dos simuladores públicos (não é falha da seguradora). */
    private const PUBLIC_SIMULATOR_BUSY_MESSAGE = 'Simulador temporariamente indisponível, tente mais tarde ou peça contacto';

    /**
     * LF-100805 — os quatro simuladores públicos de seguros são anónimos, sem
     * CSRF, e cada pedido válido chama a Real Vida (que limita o IP do nosso
     * servidor) e põe uma lead no Centro de Leads. O throttle public-forms é
     * por IP (20/min); muitos IPs juntos não tinham teto. Este é o teto
     * global, só dos simuladores PÚBLICOS: os internos (com sessão) não contam
     * nem são travados.
     */
    public const PUBLIC_INSURER_CALLS_PER_HOUR = 120;

    public const PUBLIC_INSURER_CALLS_KEY = 'public-insurance-sim-global';

    /**
     * Revisões t40/t42 do #1127: sem isto um só IP (20/min no public-forms)
     * gastava o teto global em ~6 min e bloqueava as simulações públicas de
     * toda a gente durante até 1 h. Cada IP tem o seu orçamento por hora,
     * bem abaixo do global; o global fica para muitos IPs juntos.
     */
    public const PUBLIC_INSURER_CALLS_PER_IP_PER_HOUR = 10;

    public const PUBLIC_INSURER_CALLS_IP_KEY = 'public-insurance-sim-ip|';

    /** O campo-armadilha, como no simulador de crédito (M-7). */
    private const HONEYPOT_FIELD = 'website';

    /** family_relationships.rv_code for «Cônjuge» (the API's grauParentesco). */
    private const RV_RELATIONSHIP_SPOUSE = 2;

    /** Health simulator: youngest spouse the form accepts (mirrors SimulatorHealth.jsx). */
    private const HEALTH_SPOUSE_MIN_AGE = 16;

    /**
     * Simulator fields that may be written to the log by value.
     *
     * Everything else a simulator submits — name, NIF, date of birth,
     * profession and the health questionnaire — is the data subject's personal
     * data, and the health answers are special-category data under Art. 9 RGPD.
     * laravel.log has its own retention, its own backups and its own readers,
     * and nothing in it is reachable by the RGPD purge routine, so the request
     * body must never be logged. The fields below are quote parameters that
     * describe the product asked for rather than the person asking: they carry
     * the diagnostic value without carrying the data subject.
     */
    /**
     * LF-100649 — campos que cada simulador público envia e que a simulação
     * guarda (form_data). O resto do corpo do pedido, anónimo e sem limite de
     * tamanho, não é persistido.
     */
    private const PUBLIC_FORM_DATA_COMMON = [
        'policyHolderNIF', 'policyHolderNIFIsForeign', 'email', 'phone',
        'marketing_consent', 'consultor',
    ];

    private const PUBLIC_FORM_DATA_FIELDS = [
        'vp' => [
            'numberOfInsurances', 'name1', 'birthDay1Insurance', 'birthDay2Insurance',
            'name2', 'capital', 'deadLine', 'parcel', 'date', 'paymentType',
            'risks', 'risk18value', 'risk52Value',
        ],
        'vh' => [
            'numPessoas', 'capitalEmDivida', 'prazo', 'projeccao', 'dataInicio',
            'spread', 'euribor', 'capitalAtualizado', 'parcel', 'nome1',
            'dataNascimento1', 'nome2', 'dataNascimento2', 'risks',
        ],
        'health' => ['policyHolderAge', 'amount', 'houseHolders'],
        'personal-accidents' => [
            'birthday', 'payment', 'version', 'professionCode', 'professionRisk',
            'quoteQuestions',
        ],
    ];

    private const LOGGABLE_SIMULATION_FIELDS = [
        'amount',
        'capital',
        'deadLine',
        'numberOfInsurances',
        'parcel',
        'paymentType',
        'planId',
        'productId',
        'risk18value',
        'risk52Value',
        'risks',
        'valorPretendido',
        'version',
    ];

    /**
     * Describe a simulation payload for the log without carrying the data
     * subject: the field names present, plus the values of the allowlist above.
     *
     * Keys are logged because "which fields did the browser actually send"
     * answers most integration questions on its own; values are not, unless the
     * field is on the allowlist and holds a scalar (or a flat list of scalars,
     * as `risks` does).
     */
    private function simulationLogContext(array $data, array $extra = []): array
    {
        $keys = array_map('strval', array_keys($data));
        sort($keys);

        $values = [];
        foreach (self::LOGGABLE_SIMULATION_FIELDS as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            $value = $data[$field];

            if ($value === null || is_scalar($value)) {
                $values[$field] = $value;
            } elseif (is_array($value) && $value === array_filter($value, 'is_scalar')) {
                $values[$field] = $value;
            }
        }

        return array_merge([
            'fields'      => $keys,
            'field_count' => count($keys),
            'values'      => $values,
        ], $extra);
    }

    /**
     * Describe an insurer API response without dumping its body: a quote
     * response echoes back the insured person's details, so only the status,
     * the outcome and the response's top-level shape are logged. When a call
     * fails the caller still logs the parsed error message, which is the part
     * with the diagnostic value.
     */
    private function apiResponseLogContext($response, $data = null): array
    {
        $context = [
            'status' => $response->status(),
            'ok'     => $response->successful(),
        ];

        if (is_array($data)) {
            $keys = array_map('strval', array_keys($data));
            sort($keys);
            $context['response_fields'] = $keys;
        }

        return $context;
    }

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
    private function validateNIF(mixed $nif, bool $isForeign = false, bool $isOptional = true): ?string
    {
        // LF-1136 (revisão 05/09) — o pedido vem de um formulário público: o
        // valor pode ser null, só espaços, um array (`policyHolderNIF[]=…`) ou
        // "0". Só espaços conta como «não preenchido»; um array nunca é um
        // NIF (antes rebentava com TypeError → 500 fora do try); e "0" já não
        // passa por vazio (era o que `empty("0")` fazia — ficava guardado
        // um NIF "0").
        if ($nif !== null && !is_scalar($nif)) {
            return $isForeign
                ? 'O NIF estrangeiro deve conter apenas letras e números.'
                : 'O NIF deve ter exatamente 9 dígitos.';
        }

        $nif = trim((string) $nif);

        if ($nif === '') {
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
        // Keys are compared case-insensitively: the APG (Acidentes Pessoais)
        // API names the field `Birthday`, the fulllife one `birthDay` (LF-1153).
        $fieldTranslations = [
            'award'              => 'Prémio',
            'birthday'           => 'Data de Nascimento',
            'birthday1insurance' => 'Data de Nascimento (1.º titular)',
            'birthday2insurance' => 'Data de Nascimento (2.º titular)',
            'capital'            => 'Capital',
            'deadline'           => 'Prazo',
            'date'               => 'Data',
            'payment'            => 'Tipo de Pagamento',
            'paymenttype'        => 'Tipo de Pagamento',
            'professioncode'     => 'Profissão',
            'risks'              => 'Coberturas',
            'risks 52'           => 'Doenças Graves',
            'risk52value'        => 'Doenças Graves',
            'version'            => 'Versão',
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

        $fieldName = $field ? ($fieldTranslations[strtolower((string) $field)] ?? (string) $field) : null;

        // An unmapped code (the APG's 1002 on Birthday, for one) used to come
        // out as «Erro de validação (código: 1002) - Campo: Birthday». The
        // visitor gets a sentence; the code stays in the log (LF-1153).
        if (! isset($messages[$errorCode])) {
            return $fieldName
                ? "A seguradora não aceitou o campo «{$fieldName}». Verifique o valor e tente novamente."
                : 'A seguradora não aceitou os dados introduzidos. Verifique-os e tente novamente.';
        }

        $message = $messages[$errorCode];

        if ($fieldName) {
            // For capital-specific errors, add a hint
            if (strtolower((string) $field) === 'capital') {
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
            // ASP.NET ProblemDetails keeps the field errors under `errors` and
            // metadata (`status`, `title`, `traceId`) at the top level — the
            // loop below would otherwise read `status: 400` as an error code
            // on a field called «status» (LF-1153).
            if (isset($data['errors']) && is_array($data['errors']) && $data['errors'] !== []) {
                $data = $data['errors'];
            }

            // Real Vida's ErrorDto ({code, message, requestId}, ApiSimsApg.json):
            // `code` is the error, not a field.
            if (isset($data['code']) && ! is_array($data['code']) && is_numeric($data['code']) && (int) $data['code'] > 0) {
                return $this->getErrorMessage((int) $data['code']);
            }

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

            // Field errors without codes (ASP.NET ProblemDetails puts them
            // under `errors`): name the fields, never echo the texts — they
            // are English and technical (LF-1153).
            $fields = isset($data['errors']) && is_array($data['errors']) ? array_keys($data['errors']) : [];
            if ($fields === []) {
                $fields = array_keys(array_filter($data, fn ($value, $key) => is_array($value) && ! is_int($key), ARRAY_FILTER_USE_BOTH));
            }
            if ($fields !== []) {
                return $this->getErrorMessage(null, (string) $fields[0]);
            }
        }

        // Nothing we can interpret (plain text, HTML, an empty body): a
        // generic sentence — the raw body goes to the log, not the browser.
        return $this->getErrorMessage(null);
    }

    /**
     * LF-1153 — turn the insurer's 4xx into the exception the `catch` blocks
     * answer with a 422: pt-PT sentence for the visitor, raw body for the log.
     */
    private function insurerRejection(\Illuminate\Http\Client\Response $response): InsurerRejectedSimulationException
    {
        $body = $response->body();

        return new InsurerRejectedSimulationException(
            $this->parseApiError($body),
            Str::limit($body, 500),
            $this->detectErrorType($body),
            $response->status(),
        );
    }

    /**
     * Estados HTTP que são avaria DELES: 5xx, e o 401 a meio do voo (o token
     * expirou entre a autenticação e a cotação — sessão deles, não bug nosso).
     * Um 401 na AUTENTICAÇÃO é outra coisa: são as nossas credenciais, e essa
     * é reportada (senão o simulador ficava em baixo indefinidamente com a
     * cara do fornecedor).
     */
    private function isInsurerOutage(?int $status): bool
    {
        return $status !== null && ($status >= 500 || $status === 401);
    }

    /**
     * LOW-3 (revisão #337) — a seguradora respondeu 5xx, ou não respondeu de
     * todo. O visitante leva o mesmo 503 de qualquer outra falha, mas isto NÃO
     * vai para o GlitchTip: uma avaria da Real Vida não é um bug nosso, e um
     * evento por cada simulação falhada enterrava os bugs a sério durante as
     * duas indisponibilidades dos últimos três dias. Fica no log; o alarme
     * dedicado é o LF-100261.
     */
    private function insurerUnavailable(string $api, ?int $status, ?string $body = null, ?\Throwable $previous = null): InsurerUnavailableException
    {
        $detail = $status !== null ? "HTTP {$status}" : 'sem resposta';
        if ($body !== null && $body !== '') {
            $detail .= ': ' . Str::limit($body, 300);
        }

        $exception = new InsurerUnavailableException("{$api} API indisponível ({$detail})", $status, $previous);
        // LF-100261: aviso no Discord (uma vez por queda; nunca parte a simulação).
        RvsOutageAlerter::failure($api, $status, $previous ?? $exception);

        return $exception;
    }

    /**
     * LF-1153 — the one answer for every simulator's `catch`.
     *
     * The insurer refused a field → 422 with the translated reason (and the
     * `error_type` SimulatorVP.jsx uses for its inline hints). Anything else —
     * token, timeout, insurer 5xx, a bug of ours — → 503 with a fixed pt-PT
     * sentence; the exception text stays in the log. Before this, four public
     * endpoints returned `$e->getMessage()` in clear in a 500.
     */
    private function simulationFailure(\Throwable $e, string $label): \Illuminate\Http\JsonResponse
    {
        if ($e instanceof InsurerRejectedSimulationException) {
            // The raw body of a validation 4xx names fields and codes, not
            // the person; it is what support needs to read the refusal.
            Log::warning("{$label}: a seguradora recusou a simulação", [
                'insurer_status'  => $e->insurerStatus,
                'insurer_message' => $e->insurerMessage,
                'error_type'      => $e->errorType,
                'user_message'    => $e->userMessage,
            ]);

            return response()->json([
                'success'    => false,
                'error'      => $e->userMessage,
                'error_type' => $e->errorType,
            ], 422);
        }

        if ($e instanceof InsurerNotConfiguredException) {
            // LF-100406: não houve pedido nenhum. O WARNING já saiu (um por
            // dia, em RealVidaCredentials); um ERROR por visita era o ruído
            // que este card tira.
            return response()->json([
                'success' => false,
                'error'   => self::INSURER_UNAVAILABLE_MESSAGE,
            ], 503);
        }

        if ($e instanceof InsurerUnavailableException) {
            // LOW-3: avaria do fornecedor — fica no log, não vai para o
            // GlitchTip (ver o docblock da excepção).
            Log::error("{$label}: " . $e->getMessage(), [
                'exception'      => get_class($e),
                'insurer_status' => $e->insurerStatus,
            ]);

            return response()->json([
                'success' => false,
                'error'   => self::INSURER_UNAVAILABLE_MESSAGE,
            ], 503);
        }

        // M2 (revisão #337): a resposta fica fixa, mas a exceção segue para o
        // handler (Sentry/GlitchTip, stack trace) — um TypeError nosso não se
        // pode confundir com a seguradora em baixo só porque ambos dão 503.
        report($e);
        Log::error("{$label}: " . $e->getMessage(), ['exception' => get_class($e)]);

        return response()->json([
            'success' => false,
            'error'   => self::INSURER_UNAVAILABLE_MESSAGE,
        ], 503);
    }

    /**
     * LF-1154 — the insurer quoted a capital other than the one requested
     * (Vida Pleno raises anything below the product minimum; the page used to
     * show the adjusted number as if it were the request). Returns the notice
     * for the response, or null when nothing changed / nothing comparable.
     *
     * `$onlyIncreases`: Vida Habitação has no top-level capital, only the
     * first year of the projection — with «capital atualizado» that already
     * carries amortisation, so only a RAISE counts as an adjustment there.
     */
    private function capitalAdjustment(mixed $requested, mixed $applied, ?int $productMinimum = null, bool $onlyIncreases = false): ?array
    {
        if (! is_numeric($requested) || ! is_numeric($applied) || is_bool($requested) || is_bool($applied)) {
            return null;
        }

        $requested = (float) $requested;
        $applied = (float) $applied;

        if ($applied <= 0 || abs($applied - $requested) < 0.5 || ($onlyIncreases && $applied < $requested)) {
            return null;
        }

        $whole = fn (float $amount) => $amount === floor($amount) ? (int) $amount : round($amount, 2);

        // MED-1 (revisão #337): «subiu para o mínimo do produto» só se pode
        // dizer de uma SUBIDA. Sem a comparação com o pedido, um capital
        // BAIXADO para 120 000 (200 000 → 120 000) saía como «ajustou para o
        // mínimo do produto», que é falso — e, desde que o simulador público
        // recusa tudo abaixo do mínimo antes de chamar, a descida passou a ser
        // a ÚNICA forma de um visitante ver essa frase.
        $message = $productMinimum !== null && $applied > $requested && abs($applied - $productMinimum) < 0.5
            ? 'A Real Vida ajustou o capital para o mínimo do produto: ' . ProductLimits::euros($productMinimum) . '.'
            : sprintf(
                'A Real Vida ajustou o capital seguro de %s para %s.',
                ProductLimits::euros($requested),
                ProductLimits::euros($applied)
            );

        Log::info('Capital ajustado pela seguradora', ['requested' => $requested, 'applied' => $applied]);

        return [
            'requested' => $whole($requested),
            'applied'   => $whole($applied),
            'message'   => $message,
        ];
    }

    /** The 422 shape every simulator validation answers with (same as validateHealthRequest). */
    private function validationFailure(\Illuminate\Validation\Validator $validator, ?string $errorType = null): \Illuminate\Http\JsonResponse
    {
        $payload = [
            'success' => false,
            'error'   => $validator->errors()->first(),
            'errors'  => $validator->errors()->toArray(),
        ];
        if ($errorType !== null) {
            $payload['error_type'] = $errorType;
        }

        return response()->json($payload, 422);
    }

    /**
     * Age rule shared by the Vida Pleno and Acidentes Pessoais validations
     * (LF-1153). Only runs when the date itself passed `date`; the limits are
     * ProductLimits' (a confirmar com a Real Vida, LF-100173 §8).
     */
    private function addAgeError(\Illuminate\Validation\Validator $validator, string $field, mixed $birthDate, int $min, int $max): void
    {
        if ($validator->errors()->has($field) || $birthDate === null || $birthDate === '') {
            return;
        }

        $age = ProductLimits::ageAt($birthDate);
        if ($age === null || $age < $min || $age > $max) {
            $validator->errors()->add($field, ProductLimits::ageLimitMessage($min, $max));
        }
    }

    /**
     * Server-side rules for the Acidentes Pessoais simulator (LF-1153) —
     * PUBLIC **and** internal.
     *
     * The APG API validates the birth date itself but answers with a code the
     * visitor cannot read — and it accepted an 11-year-old. Same pattern as the
     * health simulator (LF-100177): shape and age are checked here, before a
     * Real Vida token is spent; the enums are the QuoteRequestV2Dto's.
     *
     * OS LIMITES DE IDADE VALEM PARA TODA A GENTE, o simulador interno
     * incluído (decisão do André, 22/09/2026 — reverte o M3 da revisão). A
     * razão é a emissão: uma cotação fora dos limites de subscrição NÃO é
     * emitível, e um consultor que a apresente ao cliente só descobre o
     * problema na emissão, quando já prometeu um preço. Barrar na simulação é
     * barato; desfazer uma promessa não é. A FORMA (LOW-4 da revisão) era já
     * validada nos dois lados: um POST sem `birthday`/`payment`/`version`
     * rebentava dentro do construtor do payload e saía como 503 «seguradora
     * indisponível» (mais um evento no GlitchTip) por um erro de input.
     *
     * @return \Illuminate\Http\JsonResponse|null  422 response, or null when valid
     */
    private function validatePersonalAccidentsRequest(Request $request)
    {
        $data = $request->all();

        $validator = Validator::make($data, [
            'birthday'       => ['required', 'string', 'date'],
            'payment'        => ['required', Rule::in([65, 77, 83, 84])],
            'version'        => ['required', Rule::in([29, 30])],
            'professionCode' => ['nullable', 'integer', 'between:1,999'],
            'professionRisk' => ['nullable', 'integer'],
            'quoteQuestions' => ['nullable', 'array'],
        ], [
            'birthday.required'  => 'Introduza a data de nascimento',
            'birthday.string'    => 'Introduza uma data de nascimento válida',
            'birthday.date'      => 'Introduza uma data de nascimento válida',
            'payment.required'   => 'Selecione o tipo de pagamento',
            'payment.in'         => 'Selecione o tipo de pagamento',
            'version.required'   => 'Selecione a versão do seguro',
            'version.in'         => 'Selecione a versão do seguro',
            'professionCode.integer' => 'Selecione uma profissão válida',
            'professionCode.between' => 'Selecione uma profissão válida',
            'professionRisk.integer' => 'Selecione uma profissão válida',
            'quoteQuestions.array'   => 'Questionário inválido',
        ]);

        // A idade corre SEMPRE — público e interno (ver o docblock).
        $validator->after(function ($validator) use ($data) {
            $this->addAgeError(
                $validator,
                'birthday',
                $data['birthday'] ?? null,
                ProductLimits::PERSONAL_ACCIDENTS_MIN_AGE,
                ProductLimits::PERSONAL_ACCIDENTS_MAX_AGE
            );
        });

        return $validator->fails() ? $this->validationFailure($validator) : null;
    }

    /**
     * Server-side rules for the Vida Pleno simulator (LF-1153 age, LF-1154
     * capital). Only the fields the two cards are about — the fulllife API
     * validates the rest and its refusal now arrives as a readable 422.
     *
     * A fronteira entre público e interno é UMA e está no argumento:
     *
     *  - IDADE: vale nos dois (decisão do André, 22/09/2026 — reverte o M3 da
     *    revisão). Uma cotação fora dos limites de subscrição não é emitível,
     *    e o erro aparecia só na emissão, caro de desfazer;
     *  - CAPITAL MÍNIMO: só no público (`$withCapitalMinimum`). Este chão é da
     *    SEGURADORA, não nosso — ela sobe sozinha o que vem abaixo dele (ver o
     *    docblock de ProductLimits::VIDA_PLENO_MIN_CAPITAL). O que o LF-1154
     *    proibiu foi a nossa subida SILENCIOSA de 100 000 → 120 000 com a
     *    página a mostrar o ajustado como se fosse o pedido. Ao visitante
     *    respondemos antes de gastar um token (422 no campo `capital` + dica no
     *    formulário); ao staff deixamos a seguradora ajustar e dizemos o que
     *    ela fez (`capital_adjustment`), que é como se observa a fronteira real
     *    do produto sem martelar a API.
     *
     * @return \Illuminate\Http\JsonResponse|null  422 response, or null when valid
     */
    private function validateVPRequest(Request $request, bool $withCapitalMinimum = true)
    {
        $data = $request->all();
        $twoInsured = is_numeric($data['numberOfInsurances'] ?? null) && (int) $data['numberOfInsurances'] === 2;

        $validator = Validator::make($data, [
            'numberOfInsurances' => ['nullable', Rule::in([1, 2])],
            'birthDay1Insurance' => ['required', 'string', 'date'],
            'birthDay2Insurance' => [Rule::requiredIf($twoInsured), 'nullable', 'string', 'date'],
            'capital'            => $withCapitalMinimum
                ? ['required', 'numeric', 'min:' . ProductLimits::VIDA_PLENO_MIN_CAPITAL]
                : ['required', 'numeric'],
        ], [
            'numberOfInsurances.in'       => 'Selecione o número de pessoas seguras',
            'birthDay1Insurance.required' => 'Introduza a data de nascimento do 1.º titular',
            'birthDay1Insurance.string'   => 'Introduza uma data de nascimento válida para o 1.º titular',
            'birthDay1Insurance.date'     => 'Introduza uma data de nascimento válida para o 1.º titular',
            'birthDay2Insurance.required' => 'Introduza a data de nascimento do 2.º titular',
            'birthDay2Insurance.string'   => 'Introduza uma data de nascimento válida para o 2.º titular',
            'birthDay2Insurance.date'     => 'Introduza uma data de nascimento válida para o 2.º titular',
            'capital.required'            => 'Introduza o capital seguro',
            'capital.numeric'             => 'Introduza o capital seguro',
            'capital.min'                 => 'O capital mínimo deste produto é ' . ProductLimits::euros(ProductLimits::VIDA_PLENO_MIN_CAPITAL) . '.',
        ]);

        $validator->after(function ($validator) use ($data, $twoInsured) {
            $this->addAgeError($validator, 'birthDay1Insurance', $data['birthDay1Insurance'] ?? null, ProductLimits::VIDA_PLENO_MIN_AGE, ProductLimits::VIDA_PLENO_MAX_AGE);
            if ($twoInsured) {
                $this->addAgeError($validator, 'birthDay2Insurance', $data['birthDay2Insurance'] ?? null, ProductLimits::VIDA_PLENO_MIN_AGE, ProductLimits::VIDA_PLENO_MAX_AGE);
            }
        });

        if ($validator->fails()) {
            // `capital_invalid` is what SimulatorVP.jsx already knows how to
            // show inline («Capital não suportado» + suggestion).
            return $this->validationFailure($validator, $validator->errors()->has('capital') ? 'capital_invalid' : null);
        }

        return null;
    }

    /**
     * Vida Pleno page props (LF-1153 / LF-1154).
     *
     * A dica de idade vai aos DOIS formulários — o limite é o mesmo para toda
     * a gente, e quem cota tem de o ler ANTES de submeter (é esse o ponto de
     * barrar na simulação em vez de na emissão). A dica do capital mínimo é só
     * do público: no interno não há esse portão, quem ajusta é a seguradora e
     * o que se mostra é o ajuste que ela fez.
     */
    private function vpLimitsProps(bool $withMinCapital): array
    {
        return ($withMinCapital ? ['minCapital' => ProductLimits::VIDA_PLENO_MIN_CAPITAL] : []) + [
            'ageLimits'  => ['min' => ProductLimits::VIDA_PLENO_MIN_AGE, 'max' => ProductLimits::VIDA_PLENO_MAX_AGE],
        ];
    }

    /** Acidentes Pessoais page props (LF-1153): a dica de idade vale nos dois formulários. */
    private function personalAccidentsLimitsProps(): array
    {
        return [
            'ageLimits' => ['min' => ProductLimits::PERSONAL_ACCIDENTS_MIN_AGE, 'max' => ProductLimits::PERSONAL_ACCIDENTS_MAX_AGE],
        ];
    }

    /**
     * Server-side rules for the health simulator (LF-100177).
     *
     * These mirror the rules `SimulatorHealth.jsx`
     * already enforces in the browser — the Real Vida API itself validates
     * nothing (it quoted a 70-year-old policyholder and two spouses during the
     * LF-100173 review), so without this any direct POST got a quote the
     * commercial table does not allow.
     *
     * Rules deliberately NOT added here because the form does not have them
     * either: «all members ≤ 66» and «only one spouse» (the Real Vida site
     * simulator enforces both). TODO(LF-100173, question 7 to Real Vida):
     * confirm they are commercial rules, then add them here and in the form.
     *
     * @return \Illuminate\Http\JsonResponse|null  422 response, or null when valid
     */
    private function validateHealthRequest(Request $request)
    {
        $data = $request->all();

        // Shape first: a non-array `houseHolders` (string, number) used to slip
        // past the rules below — they only ever saw the normalised copy — and
        // blew up in getSimulationResultForHealth's foreach as a 500, after the
        // Real Vida token had already been fetched (revisão #272).
        if (array_key_exists('houseHolders', $data) && $data['houseHolders'] !== null && ! is_array($data['houseHolders'])) {
            return response()->json([
                'success' => false,
                'error' => 'Agregado familiar inválido',
                'errors' => ['houseHolders' => ['Agregado familiar inválido']],
            ], 422);
        }

        // The form posts one blank household row while the household toggle
        // is off; only rows the visitor actually filled in are validated.
        $filled = fn ($value) => $value !== null && $value !== '';
        $houseHolders = is_array($data['houseHolders'] ?? null) ? $data['houseHolders'] : [];
        $data['houseHolders'] = array_values(array_filter($houseHolders, function ($row) use ($filled) {
            return is_array($row) && ($filled($row['age'] ?? null) || $filled($row['relationship'] ?? null));
        }));

        // The form's NumberInput accepts a decimal point and validateForm()
        // reads ages with parseInt(), so "31." or "31.5" is 31 in the browser;
        // truncate numeric strings the same way (the API payload builder casts
        // with (int) too) so the server never rejects an age the form accepted.
        $truncate = fn ($value) => (is_string($value) && is_numeric($value)) ? (int) $value : $value;
        $data['policyHolderAge'] = $truncate($data['policyHolderAge'] ?? null);
        foreach ($data['houseHolders'] as $index => $row) {
            $data['houseHolders'][$index]['age'] = $truncate($row['age'] ?? null);
        }

        // Same options the household dropdown offers (HouseholdInput.jsx hides
        // Tomador and Nenhum); the codes are the API's grauParentesco.
        $allowedRelationships = FamilyRelationship::query()
            ->whereNotIn('name', ['Tomador', 'Nenhum'])
            ->pluck('rv_code')
            ->map(fn ($code) => (int) $code)
            ->all();

        $validator = Validator::make($data, [
            'policyHolderAge' => ['nullable', 'integer', 'min:18', 'max:66'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'houseHolders' => ['array', 'max:10'],
            'houseHolders.*.age' => ['required', 'integer', 'min:0'],
            'houseHolders.*.relationship' => ['required', 'integer', Rule::in($allowedRelationships)],
        ], [
            'policyHolderAge.integer' => 'Limite de idade entre os 18 e os 66 anos',
            'policyHolderAge.min' => 'Limite de idade entre os 18 e os 66 anos',
            'policyHolderAge.max' => 'Limite de idade entre os 18 e os 66 anos',
            'amount.numeric' => 'O valor pretendido tem de ser um número',
            'amount.min' => 'O valor pretendido tem de ser um número',
            'houseHolders.max' => 'O agregado familiar pode ter no máximo 10 pessoas além do tomador.',
            'houseHolders.*.age.required' => 'Introduza a idade',
            'houseHolders.*.age.integer' => 'Introduza a idade',
            'houseHolders.*.age.min' => 'Introduza a idade',
            'houseHolders.*.relationship.required' => 'Selecione o grau de parentesco',
            'houseHolders.*.relationship.integer' => 'Selecione o grau de parentesco',
            'houseHolders.*.relationship.in' => 'Selecione o grau de parentesco',
        ]);

        $validator->after(function ($validator) use ($data, $filled) {
            if (! $filled($data['policyHolderAge'] ?? null) && $data['houseHolders'] === []) {
                $validator->errors()->add('policyHolderAge', 'Indique a idade do tomador ou o agregado familiar');
                return;
            }

            foreach ($data['houseHolders'] as $index => $row) {
                $relationship = $row['relationship'] ?? null;
                $age = $row['age'] ?? null;

                if (is_numeric($relationship) && (int) $relationship === self::RV_RELATIONSHIP_SPOUSE
                    && is_numeric($age) && (int) $age < self::HEALTH_SPOUSE_MIN_AGE) {
                    $validator->errors()->add(
                        "houseHolders.$index.age",
                        'Idade do cônjuge deve ser igual ou superior a 16 anos'
                    );
                }
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => $validator->errors()->first(),
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        return null;
    }

    /**
     * Get authentication token for VP/Saúde/Acidentes Pessoais APIs
     */
    private function getRVToken($apiType = 'vp')
    {
        $url = 'https://sims.realvidaseguros.pt/authentication/authenticate';

        // Use different credentials based on API type. The values come from
        // config/services.php (real_vida.vh / real_vida.vp), which is where the
        // RV_USERNAME*/RV_PASSWORD* env vars are read — env() here would return
        // null under `config:cache` (LF-100177). VP, Saúde e Acidentes Pessoais
        // partilham o conjunto `vp`.
        // LF-100406: sem credenciais, InsurerNotConfiguredException AQUI, antes
        // de qualquer pedido para fora (o `try` abaixo só trata do pedido).
        $set = RealVidaCredentials::for($apiType === 'vh' ? 'vh' : 'vp');

        $credentials = [
            'Username' => $set['username'],
            'Password' => $set['password'],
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

                RvsOutageAlerter::success('Authentication');

                return $token;
            }

            Log::error("Token retrieval failed", [
                'status' => $response->status(),
                'body' => $response->body()
            ]);

            // LOW-3: 5xx é a seguradora em baixo (não reportado); um 4xx é o
            // nosso lado do contrato (credenciais) e continua a ir para o
            // GlitchTip.
            if ($response->serverError()) {
                throw $this->insurerUnavailable('Authentication', $response->status(), $response->body());
            }

            throw new \RuntimeException('Failed to retrieve token: HTTP ' . $response->status());
        } catch (InsurerUnavailableException $e) {
            throw $e;
        } catch (ConnectionException $e) {
            Log::error("Token retrieval error: " . $e->getMessage());
            throw $this->insurerUnavailable('Authentication', null, null, $e);
        } catch (\Exception $e) {
            Log::error("Token retrieval error: " . $e->getMessage());
            throw new \RuntimeException('Error fetching token: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Get simulation result for VP (Vida Pleno)
     */
    private function getSimulationResultForVP($formData, $token)
    {
        Log::info("VP form data received", $this->simulationLogContext($formData));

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
                Log::warning("Invalid date format for birthDay1Insurance (value withheld: date of birth)");
            }
        }

        // birthDay2Insurance - only include if numberOfInsurances > 1 and not empty
        if (isset($formData['numberOfInsurances']) && $formData['numberOfInsurances'] > 1) {
            if (isset($formData['birthDay2Insurance']) && !empty($formData['birthDay2Insurance'])) {
                try {
                    $date = new \DateTime($formData['birthDay2Insurance']);
                    $filteredFormData['birthDay2Insurance'] = $date->format('Y-m-d\TH:i:s.000\Z');
                } catch (\Exception $e) {
                    Log::warning("Invalid date format for birthDay2Insurance (value withheld: date of birth)");
                }
            }
        }

        // Use NUMBERS (not strings) - matching working Postman payload.
        // LF-1154: this used to raise anything below 120 000 to 120 000 in
        // silence; the minimum is now validateVPRequest's job (422 with the
        // value), and what passed validation is sent as requested.
        if (isset($formData['capital'])) {
            $filteredFormData['capital'] = (int)$formData['capital'];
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
                // Passed as context, not concatenated: Monolog JSON-encodes the
                // context array, so a newline in the submitted value cannot
                // forge a log line.
                Log::warning("Invalid date format for date", ['date' => $formData['date']]);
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
                    Log::warning("VP: risk18value out of range (10-50)", ['risk18value' => $risk18value]);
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
                            Log::warning("VP: Invalid risk52Value", ['risk52Value' => $percentValue]);
                            // Still send it, let API validate
                            $filteredFormData['risk52Value'] = $risk52Code;
                        }
                    } else {
                        Log::warning("VP: Invalid risk52Value format", ['risk52Value' => $percentValue]);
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

        // Log the shape of the final payload to verify it matches the working
        // format. The payload itself holds the insured person's details, so it
        // is described rather than dumped; deadLine's JSON type is the one thing
        // this block was actually built to check, and it survives below.
        Log::info("VP final payload built", $this->simulationLogContext($finalPayload, [
            'deadLine_json_type' => isset($finalPayload['deadLine'])
                ? get_debug_type($finalPayload['deadLine'])
                : null,
        ]));

        $url = "https://sims.realvidaseguros.pt/sims/fulllife/8/{$version}";
        Log::info("VP API URL: " . $url);

        try {
            $response = Http::withToken($token)
                ->asJson()
                ->post($url, $finalPayload);

            if ($response->successful()) {
                $data = $response->json();
                Log::info("VP API Response", $this->apiResponseLogContext($response, $data));
                RvsOutageAlerter::success('VP');
                return $data;
            }

            Log::info("VP API Response", $this->apiResponseLogContext($response));

            // A 4xx is the insurer refusing a field (422 for the visitor);
            // a 5xx is the insurer down (503) — LF-1153.
            if (in_array($response->status(), [400, 422], true)) {
                throw $this->insurerRejection($response);
            }
            // MED (revisão 3 do #337): só 5xx e 401 são «a seguradora em
            // baixo». Tudo o resto — 404 (mudaram a rota, ou escrevemos mal o
            // URL), 405 (verbo errado), 429 — é um bug NOSSO e tem de ser
            // reportado, senão desaparece com a cara do fornecedor, que era
            // exactamente o que o M2 veio impedir.
            if ($this->isInsurerOutage($response->status())) {
                throw $this->insurerUnavailable('VP', $response->status(), $response->body());
            }

            throw new \RuntimeException('VP API HTTP ' . $response->status() . ': ' . Str::limit($response->body(), 300));
        } catch (InsurerRejectedSimulationException|InsurerUnavailableException $e) {
            throw $e;
        } catch (ConnectionException $e) {
            // Ligação recusada / timeout: também é o fornecedor.
            throw $this->insurerUnavailable('VP', null, null, $e);
        } catch (\Exception $e) {
            throw new \RuntimeException('Error calling VP API: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Get simulation result for Health (Saúde)
     */
    private function getSimulationResultForHealth($formData, $token)
    {
        Log::info("Health form data received", $this->simulationLogContext($formData));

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

        $rows = is_array($filteredFormData['houseHolders'] ?? null) ? $filteredFormData['houseHolders'] : [];
        foreach ($rows as $holder) {
            // is_numeric, not !empty: a newborn is age "0", which !empty()
            // treated as "no age" and silently dropped from the quote
            // (revisão #272). Relationship codes start at 1, so !empty is fine.
            if (is_array($holder) && is_numeric($holder['age'] ?? null) && !empty($holder['relationship'])) {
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

        Log::info("Health payload built", $this->simulationLogContext($payload));

        $url = 'https://sims.realvidaseguros.pt/sims/health/aggregate/ext';
        try {
            $response = Http::withToken($token)
                ->asJson()
                ->post($url, $payload);

            if ($response->successful()) {
                $data = $response->json();
                Log::info("Health API Response", $this->apiResponseLogContext($response, $data));
                RvsOutageAlerter::success('Health');
                return $data;
            }

            Log::info("Health API Response", $this->apiResponseLogContext($response));

            if (in_array($response->status(), [400, 422], true)) {
                throw $this->insurerRejection($response);
            }
            // MED (revisão 3 do #337): só 5xx e 401 são «a seguradora em
            // baixo». Tudo o resto — 404 (mudaram a rota, ou escrevemos mal o
            // URL), 405 (verbo errado), 429 — é um bug NOSSO e tem de ser
            // reportado, senão desaparece com a cara do fornecedor, que era
            // exactamente o que o M2 veio impedir.
            if ($this->isInsurerOutage($response->status())) {
                throw $this->insurerUnavailable('Health', $response->status(), $response->body());
            }

            throw new \RuntimeException('Health API HTTP ' . $response->status() . ': ' . Str::limit($response->body(), 300));
        } catch (InsurerRejectedSimulationException|InsurerUnavailableException $e) {
            throw $e;
        } catch (ConnectionException $e) {
            // Ligação recusada / timeout: também é o fornecedor.
            throw $this->insurerUnavailable('Health', null, null, $e);
        } catch (\Exception $e) {
            throw new \RuntimeException('Error calling Health API: ' . $e->getMessage(), 0, $e);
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
        Log::info("Personal Accidents form data received", $this->simulationLogContext($formData));

        // Transform data according to API requirements (QuoteRequestV2Dto structure)
        $payload = [];

        // Required: birthday (date-time format)
        if (isset($formData['birthday']) && !empty($formData['birthday'])) {
            try {
                $date = new \DateTime($formData['birthday']);
                $payload['birthday'] = $date->format('Y-m-d\TH:i:s.000\Z');
            } catch (\Exception $e) {
                Log::warning("Invalid date format for birthday (value withheld: date of birth)");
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
                Log::warning("professionCode out of valid range (1-999) (value withheld: profession)");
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

        // The QuoteRequestV2Dto carries quoteQuestions — the health questionnaire,
        // Art. 9 RGPD data — so only its shape is logged, never its contents.
        Log::info("Personal Accidents payload built (QuoteRequestV2Dto)", $this->simulationLogContext($payload, [
            'quote_question_count' => is_array($payload['quoteQuestions'] ?? null) ? count($payload['quoteQuestions']) : 0,
        ]));

        $url = 'https://sims.realvidaseguros.pt/sims/apg/quote';
        try {
            if (empty($token)) {
                throw new \Exception('Authentication token is required but was not provided');
            }

            Log::info("Personal Accidents API Request", $this->simulationLogContext($payload, [
                'url' => $url,
                'token_present' => !empty($token),
                'token_length' => $token ? strlen($token) : 0
            ]));

            $response = Http::withToken($token)
                ->asJson()
                ->post($url, $payload);

            if ($response->successful()) {
                $data = $response->json();
                Log::info("Personal Accidents API Response", $this->apiResponseLogContext($response, $data));
                RvsOutageAlerter::success('Personal Accidents');
                return $data;
            }

            Log::info("Personal Accidents API Response", $this->apiResponseLogContext($response));

            // LF-1153 — «Erro de validação (código: 1002) - Campo: Birthday»
            // came out of here as a 500. A 4xx is the insurer refusing a field
            // (422, translated); a 5xx is the insurer down (503).
            if (in_array($response->status(), [400, 422], true)) {
                throw $this->insurerRejection($response);
            }
            // MED (revisão 3 do #337): só 5xx e 401 são «a seguradora em
            // baixo». Tudo o resto — 404 (mudaram a rota, ou escrevemos mal o
            // URL), 405 (verbo errado), 429 — é um bug NOSSO e tem de ser
            // reportado, senão desaparece com a cara do fornecedor, que era
            // exactamente o que o M2 veio impedir.
            if ($this->isInsurerOutage($response->status())) {
                throw $this->insurerUnavailable('Personal Accidents', $response->status(), $response->body());
            }

            throw new \RuntimeException('Personal Accidents API HTTP ' . $response->status() . ': ' . Str::limit($response->body(), 300));
        } catch (InsurerRejectedSimulationException|InsurerUnavailableException $e) {
            throw $e;
        } catch (ConnectionException $e) {
            // Ligação recusada / timeout: também é o fornecedor.
            throw $this->insurerUnavailable('Personal Accidents', null, null, $e);
        } catch (\Exception $e) {
            throw new \RuntimeException('Error calling Personal Accidents API: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Get simulation result for VH (Vida Habitação) — SOAP WebService.
     *
     * The SOAP request/response handling lives in RealVidaHabitacaoSimulator so
     * the Mapa de Simulações can quote the same premium (Excel row 340: the life
     * insurance on the map is ours, never the bank's FINE value).
     */
    private function getSimulationResultForVH($formData)
    {
        try {
            $result = app(\App\Services\Insurance\RealVidaHabitacaoSimulator::class)->simulate($formData);
        } catch (InsurerHttpException $e) {
            // Mesmo critério dos outros três simuladores, agora pelo ESTADO
            // HTTP e não por um prefixo de mensagem (revisão 3 do #337): o VH
            // classificava por texto e, com o serviço a re-embrulhar tudo, até
            // um 400 saía como «seguradora indisponível» — enquanto os irmãos
            // o transformavam num 422 legível.
            if (in_array($e->status, [400, 422], true)) {
                throw new InsurerRejectedSimulationException(
                    $this->parseApiError($e->body),
                    Str::limit($e->body, 500),
                    // Mesmo `error_type` que os irmãos (o SimulatorVP.jsx usa-o
                    // nas dicas inline). O corpo do VH é XML, por isso na
                    // prática dá quase sempre null — mas o critério é o mesmo,
                    // e se um dia a Real Vida devolver JSON aqui, funciona.
                    $this->detectErrorType($e->body),
                    $e->status,
                );
            }

            if ($this->isInsurerOutage($e->status)) {
                throw $this->insurerUnavailable('VH', $e->status, $e->body, $e);
            }

            // 404 / 405 / 429: bug nosso, reportado.
            throw $e;
        } catch (ConnectionException $e) {
            throw $this->insurerUnavailable('VH', null, null, $e);
        }

        // parseSoapResponse() answers ['error' => …] instead of throwing when
        // the XML cannot be read; that is not a quote and must not be saved
        // or shown as one (LF-1153).
        if (isset($result['error']) && ! isset($result['sucesso'])) {
            throw new \RuntimeException('VH API answer could not be parsed: ' . $result['error']);
        }

        RvsOutageAlerter::success('VH');

        return $result;
    }

    /**
     * LF-1154 (c) — the RVH SOAP echoes no capital; the first year of the
     * projection is the capital it actually quoted.
     */
    private function vhCapitalAdjustment(array $formData, array $result): ?array
    {
        $projection = $result['detalheSimulacaoProjectado'] ?? null;
        $firstYear = is_array($projection) && isset($projection[0]) && is_array($projection[0]) ? $projection[0] : null;

        return $this->capitalAdjustment(
            $formData['capitalEmDivida'] ?? null,
            $firstYear['capital'] ?? null,
            null,
            true
        );
    }

    /** Customer-facing names of the insurance simulators, for lead notes. */
    private const SIMULATION_TYPE_LABELS = [
        'vp' => 'Vida Pleno',
        'vh' => 'Vida Habitação',
        'health' => 'Saúde',
        'personal-accidents' => 'Acidentes Pessoais',
    ];

    private function simulationTypeLabel(?string $type): string
    {
        return self::SIMULATION_TYPE_LABELS[$type] ?? (string) $type;
    }

    /**
     * LF-100249 — find-or-create the Lead Centre lead for a public insurance
     * simulation and link the simulation to it. A returning visitor lands on
     * their open simulator lead (same email or phone) and the new simulation is
     * a timeline note there. Never throws.
     */
    private function captureSimulationLead(Simulation $simulation, ?string $email, ?string $phone): ?Lead
    {
        try {
            $note = 'Simulação de seguro no site: ' . $this->simulationTypeLabel($simulation->simulation_type);
            if ($simulation->premium_total !== null && $simulation->premium_total !== '') {
                $note .= ' · prémio ' . number_format((float) $simulation->premium_total, 2, ',', ' ') . ' €';
            }
            if ($simulation->capital !== null && $simulation->capital !== '') {
                $note .= ' · capital ' . $simulation->capital;
            }

            // LF-100313 — uma simulação aberta a partir de um microsite
            // (?consultor={slug}, guardado no form_data) é do dono dele, como
            // o formulário do microsite: source=microsite, owner e consultor
            // = o agente, fora do pool. O slug é resolvido aqui, com a mesma
            // guarda da página do microsite; inválido ou de quem já não vende
            // → a lead vai para o Centro de Leads como qualquer outra.
            $agent = \App\Models\User::findMicrositeAgent($simulation->form_data['consultor'] ?? null);

            $lead = LeadCaptureService::capture($agent
                ? [
                    // Sem capture_channel: o canal restringe o dedupe às leads
                    // do centro sem dono (LF-100248), e esta tem dono — o
                    // dedupe é o do microsite, por dono.
                    'source' => 'microsite',
                    'interest' => 'seguro',
                    'email' => $email,
                    'phone' => $phone,
                    'notes' => $note,
                    'owner_id' => $agent->id,
                    'assigned_consultant_id' => $agent->id,
                ]
                : [
                    // Public website, no login → Centro de Leads da L&F.
                    'source' => 'centro_lf',
                    'capture_channel' => Lead::CHANNEL_SITE_INSURANCE_SIMULATOR,
                    'interest' => 'seguro',
                    'email' => $email,
                    'phone' => $phone,
                    'notes' => $note,
                ]);

            // LF-100637 — uma correspondência por provar não junta esta simulação
            // à lead de outra pessoa; a lead vem na mesma, marcada, para o aviso,
            // e o unconfirmed_lead_id guarda o vínculo para a eliminação.
            if ($lead) {
                $simulation->forceFill($lead->captureContactsUnconfirmed
                    ? ['unconfirmed_lead_id' => $lead->id]
                    : ['lead_id' => $lead->id, 'unconfirmed_lead_id' => null])->save();
            }

            return $lead;
        } catch (\Throwable $e) {
            Log::warning('Failed to capture a lead from a public simulation: ' . $e->getMessage(), [
                'simulation_id' => $simulation->id,
            ]);

            return null;
        }
    }

    /**
     * LF-100249 — the consultant already working an existing lead, if any. A
     * freshly created lead has nobody yet (management is told by role).
     */
    private function leadAssignee(?Lead $lead): ?\App\Models\User
    {
        if (! $lead || ! $lead->assigned_consultant_id) {
            return null;
        }
        // LF-100313 — uma lead acabada de criar só tem consultor quando veio
        // de um microsite (as do centro nascem no pool, sem ninguém): esse
        // consultor é o dono e é ele quem tem de saber.
        if ($lead->wasRecentlyCreated && $lead->source !== 'microsite') {
            return null;
        }

        return \App\Models\User::find($lead->assigned_consultant_id);
    }

    /**
     * Revisão do #381 — avisos ao consultor da lead (lead nova, «quer ser
     * contactado»). Estas notificações vão por mail E database
     * (BaseNotification::via), e o notify() directo saltava o interruptor do
     * tipo nas Definições de Email. Com o LF-100313 toda a lead de microsite
     * nasce com consultor e passa por aqui, por isso o email obedece ao
     * interruptor; o sino (database) fica sempre, porque não é email.
     */
    private function notifyLeadAssignee(?\App\Models\User $assignee, \App\Notifications\BaseNotification $notification, string $typeKey): void
    {
        if (! $assignee) {
            return;
        }

        if (\App\Services\EmailNotificationService::isEnabled($typeKey)) {
            $assignee->notify($notification);

            return;
        }

        \Illuminate\Support\Facades\Notification::sendNow($assignee, $notification, ['database']);
    }

    // Public route methods
    public function index()
    {
        return Inertia::render('Simulate/Index', [
            // LF-264 — a secção "Qual o crédito que queres simular?" desta
            // página mandava para o formulário de Financiamento, ou seja
            // perguntava o que se queria simular e não simulava nada. Com o
            // simulador de crédito ligado, passa a mandar para ele.
            //
            // A bandeira é precisa porque a superfície PÚBLICA do simulador tem
            // interruptor e sai desligada de origem: com ela desligada este
            // cartão volta ao caminho antigo, em vez de convidar o visitante
            // para uma página "temporariamente indisponível".
            'creditSimulatorEnabled' => (bool) CreditSimulatorSettings::all()['simulador_publico_ativo'],
            // LF-100246 — the homepage «Simular» card always lands here now.
            // Credit-only users only get the credit section (the insurance
            // simulators 404 for them), and the Real Vida agent portal the card
            // used to redirect to is offered as a fallback link.
            'canAccessInsurance' => (bool) (Auth::user()?->can_access_insurance ?? true),
            'realVidaPortalUrl' => $this->realVidaPortalUrl(),
        ]);
    }

    /**
     * The Real Vida agent portal, from the setting the homepage «Simular» button
     * used to redirect to. Only for signed-in users who can reach insurance, and
     * only when the setting holds an external http(s) address — a route name
     * (the setting's factory value, "simulate") means there is no portal to offer.
     * Trainees simulate in practice mode and are never sent to the real agent
     * portal (the old homepage card kept them on the internal route too).
     */
    private function realVidaPortalUrl(): ?string
    {
        $user = Auth::user();
        if (!$user || !$user->can_access_insurance || $user->hasRole('Trainee')) {
            return null;
        }

        $url = trim((string) GeneralSetting::getValue('homepage_simulate_url_normal', ''));

        return preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }

    public function vp()
    {
        $coverages = config('lf.vp_coverages');
        $props = [
            'title' => 'Simular VP',
            'type' => 'vp',
            'paymentSplittings' => PaymentSplitting::all(),
            'coverages' => $coverages,
            // LF-100238 — o Multibanco foi retirado dos meios de pagamento; fica só
            // o Débito Directo. Filtra-se aqui (em vez de apagar a linha) para não
            // partir simulações/propostas antigas que ainda referenciem o rv_code.
            'paymentOptions' => PaymentOption::where('name', '!=', 'Multibanco')->get()
            // A dica de idade também aqui: o limite é o mesmo do público (o
            // capital mínimo não — ver vpLimitsProps).
        ] + $this->vpLimitsProps(withMinCapital: false);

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
        ] + $this->personalAccidentsLimitsProps();

        return Inertia::render('Simulate/Index', $props);
    }

    // POST endpoints
    public function simulateVP(Request $request)
    {
        Log::info("VP Simulation Request", $this->simulationLogContext($request->all()));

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

        // Os limites de IDADE valem aqui como no público (decisão do André,
        // 22/09/2026): quem cota fora deles produz uma proposta que não pode
        // ser emitida, e o erro só aparecia na emissão. O capital mínimo NÃO:
        // esse chão é da seguradora, que o aplica sozinha, e o que o staff
        // recebe é o `capital_adjustment` a dizer o que ela fez.
        if ($validationError = $this->validateVPRequest($request, withCapitalMinimum: false)) {
            return $validationError;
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
                'capital_adjustment' => $this->capitalAdjustment($request->input('capital'), $result['capital'] ?? null, ProductLimits::VIDA_PLENO_MIN_CAPITAL),
            ], 200);
        } catch (\Throwable $e) {
            return $this->simulationFailure($e, 'VP Simulation Error');
        }
    }

    public function simulateHealth(Request $request)
    {
        Log::info("Health Simulation Request", $this->simulationLogContext($request->all()));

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

        if ($validationError = $this->validateHealthRequest($request)) {
            return $validationError;
        }

        try {
            $token = $this->getRVToken('health');
            $result = $this->getSimulationResultForHealth($request->all(), $token);

            // Save simulation
            $simulation = $this->saveSimulation('health', $request->all(), $result, false);

            $response = is_array($result) ? $result : ['data' => $result];
            $response['simulation_id'] = $simulation ? $simulation->id : null;

            return response()->json($response, 200);
        } catch (\Throwable $e) {
            return $this->simulationFailure($e, 'Health Simulation Error');
        }
    }

    public function simulateVH(Request $request)
    {
        Log::info("VH Simulation Request", $this->simulationLogContext($request->all()));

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
                'capital_adjustment' => $this->vhCapitalAdjustment($request->all(), $result),
            ], 200);
        } catch (\Throwable $e) {
            return $this->simulationFailure($e, 'VH Simulation Error');
        }
    }

    /**
     * LF-100808 — estas consultas são anónimas: numa falha da Real Vida (token
     * vazio, resposta não-2xx, exceção) o visitante recebe a mesma resposta de
     * uma falha da seguradora (503), nunca o corpo, o status ou a mensagem da
     * exceção (que traz o URL/anfitrião da seguradora). O detalhe fica só no
     * log, que já é escrito antes de cada retorno.
     */
    private function lookupFailure(): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => self::INSURER_UNAVAILABLE_MESSAGE,
        ], 503);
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

        if ($refused = $this->anonymousLookupRefused()) {
            return $refused;
        }

        try {
            $token = $this->getRVToken('personal-accidents');

            if (empty($token)) {
                Log::error("Personal Accidents Professions: Token is empty");
                return $this->lookupFailure();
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
                // LF-100806 (revisão do #1131): um objeto de erro com 200
                // ({"error": …}) é um array PHP não vazio, mas não é uma lista.
                if (!is_array($data) || !array_is_list($data) || count($data) === 0) {
                    Log::warning("Personal Accidents Professions: API returned empty/invalid payload", [
                        'url' => $url,
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]);
                    return $this->lookupFailure(); // LF-100808: a mesma resposta de qualquer falha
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

            return $this->lookupFailure();
        } catch (InsurerNotConfiguredException) {
            // LF-100406: sem credenciais não se pede nada à Real Vida; o
            // WARNING já saiu. A página mostra o toast de erro que já tinha.
            return response()->json([
                'success' => false,
                'error' => self::INSURER_UNAVAILABLE_MESSAGE,
            ], 503);
        } catch (\Exception $e) {
            Log::error("Personal Accidents Professions Exception: " . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return $this->lookupFailure();
        }
    }

    /**
     * LF-100806 — antes de um pedido anónimo à Real Vida que falhou a cache:
     * o orçamento do IP e o teto global. Recusa com a MESMA resposta de uma
     * falha da seguradora (503), sem a chamar; conta o pedido se o deixar sair.
     * Quem tem sessão nunca é travado nem contado.
     */
    private function anonymousLookupRefused(): ?\Illuminate\Http\JsonResponse
    {
        if (Auth::check()) {
            return null;
        }

        // Revisão t3y a2 (#1131): a mesma reserva sob lock do #1127 (dois pedidos
        // simultâneos não passam na última vaga; sem lock recusa), com o orçamento
        // por IP das consultas e o teto global partilhado com as simulações.
        return $this->reserveAnonymousRealVidaSlot(
            request(),
            self::PUBLIC_LOOKUP_MISSES_IP_KEY.request()->ip(),
            self::PUBLIC_LOOKUP_MISSES_PER_IP_PER_HOUR,
            'Acidentes Pessoais (consultas anónimas)',
        );
    }

    public function getPersonalAccidentsQuestions($professionId)
    {
        // LF-100806 — a rota só deixa passar dígitos (whereNumber); a chave
        // normaliza «05» e «5» para a mesma entrada.
        $cacheKey = self::PA_QUESTIONS_CACHE_PREFIX.(int) $professionId;

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return response()->json([
                'success' => true,
                'data' => $cached,
            ], 200);
        }

        if ($refused = $this->anonymousLookupRefused()) {
            return $refused;
        }

        try {
            $token = $this->getRVToken('personal-accidents');

            if (empty($token)) {
                Log::error("Personal Accidents Questions: Token is empty");
                return $this->lookupFailure();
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
                // LF-100806 — só uma lista entra na cache. Vazia pode ser
                // legítima (profissão sem perguntas) ou um soluço da API, como
                // a das profissões: fica 10 min em vez de 1 h.
                // Revisão do #1131: uma resposta 200 com um objeto de erro
                // ({"error": …}) não são perguntas; só uma lista JSON entra.
                if (! is_array($data) || ! array_is_list($data)) {
                    // LF-100808 — um 200 com um objeto de erro não são
                    // perguntas: falha genérica, o corpo fica só no log de cima.
                    Log::warning('Personal Accidents Questions: API returned a non-list payload', ['status' => $response->status()]);

                    return $this->lookupFailure();
                }
                Cache::put($cacheKey, $data, $data === [] ? now()->addMinutes(10) : now()->addHour());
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

            return $this->lookupFailure();
        } catch (InsurerNotConfiguredException) {
            // LF-100406: sem credenciais não se pede nada à Real Vida; o
            // WARNING já saiu. A página mostra o toast de erro que já tinha.
            return response()->json([
                'success' => false,
                'error' => self::INSURER_UNAVAILABLE_MESSAGE,
            ], 503);
        } catch (\Exception $e) {
            Log::error("Personal Accidents Questions Exception: " . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return $this->lookupFailure();
        }
    }

    public function simulatePersonalAccidents(Request $request)
    {
        Log::info("Personal Accidents Simulation Request", $this->simulationLogContext($request->all()));

        // Mesma validação do público — forma (LOW-4) E limites de idade
        // (decisão do André, 22/09/2026): uma cotação fora dos limites de
        // subscrição não é emitível, e o consultor só o descobria na emissão.
        if ($validationError = $this->validatePersonalAccidentsRequest($request)) {
            return $validationError;
        }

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
        } catch (\Throwable $e) {
            return $this->simulationFailure($e, 'Personal Accidents Simulation Error');
        }
    }

    /** A premium the API serialised as a number or numeric string, rounded to the column's 2 decimals; null otherwise. */
    private function premiumValue(mixed $value): ?float
    {
        if (is_bool($value) || ! is_numeric($value) || (float) $value <= 0 || ! is_finite((float) $value)) {
            return null;
        }

        return round((float) $value, 2);
    }

    /**
     * LF-100649 — limita o que sobra do corpo anónimo: listas com tamanho
     * máximo, linhas reconstruídas só com as chaves conhecidas e texto cortado.
     */
    private function boundPublicFormData(array $data): array
    {
        $text = fn ($v) => is_string($v) ? mb_substr($v, 0, 500) : (is_scalar($v) || $v === null ? $v : null);

        foreach ($data as $key => $value) {
            if (! is_array($value)) {
                $data[$key] = $text($value);
            } elseif (! in_array($key, ['houseHolders', 'quoteQuestions', 'risks'], true)) {
                $data[$key] = null;
            }
        }

        if (isset($data['houseHolders'])) {
            $data['houseHolders'] = is_array($data['houseHolders'])
                ? array_values(array_map(
                    fn ($row) => is_array($row) ? [
                        'age' => $text($row['age'] ?? null),
                        'relationship' => $text($row['relationship'] ?? null),
                    ] : null,
                    array_slice(array_filter(
                        $data['houseHolders'],
                        fn ($row) => is_array($row) && ($row['age'] ?? null) !== null && $row['age'] !== ''
                    ), 0, 10)
                ))
                : null;
        }

        if (isset($data['quoteQuestions'])) {
            $data['quoteQuestions'] = is_array($data['quoteQuestions'])
                ? array_values(array_map(
                    fn ($q) => is_array($q) ? [
                        'questionNumber' => $text($q['questionNumber'] ?? null),
                        'answer' => $text($q['answer'] ?? null),
                    ] : null,
                    array_slice($data['quoteQuestions'], 0, 100)
                ))
                : null;
        }

        if (isset($data['risks'])) {
            $data['risks'] = is_array($data['risks'])
                ? array_map($text, array_slice(array_values($data['risks']), 0, 20))
                : null;
        }

        return $data;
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
            // LF-100649 — nas públicas só se guardam os campos conhecidos.
            if ($isPublic && is_array($formData)) {
                $formData = array_intersect_key($formData, array_flip(array_merge(
                    self::PUBLIC_FORM_DATA_COMMON,
                    self::PUBLIC_FORM_DATA_FIELDS[$simulationType] ?? [],
                )));
                $formData = $this->boundPublicFormData($formData);
            }
            // Extract summary data from API response
            $premiumTotal = null;
            $premiumFractioned = null;
            $capital = $formData['capital'] ?? $formData['capitalEmDivida'] ?? null;
            $deadline = $formData['deadLine'] ?? $formData['prazo'] ?? null;

            if (is_array($apiResponse)) {
                $premiumTotal = $apiResponse['premioTotalAnual'] ?? $apiResponse['premiumTotal'] ?? null;
                $premiumFractioned = $apiResponse['premioTotalFracionado'] ?? $apiResponse['premiumTotalFracionado'] ?? $apiResponse['premiumFractioned'] ?? null;

                // The health API answers with three plans (opcoesPlano) and no
                // top-level premium, so the generic keys above never match and
                // premium_total stayed NULL for every health simulation
                // (LF-100177). Summarise it the way the result screens do.
                if ($simulationType === 'health') {
                    $healthPremium = HealthPlanPremium::summary($apiResponse);
                    $premiumTotal = $healthPremium['annual'];
                    $premiumFractioned = $healthPremium['monthly'];
                }

                // LF-100259 — same story for Vida Pleno: the fulllife answer
                // names its premiums `premioTotal` (the year, what the result
                // table shows as «Prémio Total») and `premioTotalFrac` (the
                // instalment on the button), neither on the generic list.
                if ($simulationType === 'vp') {
                    $premiumTotal = $this->premiumValue($apiResponse['premioTotal'] ?? null);
                    $premiumFractioned = $this->premiumValue($apiResponse['premioTotalFrac'] ?? null);
                }

                // LF-100259 — and for Acidentes Pessoais, whose answer is a
                // plan per size: cheapest plan, annualised by the payment code.
                if ($simulationType === 'personal-accidents') {
                    $paPremium = PersonalAccidentsPremium::summary($apiResponse, $formData['payment'] ?? null);
                    $premiumTotal = $paPremium['annual'];
                    $premiumFractioned = $paPremium['fractioned'];
                }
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

            // LF-100249 — every public simulation with a contact feeds the Lead
            // Centre. Best-effort: capture() swallows its own failures and the
            // visitor still gets the result.
            $lead = null;
            if ($isPublic && ($email || $phone)) {
                $lead = $this->captureSimulationLead($simulation, $email, $phone);
            }

            // Send email notification if this is a public simulation with contact info
            if ($isPublic && ($email || $phone)) {
                try {
                    $alert = [
                        'simulation_type' => $simulationType,
                        'email' => $email,
                        'phone' => $phone,
                        'premium_total' => $premiumTotal,
                        'capital' => $capital,
                        'detail_url' => $lead ? route('leads.show', $lead->id) : null,
                        'contacts_unconfirmed' => (bool) $lead?->captureContactsUnconfirmed,
                    ];
                    // A returning visitor whose lead is already being worked:
                    // the assignee hears about it directly, not twice.
                    $assignee = $this->leadAssignee($lead);
                    // LF-100637 — at most one such alert per lead per hour.
                    if ($lead?->captureContactsUnconfirmed && ! LeadCaptureService::claimUnconfirmedAlert($lead)) {
                        return $simulation;
                    }
                    // LF-100369 D13 — o aviso geral «Nova Lead Criada» só sai
                    // para uma lead que nasceu agora (ou sem lead, se a captura
                    // falhou): fundida numa lead já aberta não é nova. O
                    // consultor que já trabalha essa lead continua a saber.
                    // M2 (André): fundida numa lead aberta SEM consultor, o aviso
                    // geral sai outra vez (como na main): ninguém mais o recebe.
                    if (! $lead || $lead->wasRecentlyCreated || ! $assignee) {
                        \App\Services\EmailNotificationService::send('new_lead_created', $alert, $simulation, null, $assignee?->id);
                    }
                    $this->notifyLeadAssignee($assignee, new \App\Notifications\NewLeadCreatedNotification($alert, $simulation), 'new_lead_created');
                } catch (\Exception $e) {
                    Log::warning('Failed to send new lead notification: ' . $e->getMessage());
                }
            }

            return $simulation;
        } catch (\Exception $e) {
            // LF-100153 — a QueryException message carries the SQL with the
            // bindings inside: the email, the phone and the whole form_data
            // (NIF, date of birth, health answers). The exception goes in the
            // context and RedactClientData (on every channel) writes its
            // class, SQLSTATE and SQL with `?`, without the values.
            Log::error('Error saving simulation', [
                'simulation_type' => $simulationType,
                'is_public' => (bool) $isPublic,
                'exception' => $e,
            ]);
            // Don't throw - simulation should still work even if saving fails
            return null;
        }
    }

    /**
     * LF-100313 — o consultor do microsite de onde o visitante veio
     * (?consultor={slug}), para o simulador o levar no POST. Só o slug e o
     * nome — o que a página pública do microsite já mostra. Slug inválido ou
     * de quem já não vende → null, e a simulação segue para o centro.
     */
    private function micrositeConsultorProp(): ?array
    {
        $agent = \App\Models\User::findMicrositeAgent(request()->query('consultor'));

        return $agent ? ['slug' => $agent->microsite_slug, 'name' => $agent->name] : null;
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
            // LF-100238 — o Multibanco foi retirado dos meios de pagamento; fica só
            // o Débito Directo. Filtra-se aqui (em vez de apagar a linha) para não
            // partir simulações/propostas antigas que ainda referenciem o rv_code.
            'paymentOptions' => PaymentOption::where('name', '!=', 'Multibanco')->get()
        ] + $this->vpLimitsProps(withMinCapital: true);

        $props['consultor'] = $this->micrositeConsultorProp();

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

        $props['consultor'] = $this->micrositeConsultorProp();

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

        $props['consultor'] = $this->micrositeConsultorProp();

        return Inertia::render('Simulate/Index', $props);
    }

    public function personalAccidentsPublic()
    {
        $props = [
            'title' => 'Simular Acidentes Pessoais',
            'type' => 'personal-accidents',
            'isPublic' => true,
        ] + $this->personalAccidentsLimitsProps();

        $props['consultor'] = $this->micrositeConsultorProp();

        return Inertia::render('Simulate/Index', $props);
    }

    // Public POST endpoints
    /**
     * LF-100805 — antes de qualquer validação: o honeypot. Responde 200 com o
     * formato de uma submissão bem-sucedida (sem simulação nem lead), para o
     * robô não aprender nem o nome do campo nem que foi detetado.
     */
    private function publicSimulatorGuard(Request $request, string $label): ?\Illuminate\Http\JsonResponse
    {
        $honeypot = $request->input(self::HONEYPOT_FIELD);
        $tripped = is_array($honeypot) || (is_string($honeypot) && trim($honeypot) !== '');

        if (! $tripped) {
            return null;
        }

        Log::info("{$label}: honeypot preenchido — submissão ignorada, sem chamar a seguradora.");

        return response()->json([
            'success' => true,
            'data' => null,
            'simulation_token' => null,
            'simulation_id' => null,
        ], 200);
    }

    /**
     * Reserva, numa só operação sob lock, uma vaga no teto global e outra no
     * limite por IP — depois de validar o formulário e antes de chamar a
     * seguradora. Se algum estiver esgotado recusa sem consumir o outro. O lock
     * (Cache::lock, suportado pelos stores database/redis/array) evita que dois
     * pedidos simultâneos passem na última vaga. Sem lock, recusa (fail closed).
     */
    private function reservePublicInsurerSlot(Request $request): ?\Illuminate\Http\JsonResponse
    {
        return $this->reserveAnonymousRealVidaSlot(
            $request,
            self::PUBLIC_INSURER_CALLS_IP_KEY.$request->ip(),
            self::PUBLIC_INSURER_CALLS_PER_IP_PER_HOUR,
            'Simuladores públicos de seguros',
        );
    }

    /**
     * Uma vaga no teto global anónimo da Real Vida (partilhado por simulações e
     * consultas) e outra no orçamento por IP do chamador, numa só operação sob
     * lock; recusa sem consumir nada quando um deles está esgotado ou o lock não
     * chega (fail closed).
     */
    private function reserveAnonymousRealVidaSlot(Request $request, string $ipKey, int $ipLimit, string $label): ?\Illuminate\Http\JsonResponse
    {
        $reason = null;

        try {
            Cache::lock(self::PUBLIC_INSURER_CALLS_KEY.':lock', 10)->block(5, function () use ($ipKey, $ipLimit, &$reason) {
                if (RateLimiter::tooManyAttempts($ipKey, $ipLimit)) {
                    $reason = 'ip';
                } elseif (RateLimiter::tooManyAttempts(self::PUBLIC_INSURER_CALLS_KEY, self::PUBLIC_INSURER_CALLS_PER_HOUR)) {
                    $reason = 'global';
                } else {
                    RateLimiter::hit(self::PUBLIC_INSURER_CALLS_KEY, 3600);
                    RateLimiter::hit($ipKey, 3600);
                }
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            $reason = 'lock';
        }

        if ($reason === null) {
            return null;
        }

        if ($reason === 'global') {
            // Um erro por hora (chega ao GlitchTip), não um por pedido recusado.
            if (Cache::add(self::PUBLIC_INSURER_CALLS_KEY.':warned', true, 3600)) {
                Log::error($label.': teto global anónimo da Real Vida atingido ('.self::PUBLIC_INSURER_CALLS_PER_HOUR.'/h) — pedidos recusados até a janela abrir.', [
                    'rota' => $request->route()?->getName(),
                ]);
            }
        } else {
            Log::info("{$label}: pedido recusado sem chamar a seguradora ({$reason}).");
        }

        return response()->json([
            'success' => false,
            'error'   => self::PUBLIC_SIMULATOR_BUSY_MESSAGE,
        ], 503);
    }

    public function simulateVPPublic(Request $request)
    {
        if ($blocked = $this->publicSimulatorGuard($request, 'VP Public Simulation')) {
            return $blocked;
        }

        Log::info("VP Public Simulation Request", $this->simulationLogContext($request->all()));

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

        if ($validationError = $this->validateVPRequest($request)) {
            return $validationError;
        }

        if ($busy = $this->reservePublicInsurerSlot($request)) {
            return $busy;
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
                // LF-1154 — the visitor is told when the insurer quoted a
                // different capital from the one asked for.
                'capital_adjustment' => $this->capitalAdjustment($request->input('capital'), $result['capital'] ?? null, ProductLimits::VIDA_PLENO_MIN_CAPITAL),
            ], 200);
        } catch (\Throwable $e) {
            return $this->simulationFailure($e, 'VP Public Simulation Error');
        }
    }

    public function simulateVHPublic(Request $request)
    {
        if ($blocked = $this->publicSimulatorGuard($request, 'VH Public Simulation')) {
            return $blocked;
        }

        Log::info("VH Public Simulation Request", $this->simulationLogContext($request->all()));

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

        if ($busy = $this->reservePublicInsurerSlot($request)) {
            return $busy;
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
                'capital_adjustment' => $this->vhCapitalAdjustment($request->all(), $result),
            ], 200);
        } catch (\Throwable $e) {
            return $this->simulationFailure($e, 'VH Public Simulation Error');
        }
    }

    public function simulateHealthPublic(Request $request)
    {
        if ($blocked = $this->publicSimulatorGuard($request, 'Health Public Simulation')) {
            return $blocked;
        }

        Log::info("Health Public Simulation Request", $this->simulationLogContext($request->all()));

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

        if ($validationError = $this->validateHealthRequest($request)) {
            return $validationError;
        }

        if ($busy = $this->reservePublicInsurerSlot($request)) {
            return $busy;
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
        } catch (\Throwable $e) {
            return $this->simulationFailure($e, 'Health Public Simulation Error');
        }
    }

    public function simulatePersonalAccidentsPublic(Request $request)
    {
        if ($blocked = $this->publicSimulatorGuard($request, 'Personal Accidents Public Simulation')) {
            return $blocked;
        }

        Log::info("Personal Accidents Public Simulation Request", $this->simulationLogContext($request->all()));

        // LF-1136 (revisão 05/09) — era o único dos cinco simuladores públicos
        // sem validação do NIF no servidor: um NIF malformado enviado
        // directamente ao endpoint ficava guardado na simulação. Mesmo
        // contrato dos outros quatro: opcional, formato exigido se preenchido.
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

        // LF-1153 — age and shape are checked here, before a token is spent;
        // the insurer's own refusal comes back as a 422 in Portuguese.
        if ($validationError = $this->validatePersonalAccidentsRequest($request)) {
            return $validationError;
        }

        if ($busy = $this->reservePublicInsurerSlot($request)) {
            return $busy;
        }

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
        } catch (\Throwable $e) {
            return $this->simulationFailure($e, 'Personal Accidents Public Simulation Error');
        }
    }

    /**
     * Session key holding the ids this browser session is allowed to open from
     * the "Consultar Simulações" lookup. See publicSimulations() below.
     */
    private const LOOKUP_GRANT_SESSION_KEY = 'public_simulation_lookup_grants';

    /** Cap on that list, so a long-lived session cannot grow without bound. */
    private const LOOKUP_GRANT_LIMIT = 100;

    /**
     * LF-100637 — validade (minutos) do link de acesso enviado por email, e a
     * pausa entre dois envios para o mesmo endereço.
     */
    private const ACCESS_LINK_TTL_MINUTES = 30;
    private const ACCESS_LINK_RESEND_COOLDOWN_MINUTES = 3;

    /**
     * LF-100637 — tetos de envio do link: a consulta é um botão anónimo de
     * «enviar email a este endereço». Ultrapassados, a resposta é a mesma e
     * não sai nada.
     *
     * LF-100799 — o teto por endereço conta pedidos de QUALQUER pessoa: quem
     * conhece um email podia gastá-lo e deixar o dono sem link. Passa a 3 por
     * 2 h (antes 5 por 24 h) e um link usado liberta o endereço. Por cima, no
     * máximo 6 por 24 h (revisão do #1121: só o teto de 2 h deixava chegar 36
     * emails não pedidos por dia); um link usado limpa os dois.
     */
    private const ACCESS_LINK_MAX_PER_ADDRESS = 3;
    private const ACCESS_LINK_ADDRESS_WINDOW_SECONDS = 7200;
    private const ACCESS_LINK_MAX_PER_ADDRESS_PER_DAY = 6;
    private const ACCESS_LINK_MAX_PER_IP_PER_HOUR = 20;
    private const ACCESS_LINK_MAX_PER_HOUR = 200;

    /** LF-100637 — o hash do link aberto neste browser, à espera do botão. */
    private const ACCESS_PENDING_SESSION_KEY = 'public_simulation_access_pending';

    // Public view methods

    /**
     * "Consultar Simulações" — public lookup (LF-100143, LF-100637).
     *
     * This endpoint is unauthenticated, CSRF-exempt (bootstrap/app.php) and the
     * `publico` group carries no auth, so anything returned here is returned to
     * whoever asks. LF-100143 took the token and form_data out of the JSON, but
     * the lookup still opened the matched simulations in the caller's session:
     * knowing someone's email or phone was enough to read their NIF and health
     * answers one request later (audit lead #7).
     *
     * LF-100637: a contact value is an identifier, not proof. The lookup now
     * takes an email only, opens nothing and lists nothing; when that address
     * has public simulations it is sent a one-time link (Email Settings type
     * `public_simulation_access_link`). The answer is the same either way, and
     * the whole send runs after the client is released (under a sync queue a
     * hit would otherwise take as long as the SMTP call), so neither the text
     * nor the timing tells whether an address has simulations.
     */
    public function publicSimulations(Request $request)
    {
        if ($request->isMethod('post')) {
            $email = Str::lower(trim((string) $request->input('email')));

            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return response()->json([
                    'success' => false,
                    'error' => 'Por favor, indique o email com que fez a simulação.',
                ], 400);
            }

            // Com o tipo desligado não sai link nenhum, para ninguém: dizê-lo
            // não revela nada sobre o endereço.
            if (! \App\Services\EmailNotificationService::isEnabled('public_simulation_access_link')) {
                return response()->json([
                    'success' => false,
                    'error' => 'A consulta de simulações está temporariamente indisponível. Por favor, tente novamente mais tarde.',
                ], 503);
            }

            $ip = (string) $request->ip();
            \App\Support\ReleaseClientEarly::afterResponse(fn () => $this->sendPublicSimulationAccessLink($email, $ip));

            return response()->json([
                'success' => true,
                'message' => 'Se existirem simulações associadas a este email, enviámos para esse endereço um link de acesso. O link é válido durante '
                    . self::ACCESS_LINK_TTL_MINUTES . ' minutos e só pode ser usado uma vez.',
            ]);
        }

        // Simulations this session already opened through a link stay listed,
        // so "Voltar à pesquisa" from a detail page does not lose them.
        $pending = $request->hasSession() ? $request->session()->get(self::ACCESS_PENDING_SESSION_KEY) : null;

        return Inertia::render('Simulations/PublicIndex', [
            'simulations' => $this->lookupListing($this->grantedSimulationIds($request)),
            'accessPending' => is_string($pending) && $this->accessLinkEmail($pending) !== null,
            'accessLinkInvalid' => $request->hasSession() && (bool) $request->session()->get('public_simulation_access_invalid'),
            'accessNeedsCookies' => $request->has('ligacao') && ! ($request->hasSession() && $request->session()->has('public_simulation_access_seen')),
        ])->toResponse($request)->withHeaders(['Referrer-Policy' => 'no-referrer']);
    }

    /**
     * LF-100637 — where the emailed link lands. Opening it uses nothing up
     * (mail scanners fetch links before the person does): it remembers the link
     * in this session and redirects to a clean address, so no page script ever
     * runs with a live token in the URL (tracking, browser Sentry). The visitor
     * confirms with a button, which is the POST below.
     */
    public function showPublicSimulationAccess(Request $request, string $token)
    {
        $hash = hash('sha256', $token);
        // ?ligacao=1 + este marcador na sessão: se a página não o encontrar, o
        // browser não guarda cookies e o link nunca poderá ser usado.
        $redirect = redirect()->route('simulations.public', ['ligacao' => 1]);
        $request->session()->put('public_simulation_access_seen', true);

        if ($this->accessLinkEmail($hash) !== null) {
            $request->session()->put(self::ACCESS_PENDING_SESSION_KEY, $hash);
        } else {
            $redirect->with('public_simulation_access_invalid', true);
        }

        return $redirect->withHeaders(['Referrer-Policy' => 'no-referrer']);
    }

    /**
     * LF-100637 — uses the one-time link this session opened: grants it the
     * public simulations of the address the link was mailed to and lists them.
     * Cache::add is the atomic claim (Cache::pull is a get + a forget, so two
     * simultaneous requests could both use the link).
     */
    public function usePublicSimulationAccess(Request $request)
    {
        $hash = $request->hasSession() ? $request->session()->pull(self::ACCESS_PENDING_SESSION_KEY) : null;
        $email = is_string($hash) ? $this->accessLinkEmail($hash) : null;

        if ($email !== null && ! Cache::add('public-simulation-access-used:' . $hash, true, now()->addMinutes(self::ACCESS_LINK_TTL_MINUTES))) {
            $email = null;
        }

        if ($email === null) {
            return response()->json([
                'success' => false,
                'error' => 'Este link já foi usado ou expirou. Peça um novo link abaixo.',
            ], 410);
        }

        Cache::forget($this->accessLinkCacheKey($hash));
        // LF-100799: o dono usou o link: os pedidos que gastaram o teto deste
        // endereço (dele ou de um estranho) deixam de contar.
        RateLimiter::clear($this->accessLinkAddressKey($email));
        RateLimiter::clear($this->accessLinkAddressDayKey($email));

        $ids = Simulation::where('is_public', true)
            ->where('email', $email)
            ->pluck('id')
            ->all();

        // Grant this session the right to open exactly these simulations,
        // accumulating across links so an earlier result stays clickable.
        // Capped: the newest grants are the ones worth keeping.
        if ($request->hasSession()) {
            $granted = array_values(array_unique(array_merge($this->grantedSimulationIds($request), $ids)));
            $request->session()->put(
                self::LOOKUP_GRANT_SESSION_KEY,
                array_slice($granted, -self::LOOKUP_GRANT_LIMIT)
            );
        }

        return response()->json([
            'success' => true,
            'simulations' => $this->lookupListing($ids),
        ]);
    }

    /**
     * Detail page reached from the lookup above — by id, gated on the session
     * grant that the one-time link wrote.
     */
    public function viewPublicSimulationFromLookup(Request $request, $id)
    {
        abort_unless(in_array((int) $id, $this->grantedSimulationIds($request), true), 404);

        $simulation = Simulation::where('id', $id)
            ->where('is_public', true)
            ->firstOrFail();

        return Inertia::render('Simulations/PublicView', [
            'simulation' => $this->publicDetail($simulation),
        ]);
    }

    public function viewPublicSimulation($token)
    {
        $simulation = Simulation::where('public_token', $token)
            ->where('is_public', true)
            ->firstOrFail();

        return Inertia::render('Simulations/PublicView', [
            'simulation' => $this->publicDetail($simulation),
        ]);
    }

    /**
     * LF-100637 — what a public detail page may show. form_data (NIF, data de
     * nascimento, respostas de saúde) and api_response never leave the server
     * on a public page: the page used to print both as raw JSON.
     */
    private function publicDetail(Simulation $simulation): array
    {
        return [
            'id'                 => $simulation->id,
            'simulation_type'    => $simulation->simulation_type,
            'created_at'         => $simulation->created_at?->toIso8601String(),
            'email'              => $simulation->email,
            'phone'              => $simulation->phone,
            'premium_total'      => $simulation->premium_total,
            'premium_fractioned' => $simulation->premium_fractioned,
        ];
    }

    /** The four fields the listing renders (LF-100143) — never more. */
    private function lookupListing(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Simulation::where('is_public', true)
            ->whereIn('id', $ids)
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn (Simulation $simulation) => [
                'id'                 => $simulation->id,
                'simulation_type'    => $simulation->simulation_type,
                'premium_fractioned' => $simulation->premium_fractioned,
                'created_at'         => $simulation->created_at?->toIso8601String(),
            ])->all();
    }

    /** @return int[] */
    private function grantedSimulationIds(Request $request): array
    {
        return $request->hasSession()
            ? array_map('intval', (array) $request->session()->get(self::LOOKUP_GRANT_SESSION_KEY, []))
            : [];
    }

    private function accessLinkCacheKey(string $hash): string
    {
        // Only the hash is stored: the cache (a DB table in prod) and the
        // session never hold a usable link.
        return 'public-simulation-access:' . $hash;
    }

    /** LF-100799 — a chave do teto por endereço (envio e libertação usam a mesma). */
    private function accessLinkAddressKey(string $email): string
    {
        return 'public-simulation-access-address:' . hash('sha256', $email);
    }

    /** LF-100799 — o teto diário por endereço (por cima do de 2 h). */
    private function accessLinkAddressDayKey(string $email): string
    {
        return 'public-simulation-access-address-day:' . hash('sha256', $email);
    }

    private function accessLinkCurrentKey(string $email): string
    {
        return 'public-simulation-access-current:' . hash('sha256', $email);
    }

    /**
     * The address of a link still valid: not expired, not used, and the newest
     * one sent to that address (a new link invalidates the older ones).
     */
    private function accessLinkEmail(string $hash): ?string
    {
        $email = Cache::get($this->accessLinkCacheKey($hash));

        return is_string($email) && $email !== '' && Cache::get($this->accessLinkCurrentKey($email)) === $hash
            ? $email
            : null;
    }

    /**
     * LF-100637 — mails the one-time link, only when the address has public
     * simulations, at most once per cooldown per address and under the caps
     * above (the lookup is an anonymous "email this address" button). Runs
     * after the response. Best effort.
     */
    private function sendPublicSimulationAccessLink(string $email, string $ip): void
    {
        try {
            if (! Simulation::where('is_public', true)->where('email', $email)->exists()) {
                return;
            }

            $caps = [
                [$this->accessLinkAddressKey($email), self::ACCESS_LINK_MAX_PER_ADDRESS, self::ACCESS_LINK_ADDRESS_WINDOW_SECONDS],
                [$this->accessLinkAddressDayKey($email), self::ACCESS_LINK_MAX_PER_ADDRESS_PER_DAY, 86400],
                ['public-simulation-access-ip:' . $ip, self::ACCESS_LINK_MAX_PER_IP_PER_HOUR, 3600],
                ['public-simulation-access-global', self::ACCESS_LINK_MAX_PER_HOUR, 3600],
            ];
            foreach ($caps as [$key, $max]) {
                if (RateLimiter::tooManyAttempts($key, $max)) {
                    // LF-100799: o teto geral parado é um incidente (ninguém recebe
                    // links): um error, que o GlitchTip apanha, no máximo um por hora.
                    if ($key === 'public-simulation-access-global'
                        && Cache::add('public-simulation-access-global-alerted', true, 3600)) {
                        Log::error('Public simulation access link: overall hourly cap reached, no links are going out.');
                    }

                    return;
                }
            }

            $cooldownKey = 'public-simulation-access-sent:' . hash('sha256', $email);
            if (! Cache::add(
                $cooldownKey,
                true,
                now()->addMinutes(self::ACCESS_LINK_RESEND_COOLDOWN_MINUTES)
            )) {
                return;
            }

            foreach ($caps as [$key, , $decay]) {
                RateLimiter::hit($key, $decay);
            }

            $token = Str::random(64);
            $hash = hash('sha256', $token);
            $expires = now()->addMinutes(self::ACCESS_LINK_TTL_MINUTES);
            Cache::put($this->accessLinkCacheKey($hash), $email, $expires);

            $sent = \App\Services\EmailNotificationService::send('public_simulation_access_link', [
                'email' => $email,
                'access_url' => route('simulations.public.access', $token),
                'expires_minutes' => self::ACCESS_LINK_TTL_MINUTES,
            ], null, $email);

            // A failed send costs nobody a slot, and the older link keeps working:
            // only a link that went out replaces it.
            if (! $sent) {
                Cache::forget($this->accessLinkCacheKey($hash));
                Cache::forget($cooldownKey);
                foreach ($caps as [$key, , $decay]) {
                    RateLimiter::decrement($key, $decay);
                }

                return;
            }

            Cache::put($this->accessLinkCurrentKey($email), $hash, $expires);
        } catch (\Throwable $e) {
            Log::warning('Failed to send the public simulation access link: ' . $e->getMessage());
        }
    }

    // Authenticated simulations methods
    public function indexSimulations(Request $request)
    {
        $tab = $request->get('tab', 'my'); // 'my' or 'public'
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();

        // Roles that can see ALL public simulations (unassigned and assigned)
        $canSeeAllPublic = in_array($userRole, Simulation::DIRECTOR_ROLES, true);

        if ($tab === 'public') {
            // Public simulations: is_public = true and no user_id
            $query = Simulation::where('is_public', true)
                ->whereNull('user_id')
                ->with('assignedTo');

            if (!$canSeeAllPublic) {
                // Non-directors only see simulations assigned to them
                $query->where('assigned_id', $user->id);
            }

            // LF-100637 — the list links to the staff page (simulation.view), so
            // it no longer needs the token Simulation hides.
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
        // LF-100769 — the list's rule (Simulation::viewableBy). Ids are
        // sequential, so a refusal is a 404, like an id that does not exist.
        $simulation = Simulation::find($id);
        abort_unless($simulation && $simulation->viewableBy(Auth::user()), 404);

        // LF-100331 — uma simulação feita a partir de um microsite guarda o
        // slug do consultor no form_data (?consultor={slug}, LF-100313). O
        // slug não é um dado do cliente nem se lê: sai da lista de campos e
        // volta como o NOME do consultor. Esta vista é um registo interno:
        // quem pediu a simulação foi aquele consultor, por isso o nome
        // resolve-se SÓ pelo slug (único na tabela), mesmo que ele já não
        // venda; micrositeConsultorActive diz se o microsite ainda está vivo
        // (hasLiveMicrosite, a regra da página pública). Slug desconhecido →
        // sem linha. Só a resposta muda; a BD fica como está.
        $formData = is_array($simulation->form_data) ? $simulation->form_data : [];
        $slug = $formData['consultor'] ?? null;
        $micrositeAgent = is_string($slug) && $slug !== ''
            ? \App\Models\User::where('microsite_slug', $slug)->first()
            : null;
        if (array_key_exists('consultor', $formData)) {
            unset($formData['consultor']);
            $simulation->form_data = $formData;
        }

        return Inertia::render('Simulations/View', [
            'simulation' => $simulation,
            'micrositeConsultorName' => $micrositeAgent?->name,
            'micrositeConsultorActive' => (bool) $micrositeAgent?->hasLiveMicrosite(),
        ]);
    }

    /**
     * "Deseja ser contactado?" — answered by the client straight after a public
     * simulation, with no login (LF-100143).
     *
     * Ownership is proved by the simulation's own public_token, the same way
     * publico/docs/{token}, publico/escolha/{token} and publico/rgpd/{token}
     * do it: the token is the URL segment and the record is re-resolved from
     * it on every mutation. Before, the route took the row id and the body was
     * `Simulation::findOrFail($id)` — no token, no ownership, not even scoped
     * to is_public — so walking sequential ids flipped wants_contact on any
     * simulation, and every false->true flip fired a lead_wants_contact staff
     * email. Forged lead alerts, and staff phoning people who never asked.
     *
     * Setting it back to FALSE stays allowed: only the token holder gets here
     * now, and "Não, obrigado" is the modal's other button.
     */
    public function updateContactPreference(Request $request, string $token)
    {
        // LF-100257 — desde que o contacto saiu do formulário (só aparece na
        // caixa «contacte-me» pós-resultados), é aqui que ele chega: email
        // e/ou telefone mais o consentimento de marketing. Simulações antigas
        // já trazem contacto do passo 1 — nesse caso só o booleano muda.
        $data = $request->validate([
            'wants_contact' => 'required|boolean',
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'marketing_consent' => ['nullable', 'boolean'],
        ]);

        $simulation = Simulation::where('public_token', $token)
            ->where('is_public', true)
            ->firstOrFail();

        $email = isset($data['email']) && trim((string) $data['email']) !== ''
            ? Str::lower(trim((string) $data['email']))
            : null;
        $phone = isset($data['phone']) && trim((string) $data['phone']) !== ''
            ? trim((string) $data['phone'])
            : null;

        if ($data['wants_contact'] && !$email && !$phone && !$simulation->email && !$simulation->phone) {
            return response()->json([
                'success' => false,
                'error' => 'Indique um email ou um telefone para podermos contactar.',
            ], 422);
        }

        $oldWantsContact = $simulation->wants_contact;

        // O consentimento e a lead só se tocam quando chega contacto NOVO
        // neste pedido. Simulações legadas (contacto do passo 1) mantêm o
        // comportamento anterior: só o booleano muda, sem reescrever o
        // registo de consentimento — um «sim» sem email novo não pode
        // fabricar uma recusa.
        //
        // Dois cliques rápidos no «Confirmar» (ou retry de rede) corriam em
        // paralelo e ambos viam lead_id a null — duas leads gémeas. O lock
        // de linha serializa-os: o segundo já encontra a lead do primeiro.
        $lead = null;
        // LF-100637 — vem da linha: o pedido sem contacto novo também a lê.
        $contactsUnconfirmed = $simulation->unconfirmed_lead_id !== null;
        if ($data['wants_contact'] && ($email || $phone)) {
            $lead = DB::transaction(function () use ($simulation, $email, $phone, $data) {
                $fresh = Simulation::whereKey($simulation->id)->lockForUpdate()->firstOrFail();
                // LF-100637 — repetir o pedido com os mesmos contactos não acrescenta
                // uma segunda entrada à cronologia da lead, enquanto ela estiver
                // aberta; fechada (ou convertida), o pedido segue a captura normal.
                $repeated = $fresh->unconfirmed_lead_id !== null
                    && Lead::whereKey($fresh->unconfirmed_lead_id)->whereNotIn('status', ['ganho', 'perdido'])->whereNull('proposal_id')->exists()
                    && Str::lower((string) ($email ?? $fresh->email)) === Str::lower((string) $fresh->email)
                    && Lead::normalisePhone($phone ?? $fresh->phone) === Lead::normalisePhone($fresh->phone);
                $fresh->forceFill([
                    'email' => $email ?? $fresh->email,
                    'phone' => $phone ?? $fresh->phone,
                    'wants_contact' => true,
                ])->save();

                \App\Models\MarketingConsent::record(
                    \App\Models\MarketingConsent::SOURCE_SIMULATOR,
                    $fresh->email,
                    (bool) ($data['marketing_consent'] ?? false),
                    $fresh,
                );

                // A lead nasce aqui quando ainda não existe (fluxo novo: o
                // quote correu sem contacto) — espelha o que saveSimulation()
                // fazia no passo 1. Sem contacto continua a não haver lead.
                $lead = $repeated ? null : ((!$fresh->lead_id && ($fresh->email || $fresh->phone))
                    ? $this->captureSimulationLead($fresh, $fresh->email, $fresh->phone)
                    : $fresh->lead);

                // A cópia para $simulation vem DEPOIS de a lead ficar gravada:
                // copiada antes, levava lead_id a null e o resto do pedido
                // (nota «Pediu para ser contactado», aviso ao consultor) não
                // via a lead criada pelo modal.
                $simulation->setRawAttributes($fresh->getAttributes(), true);
                // LF-100637 — o resto do pedido (nota, aviso ao consultor) não
                // toca na lead de outra pessoa; o aviso abaixo segue com a marca.
                $simulation->setRelation('lead', $lead?->captureContactsUnconfirmed ? null : $lead);

                return $lead;
            });
            // LF-100369 D13 — o aviso geral «Nova Lead Criada» só quando a
            // lead NASCEU neste pedido: fundida numa lead já aberta (dedupe
            // por email/telefone) não é uma lead nova. E quem vai receber o
            // «Cliente quer ser contactado» deste mesmo pedido (abaixo) não
            // recebe também o «Nova Lead»: um pedido, uma notificação por
            // pessoa. Os destinatários de cada tipo não mudam.
            // LF-100637 — at most one "unconfirmed" alert per lead per hour. That
            // flagged alert is the only one an unconfirmed request sends: it reaches
            // the usual recipients, and the unflagged "wants contact" stays out.
            $contactsUnconfirmed = $simulation->unconfirmed_lead_id !== null;
            if ($lead && (! $contactsUnconfirmed || LeadCaptureService::claimUnconfirmedAlert($lead))) {
                $alert = [
                    'simulation_type' => $simulation->simulation_type,
                    'email' => $simulation->email,
                    'phone' => $simulation->phone,
                    'premium_total' => $simulation->premium_total,
                    'capital' => $simulation->capital,
                    'detail_url' => route('leads.show', $lead->id),
                    'contacts_unconfirmed' => $lead->captureContactsUnconfirmed,
                ];
                $assignee = $this->leadAssignee($lead);
                $wantsContactFollows = ! $oldWantsContact && ! $contactsUnconfirmed;
                $skip = [];
                if ($wantsContactFollows) {
                    $wantsAssigneeId = $lead->assigned_consultant_id;
                    $skip = \App\Services\EmailNotificationService::recipientKeys('lead_wants_contact', $simulation, $wantsAssigneeId);
                    if ($wantsAssigneeId) {
                        $skip[] = 'user:' . $wantsAssigneeId;
                    }
                }
                // M2 (André): lead aberta sem consultor também leva o aviso geral.
                if ($lead->wasRecentlyCreated || ! $assignee) {
                    \App\Services\EmailNotificationService::send('new_lead_created', $alert, $simulation, null, $assignee?->id, $skip);
                }
                try {
                    if (! ($assignee && in_array('user:' . $assignee->id, $skip, true))) {
                        $this->notifyLeadAssignee($assignee, new \App\Notifications\NewLeadCreatedNotification($alert, $simulation), 'new_lead_created');
                    }
                } catch (\Throwable $e) {
                    Log::warning('Failed to send new lead notification: ' . $e->getMessage());
                }
            }
        }

        // Fora da transação (flip legado, «não»): só o booleano muda. No
        // caminho transacionado já vem a true sincronizado — regravar é
        // inócuo e mantém um só ponto de escrita.
        $simulation->wants_contact = $data['wants_contact'];
        $simulation->save();

        // Send email notification if wants_contact changed to true
        if (!$oldWantsContact && $simulation->wants_contact && ! $contactsUnconfirmed) {
            // LF-100249 — the request lands on the lead as well, where the team
            // works it.
            try {
                $simulation->lead?->logActivity(
                    'note',
                    null,
                    'Pediu para ser contactado após a simulação de ' . $this->simulationTypeLabel($simulation->simulation_type) . '.',
                    // LF-100313 — a origem é a da lead (microsite ou centro).
                    ['source' => $simulation->lead?->source ?? 'centro_lf', 'simulation_id' => $simulation->id],
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to note the contact request on the lead: ' . $e->getMessage(), [
                    'simulation_id' => $simulation->id,
                ]);
            }

            try {
                $alert = [
                    'simulation_type' => $simulation->simulation_type,
                    'email' => $simulation->email,
                    'phone' => $simulation->phone,
                    'premium_total' => $simulation->premium_total,
                    'capital' => $simulation->capital,
                ];
                $lead = $simulation->lead;
                $assignee = $lead && $lead->assigned_consultant_id
                    ? \App\Models\User::find($lead->assigned_consultant_id)
                    : null;
                \App\Services\EmailNotificationService::send('lead_wants_contact', $alert, $simulation, null, $assignee?->id);
                $this->notifyLeadAssignee($assignee, new \App\Notifications\LeadWantsContactNotification($alert, $simulation), 'lead_wants_contact');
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
