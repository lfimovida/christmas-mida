<?php

namespace App\Http\Controllers;

use App\Models\CreditSimulationLead;
use App\Models\GeneralSetting;
use App\Services\CreditSimulatorService;
use App\Services\CreditSimulatorSettings;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Inertia;

// LF-264 — simulador de crédito genérico.
//
// Duas superfícies sobre o mesmo motor (CreditSimulatorService):
//  - Pública  (/simular-credito): lead ANTES dos resultados. O POST guarda o
//    lead + inputs em sessão e só a página de resultados calcula/mostra os
//    cenários — sem lead em sessão, os resultados não existem.
//  - Privada  (/simulador-credito): sem captura de lead; POST JSON devolve os
//    cenários (mesmo padrão dos restantes simuladores internos).
//
// Auto-contido: nada aqui escreve em proposals nem em mapas de simulação.
class CreditSimulatorController extends Controller
{
    private const SESSION_KEY = 'credit_simulator_public';

    /** Idade máxima aceite numa data de nascimento (limite inferior sensato). */
    private const MAX_AGE_YEARS = 100;

    /** Campo-armadilha do formulário público (invisível para pessoas). */
    private const HONEYPOT_FIELD = 'website';

    /**
     * Quanto tempo uma cotação FALHADA fica em sessão antes de valer a pena
     * tentar outra vez. Curto de propósito: é o suficiente para um refresh em
     * cadeia não chegar ao segurador (B-1), e curto que baste para uma falha
     * transitória não sobreviver à paciência de quem está à espera.
     */
    private const QUOTE_FAILURE_TTL_SECONDS = 120;

    /**
     * A REDAÇÃO EXATA mostrada ao lado da caixa de marketing. Vive aqui, é
     * enviada para o React que a desenha, e é a mesma string que fica no
     * registo de consentimentos — a prova do que a pessoa leu não pode
     * depender de alguém se lembrar de sincronizar dois ficheiros.
     */
    public const MARKETING_CONSENT_TEXT = 'Aceito receber comunicações comerciais da Liberdade Financeira (opcional).';

    /**
     * `source` das linhas deste simulador no registo canónico (#195).
     *
     * H-D — é EXATAMENTE `MarketingConsent::SOURCE_SIMULATOR` do #195/#209.
     * Escrevíamos 'credit_simulator', que não é nenhum dos valores que o
     * registo conhece: as linhas do simulador ficavam fora de todos os filtros
     * por origem do backoffice de consentimentos.
     */
    public const MARKETING_CONSENT_SOURCE = 'simulator';

    /**
     * O modelo canónico dos consentimentos, referido pelo NOME porque a classe
     * só chega com o #195/#209. Ver recordMarketingConsent().
     */
    private const MARKETING_CONSENT_MODEL = 'App\\Models\\MarketingConsent';

    public function __construct()
    {
        // LF-264 (A1/A2/A3) — a fonte de verdade dos valores regulatórios é a
        // base de dados; isto puxa-os para a config do pedido, deixando o
        // motor (CreditSimulatorService) a ler config como sempre leu.
        CreditSimulatorSettings::apply();
    }

    // ---------------------------------------------------------------- público

    public function publicShow()
    {
        if ($paused = $this->publicPausedResponse()) {
            return $paused;
        }

        return Inertia::render('Public/SimularCredito', [
            'creditDisclosure' => $this->creditDisclosure(),
            'limits' => $this->simulationLimits(),
            'marketingConsentText' => self::MARKETING_CONSENT_TEXT,
        ]);
    }

    public function publicStore(Request $request)
    {
        // Desligado = nenhum lead é criado. A verificação vem ANTES da
        // validação: com a página pública em pausa não se escreve nada, nem
        // sequer se responde 422 a quem submeta um formulário já aberto.
        if ($this->publicPausedResponse()) {
            return redirect()->route('credit-simulator.public');
        }

        // Só normalizar o que JÁ É texto. Isto corre antes da validação, sobre
        // input cru de uma rota pública sem autenticação: com `client_email[]=x`
        // o valor é um array, é truthy, e o `Str::lower()` rebentava com um
        // TypeError do `mb_strtolower()` — 500 em vez do 422 que a validação
        // daria a seguir. Deixando o array passar intacto, é a regra `string`
        // que o rejeita, como deve ser.
        $email = $request->input('client_email');
        $request->merge(['client_email' => is_string($email) ? Str::lower($email) : $email]);
        $validated = $request->validate([
            'client_name' => 'required|string|max:255',
            'client_email' => 'required|string|email|max:255',
            'client_phone' => 'required|string|max:255',
            // "accepted" e não "boolean": sem RGPD e política de privacidade
            // aceites não há lead nem resultados.
            'data_consent' => 'accepted',
            'privacy_consent' => 'accepted',
            'marketing_consent' => 'sometimes|boolean',
            // M-7 — honeypot. O campo é invisível e não focável no formulário;
            // só um robô que preenche tudo lhe toca. "prohibited" falha assim
            // que venha preenchido, antes de qualquer escrita.
            self::HONEYPOT_FIELD => 'prohibited',
        ] + $this->simulationRules($request), $this->simulationMessages());

        $attributes = [
            'name' => $validated['client_name'],
            'email' => $validated['client_email'],
            'phone' => $validated['client_phone'],
            'data_consent' => true,
            'privacy_consent' => true,
            'marketing_consent' => (bool) ($validated['marketing_consent'] ?? false),
            'loan_amount' => $validated['loan_amount'],
            'acquisition_value' => $validated['acquisition_value'] ?? null,
            'term_years' => $validated['term_years'],
            'birth_date_1' => $validated['birth_date_1'],
            'birth_date_2' => $validated['birth_date_2'] ?? null,
        ];

        // M-7 — dedupe. Quem carrega duas vezes no botão, ou volta atrás para
        // corrigir o prazo, é a MESMA pessoa: dentro da janela reaproveitamos o
        // lead (email + telefone) e atualizamo-lo com a simulação mais recente,
        // em vez de encher a tabela de linhas iguais.
        $lead = $this->recentLeadFor($validated['client_email'], $validated['client_phone']);
        // O estado de consentimento ANTES desta submissão — tem de ser lido
        // antes do fill(), que já o substitui. `null` = não havia lead.
        $previousConsent = $lead ? (bool) $lead->marketing_consent : null;

        if ($lead) {
            $lead->fill($attributes)->save();
        } else {
            $lead = CreditSimulationLead::create($attributes);
            // LF-1131 — só as leads NOVAS avisam. A atualização dentro da
            // janela de dedupe é a mesma pessoa a corrigir a simulação: mandar
            // outro email por cada carregar do botão treinava a equipa a
            // ignorá-los. Mesmo padrão do new_funding_proposal
            // (FinanciamentoController) — gated pelas Definições de Email e
            // best effort: um email que falha nunca parte a submissão pública.
            $this->notifyNewLead($lead);
        }

        // Só se regista uma ALTERAÇÃO de estado. Sem isto, quem volta atrás
        // para corrigir o prazo cinco vezes em meia hora ficava com 1 lead e 5
        // linhas em marketing_consents, todas iguais: quem responde a um
        // pedido de cancelamento passa a ter de as ler todas para descobrir
        // que dizem o mesmo, e o registo perde valor probatório por ruído. O
        // que tem de ficar gravado é cada transição (deu / retirou), e essa
        // continua a ficar — incluindo a retirada dentro da janela de dedupe.
        $consented = (bool) $attributes['marketing_consent'];
        if ($previousConsent === null || $previousConsent !== $consented) {
            $this->recordMarketingConsent($lead, $consented);
        }

        session([self::SESSION_KEY => [
            'lead_id' => $lead->id,
            'inputs' => $this->simulationInputs($validated),
        ]]);

        return redirect()->route('credit-simulator.public.results');
    }

    public function publicResults(CreditSimulatorService $simulator, RealVidaHabitacaoSimulator $insurer)
    {
        if ($paused = $this->publicPausedResponse()) {
            return $paused;
        }

        $state = session(self::SESSION_KEY);
        if (! $state || empty($state['lead_id'])) {
            // Resultados só DEPOIS do lead — acesso direto volta ao formulário.
            return redirect()->route('credit-simulator.public');
        }

        // B-1 — a sessão guarda o RESULTADO de cada cotação, sucesso OU falha
        // (false = "já tentámos e não há"). Antes só o sucesso ficava guardado,
        // por isso cada refresh com o segurador em baixo voltava a abrir um
        // SOAP síncrono de 12 s por cenário. Agora um refresh nunca chama o
        // segurador, tenha a cotação corrido bem ou mal.
        $quotesKey = $this->quotesKey($state['inputs']);
        $cached = ($state['quotes_key'] ?? null) === $quotesKey ? ($state['quotes'] ?? []) : [];

        // Mas as falhas não ficam guardadas PARA SEMPRE. Uma só falha marca os
        // quatro cenários (o quoteScenarios corta a direito à primeira), e como
        // o refresh nunca repetia a chamada, um timeout de um segundo fixava
        // "indicativo indisponível" até a pessoa mudar um input — coisa que ela
        // não tem razão nenhuma para adivinhar. Passada a janela abaixo, as
        // falhas caem e voltam a ser tentadas; os sucessos ficam. O B-1
        // mantém-se inteiro dentro da janela, que é o que ele existe para
        // proteger.
        $failedAt = $state['quotes_failed_at'] ?? null;
        if ($failedAt !== null && now()->timestamp - $failedAt >= self::QUOTE_FAILURE_TTL_SECONDS) {
            $cached = array_filter($cached, fn ($quote) => $quote !== false);
        }

        $result = $this->runSimulation($simulator, $insurer, $state['inputs'], $cached);

        if ($result['quotes'] !== $cached || ($state['quotes_key'] ?? null) !== $quotesKey) {
            $state['quotes_key'] = $quotesKey;
            $state['quotes'] = $result['quotes'];
            $state['quotes_failed_at'] = in_array(false, $result['quotes'], true) ? now()->timestamp : null;
            session([self::SESSION_KEY => $state]);
        }

        return Inertia::render('Public/SimularCreditoResultados', [
            'inputs' => $state['inputs'],
            'scenarios' => $result['scenarios'],
            'insuranceUnavailable' => $result['insurance_unavailable'],
            'creditDisclosure' => $this->creditDisclosure(),
            // A vista "Custo total da operação" é escondível SÓ aqui (decisão
            // do Francisco 29/08); o simulador interno mostra-a sempre.
            'display' => CreditSimulatorSettings::display(public: true),
        ]);
    }

    // ---------------------------------------------------------------- privado

    public function internalShow(Request $request)
    {
        // Pré-preenchível por query string (ex.: link enviado por um colega:
        // /simulador-credito?loan_amount=180000&term_years=30).
        $prefill = $request->only([
            'loan_amount', 'acquisition_value', 'term_years', 'birth_date_1', 'birth_date_2',
        ]);

        return Inertia::render('Simulate/CreditSimulator', [
            'prefill' => $prefill,
            'limits' => $this->simulationLimits(),
            'display' => CreditSimulatorSettings::display(public: false),
        ]);
    }

    public function internalSimulate(Request $request, CreditSimulatorService $simulator, RealVidaHabitacaoSimulator $insurer)
    {
        $validated = $request->validate($this->simulationRules($request, includeIncome: true), $this->simulationMessages());

        $result = $this->runSimulation($simulator, $insurer, $this->simulationInputs($validated));

        return response()->json([
            'scenarios' => $result['scenarios'],
            'insurance_unavailable' => $result['insurance_unavailable'],
        ]);
    }

    // ---------------------------------------------------------------- interno

    /**
     * O interruptor geral da página pública (`simulador_publico_ativo`).
     *
     * Desligado, as rotas públicas respondem com uma página em português a
     * dizer que o simulador está temporariamente indisponível, com o caminho
     * para a equipa — nunca um 404, que diria ao visitante (e ao Google) que a
     * página não existe. O simulador INTERNO não passa por aqui: a equipa não
     * perde a ferramenta por a página pública estar em pausa.
     *
     * Devolve `null` quando o simulador está ligado (o caso normal).
     */
    private function publicPausedResponse()
    {
        if (config('credit_simulator.simulador_publico_ativo', true)) {
            return null;
        }

        return Inertia::render('Public/SimuladorIndisponivel', [
            'creditDisclosure' => $this->creditDisclosure(),
        ]);
    }

    private function simulationRules(Request $request, bool $includeIncome = false): array
    {
        $oldestBirthDate = now()->subYears(self::MAX_AGE_YEARS)->format('Y-m-d');
        // M-E — o piso do crédito à habitação. Ver config/credit_simulator.php.
        $minLoan = (float) config('credit_simulator.min_loan_amount', 25000);
        $minTerm = max(1, (int) config('credit_simulator.min_term_years', 5));
        $maxAgeAtPayoff = (int) config('credit_simulator.max_age_at_payoff', 75);

        $rules = [
            'loan_amount' => [
                'required', 'numeric', 'min:'.$minLoan, 'max:99999999',
                // Um empréstimo maior do que o imóvel não é financiável e faz o
                // IMT/Selo de aquisição contradizer o capital apresentado.
                function ($attribute, $value, $fail) use ($request) {
                    $acquisition = $request->input('acquisition_value');
                    if ($acquisition === null || $acquisition === '' || ! is_numeric($acquisition)) {
                        return;
                    }
                    if ((float) $acquisition > 0 && (float) $value > (float) $acquisition) {
                        $fail('O montante do empréstimo não pode ser superior ao valor de aquisição.');
                    }
                },
            ],
            'acquisition_value' => 'nullable|numeric|min:0|max:99999999',
            // LF-14 — tipo de financiamento (aquisição por defeito). Governa se
            // há IMT/Selo da aquisição — ver CreditSimulatorService.
            'financing_type' => ['nullable', 'string', 'in:'.implode(',', CreditSimulatorService::financingTypes())],
            'term_years' => [
                'required', 'integer', 'min:'.$minTerm, 'max:'.RealVidaHabitacaoSimulator::MAX_TERM_YEARS,
                // LF-14 — idade limite: o crédito tem de estar pago aos 75 (o
                // prazo máximo sai da idade do proponente mais velho). Datas
                // inválidas/ausentes não fazem falhar aqui — a regra própria da
                // data trata disso.
                function ($attribute, $value, $fail) use ($request, $maxAgeAtPayoff) {
                    $maxByAge = CreditSimulatorService::maxTermYearsByAge(
                        [$request->input('birth_date_1'), $request->input('birth_date_2')],
                        $maxAgeAtPayoff,
                        RealVidaHabitacaoSimulator::MAX_TERM_YEARS
                    );
                    if ((int) $value > $maxByAge) {
                        $fail(sprintf(
                            'Com a idade indicada, o prazo máximo é de %d anos: o crédito tem de estar pago aos %d anos.',
                            $maxByAge,
                            $maxAgeAtPayoff
                        ));
                    }
                },
            ],
            // Limite inferior: sem ele passavam datas absurdas (1800) que só o
            // segurador recusaria, depois de um SOAP de 12 s.
            'birth_date_1' => 'required|date|before:today|after_or_equal:'.$oldestBirthDate,
            'birth_date_2' => 'nullable|date|before:today|after_or_equal:'.$oldestBirthDate,
        ];

        // LF-14 — rendimento por tomador só no simulador INTERNO (a taxa de
        // esforço é uma ferramenta da GC; no público é dado sensível). Opcional:
        // sem rendimento, a simulação corre na mesma, só sem taxa de esforço.
        if ($includeIncome) {
            $rules['income_1'] = 'nullable|numeric|min:0|max:99999999';
            $rules['income_2'] = 'nullable|numeric|min:0|max:99999999';
        }

        return $rules;
    }

    private function simulationInputs(array $validated): array
    {
        $income = function (string $key) use ($validated): ?float {
            return isset($validated[$key]) && $validated[$key] !== null && $validated[$key] !== ''
                ? (float) $validated[$key]
                : null;
        };

        return [
            'loan_amount' => (float) $validated['loan_amount'],
            'acquisition_value' => isset($validated['acquisition_value']) && $validated['acquisition_value'] !== null
                ? (float) $validated['acquisition_value']
                : null,
            // LF-14 — tipo de financiamento (aquisição por defeito) e rendimento
            // por tomador (só o interno os envia; no público ficam null).
            'financing_type' => $validated['financing_type'] ?? CreditSimulatorService::FINANCING_ACQUISITION,
            'income_1' => $income('income_1'),
            'income_2' => $income('income_2'),
            'term_years' => (int) $validated['term_years'],
            'birth_date_1' => $validated['birth_date_1'],
            'birth_date_2' => $validated['birth_date_2'] ?? null,
        ];
    }

    /**
     * M-E — mensagens em português para os pisos. Sem elas o utilizador via a
     * mensagem genérica do Laravel, que explica o número mas não a razão.
     */
    private function simulationMessages(): array
    {
        $minLoan = (float) config('credit_simulator.min_loan_amount', 25000);
        $minTerm = max(1, (int) config('credit_simulator.min_term_years', 5));

        return [
            'loan_amount.min' => sprintf(
                'Este simulador é de crédito à habitação: o montante mínimo é de %s €. Para valores mais baixos, fale connosco.',
                number_format($minLoan, 0, ',', '.')
            ),
            'term_years.min' => sprintf(
                'Este simulador é de crédito à habitação: o prazo mínimo é de %d anos. Para prazos mais curtos, fale connosco.',
                $minTerm
            ),
        ];
    }

    /** Limites partilhados com o formulário (React) — uma só definição. */
    private function simulationLimits(): array
    {
        return [
            'minLoanAmount' => (float) config('credit_simulator.min_loan_amount', 25000),
            'minTermYears' => max(1, (int) config('credit_simulator.min_term_years', 5)),
            'maxTermYears' => RealVidaHabitacaoSimulator::MAX_TERM_YEARS,
            'minBirthDate' => now()->subYears(self::MAX_AGE_YEARS)->format('Y-m-d'),
            'maxBirthDate' => now()->subDay()->format('Y-m-d'),
            // LF-14 — o frontend usa a idade limite para calcular o prazo máximo
            // a partir das datas de nascimento, e o limite de esforço para o
            // aviso. Os tipos de financiamento e os seus rótulos vivem no
            // servidor (uma só fonte de verdade com a validação).
            'maxAgeAtPayoff' => (int) config('credit_simulator.max_age_at_payoff', 75),
            'maxEffortRatePct' => (float) config('credit_simulator.max_effort_rate_pct', 45),
            'financingTypes' => [
                ['value' => CreditSimulatorService::FINANCING_ACQUISITION, 'label' => 'Aquisição'],
                ['value' => CreditSimulatorService::FINANCING_TRANSFER, 'label' => 'Transferência (mudança de banco)'],
                ['value' => CreditSimulatorService::FINANCING_MEASURE_100, 'label' => 'Medida 100%'],
            ],
        ];
    }

    /**
     * O lead recente com o mesmo email E telefone, dentro da janela de dedupe.
     */
    private function recentLeadFor(string $email, string $phone): ?CreditSimulationLead
    {
        $minutes = (int) config('credit_simulator.lead_dedupe_minutes', 30);
        if ($minutes <= 0) {
            return null;
        }

        return CreditSimulationLead::where('email', $email)
            ->where('phone', $phone)
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->latest('id')
            ->first();
    }

    /**
     * LF-1131 — aviso interno de lead nova, gated pelas Definições de Email
     * (EmailNotificationSetting): com o tipo desligado, não sai nada.
     *
     * Best effort, como manda o EmailNotificationService: qualquer falha é
     * registada e engolida — a pessoa do outro lado tem de ver os resultados
     * dela, aconteça o que acontecer ao email.
     */
    private function notifyNewLead(CreditSimulationLead $lead): void
    {
        try {
            \App\Services\EmailNotificationService::send('new_credit_simulation_lead', [
                'lead_id' => $lead->id,
                'lead_name' => $lead->name,
                'lead_email' => $lead->email,
                'lead_phone' => $lead->phone,
                'loan_amount' => $lead->loan_amount,
                'acquisition_value' => $lead->acquisition_value,
                'term_years' => $lead->term_years,
                'marketing_consent' => (bool) $lead->marketing_consent,
                'detail_url' => route('admin.credit-leads.show', $lead->id),
            ], $lead);
        } catch (\Exception $e) {
            Log::warning('Failed to send new credit simulation lead notification: ' . $e->getMessage());
        }
    }

    /**
     * A4 — o consentimento de marketing vai também para o registo canónico.
     *
     * `credit_simulation_leads.marketing_consent` continua a existir (é o que a
     * equipa vê ao trabalhar o lead), mas quem responde a um pedido de
     * cancelamento de subscrição pergunta a UMA tabela: `marketing_consents`.
     * Sem esta linha, as pessoas que passam pelo simulador ficavam invisíveis
     * ao fluxo de retirada de consentimento (#209).
     *
     * H-D — ESCREVE-SE PELO MODELO, não pelo query builder.
     *
     * A versão anterior fazia `DB::table('marketing_consents')->insert()` para
     * poder gravar a nossa redação. Custava tudo o resto: o #209 põe o duplo
     * opt-in nos eventos do modelo (`creating` gera o token de confirmação e o
     * de cancelamento de subscrição, `created` envia o email de confirmação
     * pelo EmailNotificationService) e `isActive()` exige `confirmed_at`. Um
     * insert pelo builder não dispara evento nenhum: a linha nascia sem tokens,
     * sem email de confirmação e com `confirmed_at` a NULL para sempre — ou
     * seja, permanentemente inativa, sem forma de a pessoa confirmar E sem
     * token de cancelamento de subscrição. Assim que o #209 aterrasse, o
     * objetivo do A4 ficava invertido: os consentimentos do simulador eram os
     * únicos que nunca chegariam a valer.
     *
     * A redação continua a ser a nossa: `record()` do #195/#209 grava sempre
     * `MarketingConsent::CONSENT_TEXT` e não aceita a redação como argumento —
     * e alterar essa assinatura daqui criaria um conflito no ficheiro que os
     * dois PRs já adicionam. Por isso instancia-se o modelo e preenche-se
     * `consent_text` com a redação efetivamente mostrada nesta página, que é o
     * que dá valor probatório ao registo. Todos os campos usados estão no
     * `$fillable` do #195 e do #209.
     *
     * As guardas ficam: a tabela chega no #195 e a classe no #195/#209, e até
     * lá o simulador não pode partir — degrada para "só as colunas do lead",
     * com registo em log. Se um dia a tabela existir sem a classe, ainda assim
     * se grava a linha pelo builder, que é melhor do que perder o registo.
     *
     * H-D (2) — E ESSE BUILDER GERA OS TOKENS À MÃO.
     *
     * A janela em que o builder corre é estreita mas real: a tabela chega numa
     * migração (#195/#209) e a classe chega no código (#209), e em produção as
     * migrações são aplicadas à mão. Se a migração passar à frente do deploy do
     * modelo, TODOS os opt-ins do simulador nessa janela nasciam sem token
     * nenhum — não confirmáveis, não canceláveis, permanentemente inertes, e
     * com um `Log::info` como única pista. Era o H-D outra vez, adiado em vez de
     * resolvido.
     *
     * Por isso o caminho de recurso replica o `creating` do #209: gera os
     * MESMOS dois tokens, na mesma coluna, com a mesma forma (`Str::random(64)`)
     * e a mesma garantia de unicidade (sorteia até nenhuma linha ter aquele
     * valor naquela coluna). Só as recusas continuam sem tokens, como no #209.
     * O que se perde passa a ser APENAS o email de confirmação — e esse
     * recupera-se depois (`marketing:backfill-consent-tokens --send`). O que NÃO
     * se pode perder é o token de cancelamento de subscrição: é a peça com peso
     * legal, a resposta a um pedido de remoção.
     *
     * As colunas do duplo opt-in podem ainda não existir: o #195 sozinho cria a
     * tabela SEM elas e é o #209 que as acrescenta. Nessa forma intermédia
     * grava-se o que a tabela aceita (perder a linha inteira seria pior) e o
     * aviso diz o que falta; o comando de reparação completa-a depois.
     *
     * As recusas também são gravadas: valem como lista de supressão, tal como
     * no #195 — assim uma submissão posterior não pode ser lida como um
     * opt-in que nunca foi dado. (Uma recusa nasce com `consented = false`, e o
     * `booted()` do #209 não lhe gera token nem lhe manda email — como deve ser.)
     *
     * Quem chama isto só o faz quando o estado MUDA (ver publicStore): o
     * registo é de transições, não de submissões. As duas correções somam-se e
     * nenhuma é dispensável — a transição decide SE se escreve (LF-1131), o
     * modelo decide COMO se escreve (H-D, LF-264).
     */
    private function recordMarketingConsent(CreditSimulationLead $lead, bool $consented): void
    {
        try {
            if (! Schema::hasTable('marketing_consents')) {
                Log::info('Simulador de crédito: registo de consentimentos ausente (#195 por mergar) — consentimento fica nas colunas do lead.', [
                    'lead_id' => $lead->id,
                    'consentiu' => $consented,
                ]);

                return;
            }

            $attributes = [
                'email' => $lead->email,
                'name' => $lead->name,
                'source' => $this->marketingConsentSource(),
                'consented' => $consented,
                'consented_at' => $consented ? now() : null,
                'consent_text' => self::MARKETING_CONSENT_TEXT,
                'ip_address' => request()->ip(),
                'user_agent' => Str::limit((string) request()->userAgent(), 500, ''),
                'consentable_type' => $lead->getMorphClass(),
                'consentable_id' => $lead->getKey(),
            ];

            $model = self::MARKETING_CONSENT_MODEL;

            if (class_exists($model)) {
                $consent = new $model;
                $consent->fill($attributes);
                $consent->save();

                return;
            }

            // Caminho de recurso: a tabela existe, a classe não. Gera-se aqui o
            // que o `creating` do #209 geraria, para a linha nascer reparável em
            // vez de morta.
            $tokens = $this->fallbackOptInTokens($consented);
            $missing = $consented
                ? array_values(array_diff(['token', 'unsubscribe_token'], array_keys($tokens)))
                : [];

            Log::warning(
                'Simulador de crédito: a tabela marketing_consents existe mas a classe App\Models\MarketingConsent NÃO — '
                .'a linha foi gravada pelo query builder, com os tokens gerados à mão e SEM o email de duplo opt-in. '
                .'Causa provável: a migração do #195/#209 foi aplicada antes de o código do #209 ter sido publicado. '
                .'Ação: publicar o código do #209 e correr `php artisan marketing:backfill-consent-tokens --send` '
                .'para completar as linhas gravadas nesta janela.',
                [
                    'lead_id' => $lead->id,
                    'consentiu' => $consented,
                    'tokens_gerados' => array_keys($tokens),
                    'colunas_em_falta' => $missing,
                ]
            );

            DB::table('marketing_consents')->insert($attributes + $tokens + [
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // Nunca partir a submissão por causa do registo: um lead que chega
            // sem a linha de consentimento recupera-se, um lead que nunca
            // chega não.
            Log::error('Simulador de crédito: falha ao registar o consentimento de marketing', [
                'lead_id' => $lead->id,
                'motivo' => self::logSafe($e->getMessage()),
            ]);
        }
    }

    /**
     * Os tokens que o `creating` do #209 poria nesta linha, gerados aqui porque
     * no caminho de recurso não há modelo para os pôr.
     *
     * Espelha o `booted()` do #209 nas três coisas que contam:
     *  - QUANDO: só um opt-in os recebe. Uma recusa nasce sem tokens (não há
     *    nada a confirmar nem a cancelar) — como no #209.
     *  - QUAIS: `token` (confirmação) e `unsubscribe_token` (cancelamento),
     *    separados de propósito, para um scanner que siga o link de confirmação
     *    não gastar também o de cancelamento.
     *  - QUE FORMA: `Str::random(64)`, único na coluna.
     *
     * Uma coluna que ainda não exista é simplesmente omitida — ver
     * recordMarketingConsent().
     *
     * @return array<string, string>
     */
    private function fallbackOptInTokens(bool $consented): array
    {
        if (! $consented) {
            return [];
        }

        $tokens = [];

        foreach (['token', 'unsubscribe_token'] as $column) {
            if (Schema::hasColumn('marketing_consents', $column)) {
                $tokens[$column] = self::freshMarketingConsentToken($column);
            }
        }

        return $tokens;
    }

    /**
     * O `MarketingConsent::freshToken()` do #209 sem o modelo: sorteia até o
     * valor não existir naquela coluna. A coluna é única na base de dados, por
     * isso isto é conveniência (evitar a exceção), não a garantia.
     */
    private static function freshMarketingConsentToken(string $column): string
    {
        do {
            $token = Str::random(64);
        } while (DB::table('marketing_consents')->where($column, $token)->exists());

        return $token;
    }

    /**
     * Corre o motor: cota o seguro de vida no nosso simulador (RealVida) e
     * constrói os cenários. A cotação degrada graciosamente — SOAP em baixo ou
     * recusa do segurador nunca impedem a simulação, a linha fica "indicativo
     * indisponível".
     *
     * Sem PII para além do necessário à cotação (datas de nascimento + capital
     * + prazo); nenhum dado do cliente passa por IA.
     *
     * @param  array<string, float|false>  $cached  cotações já resolvidas (sessão)
     * @return array{scenarios: array, insurance_unavailable: bool, quotes: array<string, float|false>}
     */
    private function runSimulation(CreditSimulatorService $simulator, RealVidaHabitacaoSimulator $insurer, array $inputs, array $cached = []): array
    {
        $quotes = $this->quoteScenarios($insurer, $inputs, $cached);
        $premiums = array_filter($quotes, fn ($v) => $v !== false);

        // LF-14 — rendimento mensal dos tomadores (soma dos que vierem). null no
        // público, onde não se pede rendimento → sem taxa de esforço.
        $income = array_sum(array_filter([$inputs['income_1'] ?? null, $inputs['income_2'] ?? null]));
        $monthlyIncome = $income > 0 ? (float) $income : null;

        return [
            'scenarios' => $simulator->buildScenarios(
                $inputs['loan_amount'],
                $inputs['acquisition_value'],
                $inputs['term_years'],
                $premiums,
                $inputs['financing_type'] ?? CreditSimulatorService::FINANCING_ACQUISITION,
                $monthlyIncome
            ),
            'insurance_unavailable' => $premiums === [],
            'quotes' => $quotes,
        ];
    }

    /**
     * Uma cotação POR CENÁRIO (M-1): o prémio depende do par (spread, euribor),
     * e os quatro cenários têm TAN diferentes — reutilizar uma cotação única
     * dava o mesmo prémio para taxas diferentes, e a zeros dava um prémio
     * diferente do que a GC obtém no mapa dela.
     *
     * Custo limitado, por desenho:
     *  - no MÁXIMO uma chamada por cenário e por submissão (4);
     *  - o resultado de CADA cenário fica em sessão, sucesso ou falha, por isso
     *    um refresh vale ZERO chamadas (B-1);
     *  - à PRIMEIRA falha os cenários restantes são marcados indisponíveis sem
     *    serem chamados: os quatro pedidos só diferem no par (spread, euribor)
     *    e as recusas do segurador dependem de idade/capital/prazo, iguais nos
     *    quatro — com o segurador em baixo isto custa uma chamada, não quatro.
     *
     * @param  array<string, float|false>  $cached
     * @return array<string, float|false> false = "cotação tentada e indisponível"
     */
    private function quoteScenarios(RealVidaHabitacaoSimulator $insurer, array $inputs, array $cached = []): array
    {
        $quotes = [];
        $insurerDown = false;

        foreach (CreditSimulatorService::scenarioDefinitions() as $def) {
            $type = $def['type'];

            if (array_key_exists($type, $cached)) {
                $quotes[$type] = $cached[$type];

                continue;
            }
            if ($insurerDown) {
                $quotes[$type] = false;

                continue;
            }

            try {
                $quote = $insurer->quoteMonthly([
                    'birth_date_1' => $inputs['birth_date_1'],
                    'birth_date_2' => $inputs['birth_date_2'],
                    'capital' => $inputs['loan_amount'],
                    'term_years' => $inputs['term_years'],
                    // Os MESMOS valores que vão para as linhas "Spread"/"TAN"
                    // do mapa — ver CreditSimulatorService::scenarioDefinitions().
                    'spread' => $def['spread'] ?? 0,
                    'euribor' => $def['euribor'],
                ]);
                $monthly = $quote['monthly'] ?? null;
                $quotes[$type] = is_numeric($monthly) && $monthly > 0 ? (float) $monthly : false;
                $insurerDown = $quotes[$type] === false;
            } catch (\RuntimeException $e) {
                // Validação nossa ou recusa de negócio explicada pelo segurador.
                Log::info('Simulador de crédito: seguro de vida indisponível', [
                    'cenario' => $type,
                    'motivo' => self::logSafe($e->getMessage()),
                ]);
                $quotes[$type] = false;
                $insurerDown = true;
            } catch (\Throwable $e) {
                // M-6 — falha de transporte: a mensagem traz o CORPO da resposta
                // do segurador (páginas de erro, SOAP faults, hostnames
                // internos) e este é um caminho PÚBLICO, sem autenticação. Vai
                // um resumo limitado e sem markup, em "warning", nunca o corpo.
                Log::warning('Simulador de crédito: cotação do seguro falhou', [
                    'cenario' => $type,
                    'excecao' => get_class($e),
                    'motivo' => self::logSafe($e->getMessage()),
                ]);
                $quotes[$type] = false;
                $insurerDown = true;
            }
        }

        return $quotes;
    }

    /**
     * A `source` canónica. Prefere a constante do modelo quando ela existir,
     * para que uma renomeação no #195/#209 nos leve atrás em vez de nos deixar
     * a escrever um valor órfão; o literal é o mesmo valor, para quando a
     * classe ainda não existe.
     */
    private function marketingConsentSource(): string
    {
        $constant = self::MARKETING_CONSENT_MODEL.'::SOURCE_SIMULATOR';

        return defined($constant) ? (string) constant($constant) : self::MARKETING_CONSENT_SOURCE;
    }

    /** Resumo de log limitado e sem markup — nunca o corpo da resposta. */
    private static function logSafe(string $message): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', strip_tags($message)) ?? '');

        return $clean === '' ? '(sem detalhe)' : Str::limit($clean, 200);
    }

    /** Chave das cotações em cache: mudar um input invalida-as todas. */
    private function quotesKey(array $inputs): string
    {
        return md5(json_encode([
            $inputs['birth_date_1'] ?? null,
            $inputs['birth_date_2'] ?? null,
            $inputs['loan_amount'] ?? null,
            $inputs['term_years'] ?? null,
        ]));
    }

    private function creditDisclosure(): array
    {
        return [
            'civilLiabilityPolicyNumber' => GeneralSetting::getValue('credit_intermediation_civil_liability_policy_number', ''),
            'civilLiabilityPolicyValidUntil' => GeneralSetting::getValue('credit_intermediation_civil_liability_policy_valid_until', ''),
            'insuranceContractsNumber' => GeneralSetting::getValue('credit_intermediation_insurance_contracts_number', ''),
            'insuranceContractsValidityPeriod' => GeneralSetting::getValue('credit_intermediation_insurance_contracts_validity_period', ''),
        ];
    }
}
