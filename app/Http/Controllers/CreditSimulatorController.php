<?php

namespace App\Http\Controllers;

use App\Models\GeneralSetting;
use App\Models\InternalCreditSimulation;
use App\Models\Lead;
use App\Models\LeadCreditSimulation;
use App\Models\LeadPerson;
use App\Services\CreditSimulatorService;
use App\Services\CreditSimulatorSettings;
use App\Services\LeadCaptureService;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use App\Services\Rvs\RvsOutageAlerter;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Inertia;

// LF-264 — simulador de crédito genérico.
//
// Duas superfícies sobre o mesmo motor (CreditSimulatorService):
//  - Pública  (/simular-credito): resultados SEM dados do cliente (LF-100171,
//    decisão do Francisco 02/09). O POST guarda só os inputs em sessão e a
//    página de resultados calcula/mostra os cenários. A lead nasce num passo
//    OPCIONAL, depois dos resultados (publicContact): "receber a simulação por
//    email" e/ou "ser contactado por um gestor" — esse passo, sim, exige pelo
//    menos um contacto e os consentimentos RGPD.
//  - Privada  (/simulador-credito): sem captura de lead; POST JSON devolve os
//    cenários (mesmo padrão dos restantes simuladores internos).
//
// Auto-contido: nada aqui escreve em proposals nem em mapas de simulação.
class CreditSimulatorController extends Controller
{
    private const SESSION_KEY = 'credit_simulator_public';

    /** Idade máxima aceite numa data de nascimento (limite inferior sensato). */
    private const MAX_AGE_YEARS = 100;

    /**
     * LF-100235 (F1/F2 da revisão do #348) — os campos de RENDIMENTO.
     *
     * Só o simulador interno os pede. No público não existem, e não basta não
     * os validar: o Laravel faz flash de TODO o input quando a validação falha,
     * por isso um `income_1` POSTado à força ao endpoint público ia parar a
     * `session[_old_input][income_1]` — o caminho do 422 é precisamente o que
     * ninguém inspeciona. Ver forgetIncome() e o `dontFlash` em bootstrap/app.php.
     *
     * ── SE ACRESCENTAR UM CAMPO DE RENDIMENTO, ACRESCENTE-O AQUI ─────────────
     *
     * Isto é uma LISTA DE NOMES, e uma lista de nomes só cobre os nomes que lá
     * estão. A revisão do #348 mediu-lhe a borda: `income_1`, `income_2` e
     * `income_1[]` (a forma hostil) ficam limpos; `income_3`, `rendimento` ou
     * `INCOME_1` em maiúsculas passam e vão para o flash. Nenhum é uma
     * vulnerabilidade hoje — são campos que não existem, com os dados do
     * próprio atacante, na sessão do próprio atacante — mas um
     * `rendimento_conjuge` amanhã cai FORA desta lista em silêncio, sem nada
     * ficar vermelho. O mesmo vale para o `dontFlash` de bootstrap/app.php, que
     * tem de ser mudado em conjunto.
     */
    private const INCOME_FIELDS = ['income_1', 'income_2'];

    /** Campo-armadilha do formulário público (invisível para pessoas). */
    private const HONEYPOT_FIELD = 'website';

    /**
     * Revisão #267 — teto de emails da simulação POR ENDEREÇO.
     *
     * O passo de contacto manda um email para o endereço que vier no
     * formulário, sem confirmação prévia, e volta a mandá-lo a cada pedido
     * (o dedupe reaproveita a lead, não o envio). Sem este teto, o simulador
     * era um repetidor: 10 pedidos/min por sessão × sessões à vontade (o balde
     * é por cookie, LF-100138) até 300/min por IP — tudo para a caixa de
     * correio de uma terceira pessoa que nunca pediu nada, com a reputação do
     * nosso domínio no remetente. Três por hora chegam para "email → nova
     * simulação → email" de uma pessoa real; a partir daí a lead fica na
     * mesma e a página diz "registámos o pedido", que é a verdade.
     */
    private const SIMULATION_EMAILS_PER_ADDRESS = 3;

    private const SIMULATION_EMAIL_WINDOW_SECONDS = 3600;

    /**
     * Rótulos dos cenários no email da simulação — os MESMOS da página
     * (SIM_SCENARIO_TYPES em resources/js/lib/simulationMap.js).
     */
    private const SCENARIO_LABELS = [
        'variavel_6m' => 'Taxa variável 6 meses',
        'variavel_12m' => 'Taxa variável 12 meses',
        'mista' => 'Taxa mista',
        'fixa' => 'Taxa fixa',
    ];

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

    public function publicShow(Request $request)
    {
        // LF-100235 (F2) — o rendimento não pode viajar no URL. Ver
        // redirectWithoutIncome(): aqui não há sequer campo de rendimento, mas
        // o Inertia serializa o URL COMPLETO no `data-page`, e um link colado
        // com `?income_1=…` ficava escrito no HTML servido.
        if ($clean = $this->redirectWithoutIncome($request)) {
            return $clean;
        }

        if ($paused = $this->publicPausedResponse()) {
            return $paused;
        }

        return Inertia::render('Public/SimularCredito', [
            'creditDisclosure' => $this->creditDisclosure(),
            'limits' => $this->simulationLimits(),
        ]);
    }

    /**
     * LF-100171 — a simulação SEM dados do cliente.
     *
     * Só os inputs da simulação (e o honeypot) são validados; nada é escrito
     * na base de dados. Os inputs ficam em sessão e a página de resultados
     * calcula os cenários. Os dados de contacto vivem noutro passo, opcional,
     * DEPOIS dos resultados (publicContact).
     */
    public function publicStore(Request $request)
    {
        // Desligado = nem sequer se guarda em sessão. A verificação vem ANTES
        // da validação: com a página pública em pausa não se responde 422 a
        // quem submeta um formulário já aberto.
        if ($this->publicPausedResponse()) {
            return redirect()->route('credit-simulator.public');
        }

        // M-7 — honeypot. O campo é invisível e não focável no formulário;
        // só um robô que preenche tudo lhe toca. Revisão #267: a resposta é
        // a MESMA de uma submissão boa (redirect para os resultados, que sem
        // simulação em sessão devolvem ao formulário) e não um 422 a dizer
        // "website" — um 422 nomeava o campo-armadilha ao robô.
        if ($this->honeypotTripped($request)) {
            return redirect()->route('credit-simulator.public.results');
        }

        // LF-100235 (F1) — o rendimento sai do pedido ANTES de qualquer coisa o
        // ver. Não basta não ter regra de validação: sem regra ele não entra no
        // `$validated`, mas continua no Request, e o flash de old input do
        // Laravel (que corre sobre `$request->input()`, não sobre o
        // `$validated`) escrevia-o na sessão em TODO o 422. Aqui o endpoint
        // público deixa de ter forma de lhe tocar.
        if ($dropped = self::forgetIncome($request)) {
            // O formulário público não tem campos de rendimento: se algum
            // chegou aqui, ou é uma sonda ou é um erro nosso — e nos dois casos
            // a equipa quer saber. Só os NOMES dos campos: o valor é
            // exatamente o que não pode ficar escrito em lado nenhum.
            Log::warning('Simulador de crédito público: campos de rendimento recebidos e descartados antes da validação.', [
                'rota' => $request->route()?->getName(),
                'campos' => $dropped,
            ]);
        }

        $validated = $request->validate($this->simulationRules($request), $this->simulationMessages());

        // Uma simulação nova começa do zero: as cotações (B-1) dependem dos
        // inputs, e o passo de contacto anterior — se o houve — dizia respeito
        // à simulação anterior. A lead dessa fica na base de dados como está;
        // se a pessoa voltar a pedir contacto, o dedupe reaproveita-a.
        // LF-100637 — só a lead que esta sessão provou continua: quem refaz a
        // simulação na mesma visita é a mesma pessoa.
        $provenLeadId = session(self::SESSION_KEY . '.lead_id');
        session([self::SESSION_KEY => array_filter([
            'inputs' => $this->simulationInputs($validated),
            'lead_id' => $provenLeadId,
        ], fn ($value) => $value !== null)]);

        return redirect()->route('credit-simulator.public.results');
    }

    public function publicResults(CreditSimulatorService $simulator, RealVidaHabitacaoSimulator $insurer)
    {
        if ($paused = $this->publicPausedResponse()) {
            return $paused;
        }

        $state = session(self::SESSION_KEY);
        if (! $state || empty($state['inputs'])) {
            // Sem simulação em sessão não há resultados — acesso direto volta
            // ao formulário. (LF-100171: já não é a lead que abre esta página,
            // é a simulação.)
            return redirect()->route('credit-simulator.public');
        }

        $result = $this->resolveResults($simulator, $insurer, $state);
        $display = CreditSimulatorSettings::display(public: true);
        if (! ($display['taegEnabled'] ?? false)) {
            // LF-100420 — idem para o texto que fala dela: o exemplo
            // representativo traz, por natureza, uma TAEG escrita.
            $display['exemploRepresentativo'] = '';
            $display['taegIncludes'] = [];
        }

        return Inertia::render('Public/SimularCreditoResultados', [
            'inputs' => $state['inputs'],
            // LF-100235 (F5) — a página de resultados tem de dizer O QUE foi
            // simulado. O tipo de financiamento muda os impostos que estão ali
            // em baixo e não havia nada no ecrã a confirmá-lo. O rótulo vem do
            // servidor (uma só definição, CreditSimulatorService).
            'financingTypeLabel' => CreditSimulatorService::financingTypeLabel(
                $state['inputs']['financing_type'] ?? null
            ),
            // LF-100420 — com a TAEG desligada no backoffice ela não viaja nas
            // props: o componente não a desenhava, mas o valor ficava legível
            // no código-fonte da página.
            'scenarios' => self::withoutHiddenTaeg($result['scenarios'], (bool) ($display['taegEnabled'] ?? false)),
            'insuranceUnavailable' => $result['insurance_unavailable'],
            'creditDisclosure' => $this->creditDisclosure(),
            // A vista "Custo total da operação" é escondível SÓ aqui (decisão
            // do Francisco 29/08); o simulador interno mostra-a sempre.
            'display' => $display,
            // LF-100171 — o passo opcional de contacto vive nesta página, depois
            // dos resultados. A redação da caixa de marketing vem daqui
            // (A4: a redação mostrada É a redação gravada no registo).
            'marketingConsentText' => self::MARKETING_CONSENT_TEXT,
            'contactRequest' => $this->contactRequestProps($state),
        ]);
    }

    /**
     * LF-100171 — o passo OPCIONAL de contacto, depois dos resultados.
     *
     * É AQUI, e só aqui, que nasce uma lead — no Centro de Leads, origem
     * «Simulador de Crédito», com a simulação em lead_credit_simulations (LF-1137):
     *  - com PELO MENOS um contacto (email ou telefone) — o nome é opcional;
     *  - com os consentimentos RGPD/privacidade aceites (o de marketing
     *    continua opcional e vai para o registo canónico, como no #240);
     *  - e com um PEDIDO: receber a simulação por email e/ou ser contactado
     *    por um gestor de crédito. É a proposta de valor da troca de contactos,
     *    e é o que a GC precisa de saber para o follow-up.
     *
     * A simulação a que a lead diz respeito é a que está em sessão — sem
     * simulação não há lead, porque não haveria nada para enviar nem para
     * o gestor comentar.
     */
    public function publicContact(Request $request, CreditSimulatorService $simulator, RealVidaHabitacaoSimulator $insurer)
    {
        if ($this->publicPausedResponse()) {
            return redirect()->route('credit-simulator.public');
        }

        $state = session(self::SESSION_KEY);
        if (! $state || empty($state['inputs'])) {
            return redirect()->route('credit-simulator.public');
        }

        // M-7 — honeypot, silencioso (ver publicStore): o robô recebe a
        // confirmação de sempre e nada é gravado nem enviado.
        if ($this->honeypotTripped($request)) {
            return redirect()->route('credit-simulator.public.results')
                ->with('success', $this->contactSuccessMessage($request->boolean('request_email'), $request->boolean('request_call'), false));
        }

        // Só normalizar o que JÁ É texto (ver o histórico no #240: um
        // `client_email[]=x` chegava ao Str::lower() como array e dava 500).
        $email = $request->input('client_email');
        $request->merge(['client_email' => is_string($email) ? Str::lower(trim($email)) : $email]);

        $validator = Validator::make($request->all(), [
            'client_name' => 'nullable|string|max:255',
            // Pelo menos um contacto — e o contacto que o pedido exige: sem
            // email não há para onde enviar a simulação, sem telefone não há
            // chamada de gestor.
            'client_email' => 'nullable|string|email|max:255|required_without:client_phone|required_if_accepted:request_email',
            'client_phone' => 'nullable|string|max:255|required_without:client_email|required_if_accepted:request_call',
            'request_email' => 'sometimes|boolean',
            'request_call' => 'sometimes|boolean',
            // "accepted" e não "boolean": sem RGPD e política de privacidade
            // aceites não há lead.
            'data_consent' => 'accepted',
            'privacy_consent' => 'accepted',
            'marketing_consent' => 'sometimes|boolean',
        ], [
            'client_email.required_without' => 'Indique um email ou um telefone para o podermos contactar.',
            'client_phone.required_without' => 'Indique um email ou um telefone para o podermos contactar.',
            'client_email.required_if_accepted' => 'Para receber a simulação por email precisamos do seu email.',
            'client_phone.required_if_accepted' => 'Para um gestor lhe ligar precisamos do seu telefone.',
            'data_consent.accepted' => 'Para guardarmos os seus contactos precisamos do seu consentimento.',
            'privacy_consent.accepted' => 'Para guardarmos os seus contactos precisa de aceitar a Política de Privacidade.',
        ]);

        $validator->after(function ($v) use ($request) {
            if (! $request->boolean('request_email') && ! $request->boolean('request_call')) {
                $v->errors()->add('request_call', 'Escolha o que pretende: receber a simulação por email e/ou ser contactado por um gestor.');
            }
        });

        $validated = $validator->validate();

        $email = ($validated['client_email'] ?? '') !== '' ? $validated['client_email'] : null;
        $phone = isset($validated['client_phone']) ? trim((string) $validated['client_phone']) : '';
        $phone = $phone !== '' ? $phone : null;
        $name = isset($validated['client_name']) ? trim((string) $validated['client_name']) : '';
        $name = $name !== '' ? $name : null;
        $requestEmail = (bool) ($validated['request_email'] ?? false);
        $requestCall = (bool) ($validated['request_call'] ?? false);
        $consented = (bool) ($validated['marketing_consent'] ?? false);
        $inputs = $state['inputs'];

        // LF-1137 — a lead vive no Centro de Leads (origem «Simulador de
        // Crédito»); a simulação e os pedidos ficam em lead_credit_simulations.
        $simulationAttributes = [
            'data_consent' => true,
            'privacy_consent' => true,
            'marketing_consent' => $consented,
            'request_email' => $requestEmail,
            'request_call' => $requestCall,
            'loan_amount' => $inputs['loan_amount'],
            'acquisition_value' => $inputs['acquisition_value'] ?? null,
            'term_years' => $inputs['term_years'],
            // LF-100235 (F4 da revisão do #348) — o tipo de financiamento é uma
            // ESCOLHA do cliente e muda os números que ele viu (numa
            // transferência ou medida 100% não há IMT nem Selo da aquisição).
            // Sem ele gravado, a Gestora refazia a simulação a partir do cartão
            // da lead e obtinha os valores de «Aquisição»: dois conjuntos de
            // números para o mesmo cliente, sem nada a dizer porquê.
            'financing_type' => $inputs['financing_type'] ?? CreditSimulatorService::FINANCING_ACQUISITION,
            'birth_date_1' => $inputs['birth_date_1'],
            'birth_date_2' => $inputs['birth_date_2'] ?? null,
        ];

        // LF-1137 (decisão do André, 05/09, tarde) — «leads separadas, ligadas
        // a uma pessoa». A PESSOA (LeadPerson) encontra-se por email OU
        // telefone (o dedupe do #267) e só ganha contactos, nunca os perde.
        // As leads são cartões próprios ligados à pessoa:
        //  - se a pessoa tem uma lead do simulador ABERTA, a simulação
        //    junta-se a essa (como sempre: pedidos acumulam-se, cronologia
        //    cresce, estado e responsável ficam);
        //  - se todas as leads do simulador dela estão FECHADAS (ganha ou
        //    perdida), ou não há nenhuma, nasce uma lead NOVA ligada à mesma
        //    pessoa. A antiga — e o consultor que a ganhou — não se toca; o
        //    histórico está a um clique no detalhe («Outras leads desta
        //    pessoa»). Isto substitui a «reabertura» de leads fechadas.
        // LF-100637 — a pessoa encontra-se, mas um contacto por provar não lhe
        // acrescenta nada (mais abaixo, só com os contactos confirmados).
        $person = LeadPerson::resolveFor($email, $phone, $name, false);
        $previousLeads = $person
            ? $person->leads()
                ->where('source', Lead::SOURCE_CREDIT_SIMULATOR)
                ->with(['creditSimulation', 'assignedConsultant:id,name'])
                ->orderByDesc('id')
                ->get()
            : collect();
        $lead = $previousLeads->first(fn (Lead $candidate) => ! $candidate->isClosed());
        $isNew = $lead === null;
        // LF-100637 — um email ou telefone alheio não prova nada: só altera a
        // lead aberta quem traz os dois contactos que ela já tem, ou a sessão
        // que a criou ou já a provou (state['lead_id']; quem pediu o email e a
        // seguir a chamada na mesma página). O resto fica como entrada na
        // cronologia, e a equipa é avisada.
        $contactsUnconfirmed = ! $isNew
            && (int) ($state['lead_id'] ?? 0) !== (int) $lead->id
            && ! LeadCaptureService::corroborates($lead, $email, $phone);
        $submittedContacts = array_values(array_filter([$email, $phone !== null ? (Lead::normaliseE164($phone) ?? $phone) : null]));
        // A lead mais recente (fechada) da pessoa, quando a de agora é nova:
        // é o que o aviso interno e a cronologia contam à equipa.
        $latestClosed = $isNew ? $previousLeads->first() : null;

        // O estado de consentimento ANTES desta submissão — `null` = a pessoa
        // ainda não tinha lead do simulador com ESTE email: o registo canónico
        // é por endereço, por isso um email que entra agora começa do zero.
        // #286 validation 17/09 (A3) — only the email TYPED in this submission
        // counts. The lead may have been matched by phone alone and carry
        // someone else's email; touching that address's marketing record would
        // grant or withdraw consent on behalf of a person who never typed it.
        $effectiveEmail = $email;
        $consentSource = $effectiveEmail === null ? null : (
            ($lead && $lead->email === $effectiveEmail)
                ? $lead
                : $previousLeads->first(fn (Lead $candidate) => $candidate->email === $effectiveEmail)
        );
        $previousConsent = $consentSource
            ? (bool) ($consentSource->creditSimulation?->marketing_consent ?? false)
            : null;

        // Dentro da janela de dedupe é a mesma pessoa a corrigir a simulação;
        // fora dela é alguém que VOLTOU — a lead é a mesma, mas a equipa tem
        // de saber.
        $returning = $lead !== null && ! $this->withinDedupeWindow($lead);

        DB::transaction(function () use (&$lead, $person, $previousLeads, $latestClosed, $name, $email, $phone, $simulationAttributes, $contactsUnconfirmed, $submittedContacts) {
            if ($lead === null) {
                $lead = new Lead([
                    'source' => Lead::SOURCE_CREDIT_SIMULATOR,
                    'name' => $name,
                    'email' => $email,
                    'interest' => 'financiamento',
                    'status' => 'novo',
                ]);
                // No assignee → in the pool, visible to any consultant like
                // any other lead (LF-100251).
                $lead->pool_state = 'pool';
                $lead->person_id = $person?->id;
                // Pelo mutator: phone (E.164) + phone_normalized (dedupe).
                $lead->phone = $phone;
                $lead->save();

                $lead->creditSimulation()->create($simulationAttributes + [
                    'submission_count' => 1,
                    'last_submitted_at' => now(),
                ]);

                $note = 'Lead captada automaticamente (Simulador de Crédito).';
                $meta = ['source' => Lead::SOURCE_CREDIT_SIMULATOR];
                if ($latestClosed !== null) {
                    $note .= ' ' . $this->knownPersonNote($previousLeads, $latestClosed);
                    $meta += $this->knownPersonMeta($previousLeads, $latestClosed);
                }
                $lead->logActivity('created', null, $note, $meta);
                $this->logSimulation($lead, $simulationAttributes, 1);

                return;
            }

            // LF-100637 — sem os dois contactos, a lead e a sua simulação ficam
            // como estão; a submissão é só uma entrada na cronologia.
            if ($contactsUnconfirmed) {
                $this->logSimulation(
                    $lead,
                    $simulationAttributes,
                    (int) ($lead->creditSimulation?->submission_count ?? 0) + 1,
                    $submittedContacts,
                    true
                );

                return;
            }

            $person?->addContacts($email, $phone, $name);

            // Lead aberta: acrescenta-se. Nos contactos só se preenche o que
            // FALTA; um contacto diferente do que a lead já tem não a reescreve
            // (uma submissão pública com um número alheio não pode trocar o
            // email de uma lead em curso) — fica anotado na entrada da
            // simulação, para a equipa ver.
            $dirty = false;
            if ($lead->email === null && $email !== null) {
                $lead->email = $email;
                $dirty = true;
            }
            if ($lead->phone_normalized === null && $phone !== null) {
                $lead->phone = $phone;
                $dirty = true;
            }
            if (trim((string) $lead->name) === '' && $name !== null) {
                $lead->name = $name;
                $dirty = true;
            }
            if ($dirty) {
                $lead->save();
            }

            // O que a pessoa pediu NESTA submissão fica na cronologia; na
            // simulação (a mais recente) os pedidos acumulam-se.
            $submitted = $simulationAttributes;

            $simulation = $lead->creditSimulation;
            if ($simulation) {
                // Os pedidos acumulam-se (pedir a chamada depois do email não
                // desfaz o email); a simulação passa a ser a mais recente.
                $simulationAttributes['request_email'] = $simulationAttributes['request_email'] || (bool) $simulation->request_email;
                $simulationAttributes['request_call'] = $simulationAttributes['request_call'] || (bool) $simulation->request_call;
                $simulation->fill($simulationAttributes + [
                    'submission_count' => (int) $simulation->submission_count + 1,
                    'last_submitted_at' => now(),
                ])->save();
                $submissionNumber = (int) $simulation->submission_count;
            } else {
                $lead->creditSimulation()->create($simulationAttributes + [
                    'submission_count' => 1,
                    'last_submitted_at' => now(),
                ]);
                $submissionNumber = 1;
            }

            $this->logSimulation($lead, $submitted, $submissionNumber, $this->differingContacts($lead, $email, $phone));
        });

        $lead->load('creditSimulation');

        // LF-1131 — só as leads NOVAS (ou quem volta depois da janela) avisam.
        // A atualização dentro da janela de dedupe é a mesma pessoa a corrigir
        // a simulação: mandar outro email por cada carregar do botão treinava
        // a equipa a ignorá-los. Gated pelas Definições de Email e best
        // effort: um email que falha nunca parte a submissão pública.
        if ($contactsUnconfirmed ? LeadCaptureService::claimUnconfirmedAlert($lead) : ($isNew || $returning)) {
            $this->notifyNewLead($lead, $returning, $previousLeads, $latestClosed, $contactsUnconfirmed ? $submittedContacts : null);
        }

        // Só se regista uma ALTERAÇÃO de estado (ver a nota longa em
        // recordMarketingConsent). E só com email: o registo canónico é por
        // endereço — sem email não há duplo opt-in nem link de cancelamento, e
        // a caixa da simulação é a única prova (marketingState() já lê assim).
        if ($effectiveEmail !== null && ($previousConsent === null || $previousConsent !== $consented)) {
            $this->recordMarketingConsent($lead, $effectiveEmail, $name, $consented);
        } elseif ($effectiveEmail === null && $consented) {
            Log::info('Simulador de crédito: consentimento de marketing sem email — fica só na lead, sem registo canónico.', [
                'lead_id' => $lead->id,
            ]);
        }

        // A simulação vai para o endereço indicado NESTA submissão (a lead
        // aberta pode ter outro email, que não é reescrito — ver acima); o
        // teto de 3/hora é por endereço.
        $emailSent = false;
        if ($requestEmail && $email !== null) {
            $emailSent = $this->sendSimulationEmail($lead, $email, $name, $simulator, $insurer, $state);
        }

        // Revisão #286 — o que fica em sessão é o que ESTA pessoa pediu NESTA
        // sessão (acumulado entre os seus próprios pedidos), nunca o que a
        // lead já tinha acumulado de submissões anteriores. A lead é
        // partilhada por quem tenha o mesmo telefone ou email: se a página
        // mostrasse «registámos o seu pedido para receber por email» a quem só
        // pediu uma chamada, qualquer pessoa com um número alheio ficava a
        // saber que esse número já era uma lead nossa (e o que tinha pedido).
        // LF-100637 — a chave é a prova da sessão: nunca sai de uma submissão por
        // confirmar.
        if (! $contactsUnconfirmed) {
            $state['lead_id'] = $lead->id;
        }
        $state['contact'] = [
            'request_email' => $requestEmail || (bool) ($state['contact']['request_email'] ?? false),
            'request_call' => $requestCall || (bool) ($state['contact']['request_call'] ?? false),
            // O que se conseguiu de facto — para a página dizer a verdade.
            'email_sent' => $emailSent || (bool) ($state['contact']['email_sent'] ?? false),
        ];
        session([self::SESSION_KEY => $state]);

        return redirect()->route('credit-simulator.public.results')
            ->with('success', $this->contactSuccessMessage($requestEmail, $requestCall, $emailSent));
    }

    /**
     * LF-1137 — CADA simulação é uma entrada própria na cronologia da lead
     * (evento `simulation`): montante, valor de aquisição, prazo, datas de
     * nascimento, o que a pessoa pediu nessa submissão e o número da
     * submissão. `lead_credit_simulations` guarda só a mais recente; o
     * histórico inteiro está aqui. `$differingContacts` (só numa lead aberta)
     * são os contactos desta submissão que NÃO são os da lead — ficam na
     * entrada, porque a lead não os reescreve.
     */
    private function logSimulation(Lead $lead, array $attributes, int $submissionNumber, array $differingContacts = [], bool $unconfirmed = false): void
    {
        $note = ($submissionNumber === 1 ? 'Simulação' : 'Nova simulação') . ' no Simulador de Crédito: ' . $this->simulationNote($attributes);
        if ($differingContacts) {
            $note .= ' Contacto indicado nesta submissão: ' . implode(' · ', $differingContacts) . ' (a lead mantém os contactos que já tinha).';
        }
        if ($unconfirmed) {
            $note .= ' Contactos não confirmados: a lead e a sua simulação não foram alteradas.';
        }

        $lead->logActivity('simulation', null, $note, [
            'source' => Lead::SOURCE_CREDIT_SIMULATOR,
            'submission' => $submissionNumber,
            'submitted_contacts' => $differingContacts ?: null,
        ] + $this->simulationSummary($attributes));
    }

    /** Os contactos desta submissão que a lead aberta NÃO tem (ver logSimulation). */
    private function differingContacts(Lead $lead, ?string $email, ?string $phone): array
    {
        $differing = [];
        if ($email !== null && $lead->email !== null && $lead->email !== $email) {
            $differing[] = $email;
        }
        $phoneKey = Lead::normalisePhone($phone);
        if ($phoneKey !== null && $lead->phone_normalized !== null && $lead->phone_normalized !== $phoneKey) {
            $differing[] = Lead::normaliseE164($phone) ?? $phone;
        }

        return $differing;
    }

    /**
     * «Pessoa já conhecida» — o que se escreve na cronologia da lead NOVA de
     * uma pessoa que já tinha leads do simulador, todas fechadas: quantas, e
     * a última (referência, estado, responsável). Essas leads não se tocam.
     */
    private function knownPersonNote($previousLeads, Lead $latestClosed): string
    {
        $count = $previousLeads->count();
        $note = sprintf(
            'Pessoa já conhecida: %s no Simulador de Crédito — a última, %s, está em «%s»',
            $count === 1 ? '1 lead anterior' : $count . ' leads anteriores',
            $latestClosed->reference(),
            Lead::statusLabel($latestClosed->status)
        );
        if ($latestClosed->assignedConsultant) {
            $note .= ', responsável ' . $latestClosed->assignedConsultant->name;
        }

        return $note . '. Essas leads ficam como estão; esta é uma lead nova.';
    }

    private function knownPersonMeta($previousLeads, Lead $latestClosed): array
    {
        return [
            'known_person' => true,
            'previous_leads_count' => $previousLeads->count(),
            'previous_lead_id' => $latestClosed->id,
            'previous_lead_reference' => $latestClosed->reference(),
            'previous_status' => $latestClosed->status,
            'previous_status_label' => Lead::statusLabel($latestClosed->status),
            'previous_assignee_id' => $latestClosed->assigned_consultant_id,
            'previous_assignee_name' => $latestClosed->assignedConsultant?->name,
        ];
    }

    /**
     * O resumo da simulação que fica na cronologia da lead — os números que
     * o gestor precisa de ver sem abrir o detalhe.
     */
    private function simulationSummary(array $attributes): array
    {
        $date = fn ($value) => $value ? Carbon::parse($value)->format('Y-m-d') : null;

        $financingType = $attributes['financing_type'] ?? CreditSimulatorService::FINANCING_ACQUISITION;

        return [
            'loan_amount' => (float) $attributes['loan_amount'],
            'acquisition_value' => isset($attributes['acquisition_value']) ? (float) $attributes['acquisition_value'] : null,
            'term_years' => (int) $attributes['term_years'],
            'financing_type' => $financingType,
            'financing_type_label' => CreditSimulatorService::financingTypeLabel($financingType),
            'birth_date_1' => $date($attributes['birth_date_1'] ?? null),
            'birth_date_2' => $date($attributes['birth_date_2'] ?? null),
            'request_email' => (bool) $attributes['request_email'],
            'request_call' => (bool) $attributes['request_call'],
            'request_label' => LeadCreditSimulation::requestLabelFor((bool) $attributes['request_email'], (bool) $attributes['request_call']),
            'marketing_consent' => (bool) ($attributes['marketing_consent'] ?? false),
        ];
    }

    private function simulationNote(array $attributes): string
    {
        $parts = [
            number_format((float) $attributes['loan_amount'], 2, ',', '.') . ' € a ' . (int) $attributes['term_years'] . ' anos',
            // LF-100235 — o tipo de financiamento na primeira linha da
            // cronologia: é o que explica impostos diferentes para montantes
            // iguais, e a Gestora lê isto antes de abrir o detalhe.
            CreditSimulatorService::financingTypeLabel($attributes['financing_type'] ?? null),
        ];
        $request = LeadCreditSimulation::requestLabelFor((bool) $attributes['request_email'], (bool) $attributes['request_call']);
        if ($request !== '') {
            $parts[] = 'pediu: ' . $request;
        }

        return implode(' — ', $parts) . '.';
    }

    /**
     * O campo-armadilha veio preenchido? Um array conta como preenchido — o
     * formulário só sabe mandar texto.
     */
    private function honeypotTripped(Request $request): bool
    {
        $value = $request->input(self::HONEYPOT_FIELD);

        if (is_array($value)) {
            return true;
        }

        $tripped = is_string($value) && trim($value) !== '';

        if ($tripped) {
            Log::info('Simulador de crédito: honeypot preenchido — submissão ignorada em silêncio.', [
                'rota' => $request->route()?->getName(),
            ]);
        }

        return $tripped;
    }

    /**
     * O que a página de resultados precisa de saber sobre o passo de contacto:
     * se já foi dado (e o quê), para mostrar a confirmação em vez do formulário.
     * Nunca devolve os contactos em si — não há razão para os pôr na página.
     */
    private function contactRequestProps(array $state): array
    {
        $contact = $state['contact'] ?? null;

        return [
            // LF-100637 — só o contacto: state['lead_id'] é a prova da sessão, e a
            // página não pode distinguir quem caiu numa lead de outra pessoa.
            'submitted' => is_array($contact),
            'requestEmail' => (bool) ($contact['request_email'] ?? false),
            'requestCall' => (bool) ($contact['request_call'] ?? false),
            'emailSent' => (bool) ($contact['email_sent'] ?? false),
        ];
    }

    private function contactSuccessMessage(bool $requestEmail, bool $requestCall, bool $emailSent): string
    {
        $parts = [];
        if ($requestEmail) {
            $parts[] = $emailSent
                ? 'Enviámos a simulação para o seu email.'
                : 'Registámos o seu pedido para receber a simulação por email.';
        }
        if ($requestCall) {
            // LF-100637 — verdade em todos os casos (uma submissão por confirmar
            // fica na cronologia) e igual em todos: não revela se o contacto já
            // tinha uma lead.
            $parts[] = 'Registámos o seu pedido de contacto.';
        }

        return implode(' ', $parts) ?: 'Obrigado, registámos o seu pedido.';
    }

    /**
     * Os cenários da simulação em sessão, com as cotações do seguro de vida
     * já resolvidas (B-1) e a sessão atualizada quando algo mudou.
     *
     * Partilhado pela página de resultados e pelo email da simulação: os dois
     * têm de mostrar os MESMOS números, e nenhum dos dois pode voltar a bater
     * no segurador por causa do outro.
     *
     * @return array{scenarios: array, insurance_unavailable: bool, quotes: array<string, float|false>}
     */
    private function resolveResults(CreditSimulatorService $simulator, RealVidaHabitacaoSimulator $insurer, array &$state): array
    {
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

        return $result;
    }

    /**
     * LF-100171 — a simulação por email, a pedido da pessoa.
     *
     * Passa pelas Definições de Email (tipo `credit_simulation_sent`, para o
     * endereço do formulário) — desligado no painel, não sai nada e a página
     * diz que o pedido ficou registado em vez de prometer um email. Best
     * effort: uma falha no envio nunca parte o passo de contacto.
     *
     * Os números são os da página de resultados (mesma sessão, mesmas
     * cotações): não há um segundo cálculo com outros pressupostos.
     */
    private function sendSimulationEmail(Lead $lead, string $email, ?string $name, CreditSimulatorService $simulator, RealVidaHabitacaoSimulator $insurer, array &$state): bool
    {
        $bucket = 'cs-sim-email:'.mb_strtolower(trim($email));

        if (RateLimiter::tooManyAttempts($bucket, self::SIMULATION_EMAILS_PER_ADDRESS)) {
            Log::notice('Simulador de crédito: teto de emails da simulação atingido para este endereço — pedido registado, email não enviado.', [
                'lead_id' => $lead->id,
                'segundos_ate_libertar' => RateLimiter::availableIn($bucket),
            ]);

            return false;
        }

        try {
            // Conta a TENTATIVA, não o sucesso: um transporte em baixo não pode
            // transformar o teto numa porta aberta.
            RateLimiter::hit($bucket, self::SIMULATION_EMAIL_WINDOW_SECONDS);

            $result = $this->resolveResults($simulator, $insurer, $state);
            $display = CreditSimulatorSettings::display(public: true);
            $inputs = $state['inputs'];

            return \App\Services\EmailNotificationService::send('credit_simulation_sent', [
                'client_name' => $name ?? $lead->name,
                'loan_amount' => $inputs['loan_amount'],
                'acquisition_value' => $inputs['acquisition_value'] ?? null,
                'term_years' => $inputs['term_years'],
                'scenarios' => $this->emailScenarios($result['scenarios']),
                'insurance_unavailable' => (bool) $result['insurance_unavailable'],
                'imt_confirmed' => (bool) ($display['imtConfirmed'] ?? false),
                'taeg_enabled' => (bool) ($display['taegEnabled'] ?? false),
                'financing_url' => route('financiamento'),
            ], $lead, $email);
        } catch (\Throwable $e) {
            Log::warning('Simulador de crédito: falha ao enviar a simulação por email', [
                'lead_id' => $lead->id,
                'motivo' => self::logSafe($e->getMessage()),
            ]);

            return false;
        }
    }

    /**
     * LF-100420 — os cenários para a página pública, sem a TAEG quando ela
     * está desligada (`taeg_enabled`, decisão de compliance do Francisco).
     *
     * Esconder a linha no componente não chegava: a TAEG calculada seguia nas
     * props do Inertia e lia-se no código-fonte da página. Saem as três chaves
     * — o valor, os encargos que entraram nele e a nota de porque não há —
     * porque qualquer uma delas fala de uma TAEG que ainda não se divulga. O
     * cálculo em si não muda: o email e o interno continuam a recebê-la.
     */
    private static function withoutHiddenTaeg(array $scenarios, bool $taegEnabled): array
    {
        if ($taegEnabled) {
            return $scenarios;
        }

        return array_map(
            fn (array $scenario) => array_diff_key($scenario, array_flip(['taeg', 'taeg_includes', 'taeg_note'])),
            $scenarios
        );
    }

    /**
     * Os cenários reduzidos ao que cabe num email: um bloco por cenário com os
     * valores JÁ FORMATADOS pelo motor (os mesmos que a página mostra).
     */
    private function emailScenarios(array $scenarios): array
    {
        return array_values(array_map(function (array $scenario) {
            $bank = $scenario['banks'][0] ?? [];
            $taeg = $scenario['taeg'] ?? null;

            return [
                'label' => self::SCENARIO_LABELS[$scenario['type'] ?? ''] ?? ('Cenário '.($scenario['type'] ?? '')),
                'prestacao' => (string) ($bank['prestacao'] ?? ''),
                'tan' => (string) ($bank['euribor'] ?? ''),
                'spread' => (string) ($bank['spread'] ?? ''),
                'estrutura' => (string) ($bank['estrutura_taxa'] ?? ''),
                'seguro_vida' => (string) ($bank['seguro_vida'] ?? ''),
                'impostos_escritura' => (string) ($bank['impostos_escritura'] ?? ''),
                'custos_contratuais' => (string) ($bank['outras_obrigacoes'] ?? ''),
                'dpa' => (string) ($bank['custos_operacao'] ?? ''),
                'taeg' => is_numeric($taeg) ? number_format((float) $taeg, 1, ',', '.').'%' : null,
                'taeg_note' => (string) ($scenario['taeg_note'] ?? ''),
            ];
        }, $scenarios));
    }

    // ---------------------------------------------------------------- privado

    public function internalShow(Request $request)
    {
        // LF-100235 (F2) — tirar o rendimento do `$prefill` NÃO o tirava do
        // URL: o Inertia serializa o URL completo no `data-page`, por isso um
        // `?income_1=1500` continuava a ficar no histórico do browser, no
        // Referer, nos registos de acesso — e passava a estar TAMBÉM no HTML.
        // Um 302 para o mesmo URL sem os campos de rendimento resolve as três
        // primeiras (um redirect substitui a entrada do histórico, e é o URL
        // limpo que passa a ser Referer das chamadas seguintes) e a quarta por
        // inteiro. O que já não se apaga é o registo de acesso do PRIMEIRO
        // pedido, no servidor: esse teve o rendimento no URL e ficou escrito.
        if ($clean = $this->redirectWithoutIncome($request)) {
            return $clean;
        }

        // Pré-preenchível por query string (ex.: link enviado por um colega:
        // /simulador-credito?loan_amount=180000&term_years=30).
        // LF-100235 — o tipo de financiamento entra na lista (a página já o
        // esperava em `prefill`); o RENDIMENTO fica de fora (ver acima).
        $prefill = $request->only([
            'financing_type', 'loan_amount', 'acquisition_value', 'term_years', 'birth_date_1', 'birth_date_2',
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

        $inputs = $this->simulationInputs($validated);
        $result = $this->runSimulation($simulator, $insurer, $inputs);

        $this->recordInternalSimulation($request, $inputs);

        return response()->json([
            'scenarios' => $result['scenarios'],
            'insurance_unavailable' => $result['insurance_unavailable'],
        ]);
    }

    /**
     * LF-1404 — o histórico (/simulacoes/historico): uma linha por simulação
     * interna, com o resumo e sem dados do cliente (nem rendimento, nem datas
     * de nascimento). Não cria lead: o Centro de Leads é para o site.
     *
     * O Formando simula em modo de treino (MockModeService) e as simulações de
     * seguros dele também não chegam à BD: aqui fica igual. Uma falha a gravar
     * não tira o resultado a quem simulou; o aviso leva só a classe.
     */
    private function recordInternalSimulation(Request $request, array $inputs): void
    {
        if (\App\Services\MockModeService::isMockModeEnabled()) {
            return;
        }

        try {
            InternalCreditSimulation::create([
                'user_id' => $request->user()->id,
                'financing_type' => (string) $inputs['financing_type'],
                'loan_amount' => $inputs['loan_amount'],
                'acquisition_value' => $inputs['acquisition_value'],
                'term_years' => $inputs['term_years'],
                'holders' => empty($inputs['birth_date_2']) ? 1 : 2,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Simulador de crédito interno: falha ao gravar o histórico', [
                'exception' => get_class($e),
            ]);
        }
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

    /**
     * LF-100235 (F1) — apaga o rendimento de TODAS as fontes de input do pedido.
     *
     * `$request->input()` — que é o que o flash de old input do Laravel lê
     * (Handler::invalid) — junta a query string e o corpo, por isso limpar só
     * uma delas deixava a outra passar.
     *
     * Devolve os NOMES dos campos que estavam no pedido (nunca os valores), para
     * quem chama poder avisar.
     *
     * PÚBLICA E ESTÁTICA de propósito: é o que deixa um teste afirmar
     * DIRETAMENTE que o valor deixou de estar no pedido. A primeira versão desta
     * guarda só tinha o aviso como observável, e apagar as três chamadas a
     * `remove()` — deixando a deteção de pé — não pintava nada de vermelho: o
     * teste chamava-se «stripped and reported» e só afirmava o «reported». É a
     * lição do F3 (uma guarda cuja mutação sobrevive é uma guarda que ninguém dá
     * por removida) aplicada a esta.
     */
    public static function forgetIncome(Request $request): array
    {
        $removed = [];
        foreach (self::INCOME_FIELDS as $field) {
            if ($request->has($field)) {
                $removed[] = $field;
            }
            // As três fontes que `$request->input()` junta. `getInputSource()`
            // é protegida, por isso nomeiam-se uma a uma — e tem de ser as
            // três: limpar só o corpo deixava passar `?income_1=…` num POST.
            $request->query->remove($field);
            $request->request->remove($field);
            if ($request->isJson()) {
                $request->json()->remove($field);
            }
        }

        return $removed;
    }

    /**
     * LF-100235 (F2) — 302 para o MESMO endereço sem os campos de rendimento,
     * quando algum deles vem na query string. `null` (o caso normal) quando não
     * vem nenhum, para não redirecionar toda a gente sem razão.
     */
    private function redirectWithoutIncome(Request $request)
    {
        $inQuery = array_intersect(self::INCOME_FIELDS, array_keys($request->query->all()));
        if ($inQuery === []) {
            return null;
        }

        $params = Arr::except($request->query->all(), self::INCOME_FIELDS);

        return redirect()->to($request->url().($params ? '?'.http_build_query($params) : ''));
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
                'required', 'integer', 'min:'.$minTerm,
                // LF-14 — idade limite: o crédito tem de estar pago aos 75 (o
                // prazo máximo sai da idade do proponente mais velho). Datas
                // inválidas/ausentes não fazem falhar aqui — a regra própria da
                // data trata disso.
                function ($attribute, $value, $fail) use ($request, $maxAgeAtPayoff, $minTerm) {
                    $maxByAge = CreditSimulatorService::maxTermYearsByAge(
                        [$request->input('birth_date_1'), $request->input('birth_date_2')],
                        $maxAgeAtPayoff,
                        CreditSimulatorService::maxTermYears()
                    );

                    // LF-100235 — com o proponente já na idade limite (ou perto
                    // dela) o máximo pela idade cai ABAIXO do piso do crédito à
                    // habitação, e "o prazo máximo é de 0 anos" não é uma
                    // instrução: não há prazo nenhum que sirva. A mensagem tem
                    // de dizer isso, senão manda a pessoa procurar um número que
                    // não existe.
                    if (CreditSimulatorService::ageMakesSimulationImpossible($maxByAge, $minTerm)) {
                        $fail(self::ageMakesSimulationImpossibleMessage(
                            CreditSimulatorService::oldestAgeOf([
                                $request->input('birth_date_1'),
                                $request->input('birth_date_2'),
                            ]),
                            $maxAgeAtPayoff,
                            $minTerm
                        ));

                        return;
                    }

                    // LF-1726 — o teto (40) e a idade numa só regra, com UMA
                    // mensagem: a do limite que de facto manda. Com 50 anos e 45
                    // de prazo é a idade (25), não o teto; com 25 anos e 45 é o
                    // teto. Assim o servidor diz o mesmo que o formulário.
                    $ceiling = CreditSimulatorService::maxTermYears();
                    if ((int) $value > $ceiling && $maxByAge >= $ceiling) {
                        $fail(sprintf('O prazo máximo do crédito à habitação é de %d anos.', $ceiling));

                        return;
                    }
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
     * LF-100235 — a frase para quem já não tem prazo nenhum possível.
     *
     * Duas correções da revisão do #348, ambas da mesma frase:
     *  - o PLURAL: «sobrariam 1 anos» (o JS já tinha `plural()`, o servidor não);
     *  - a ARITMÉTICA: com 76 anos a mensagem dizia «sobrariam 0 anos» porque
     *    `maxTermYearsByAge` corta em 0 — sobram −1. Quem já passou a idade
     *    limite não ouve um número que não existe, ouve que já a passou.
     *
     * A mesma frase vive em resources/js/lib/creditTermByAge.js: são duas
     * linguagens a dizer o mesmo ao mesmo utilizador, e `termLimitsByAge` no JS
     * tem de ser mudada em conjunto (é o custo que a pergunta 2 da L&F nomeia).
     */
    private static function ageMakesSimulationImpossibleMessage(?int $oldestAge, int $maxAgeAtPayoff, int $minTerm): string
    {
        $remaining = $oldestAge === null ? 0 : $maxAgeAtPayoff - $oldestAge;

        if ($remaining <= 0) {
            return sprintf(
                'Com %s não é possível simular: o crédito tem de estar pago aos %d anos, idade que já foi atingida.',
                $oldestAge === null ? 'a idade indicada' : $oldestAge.' anos',
                $maxAgeAtPayoff
            );
        }

        return sprintf(
            'Com %s não é possível simular: para o crédito estar pago aos %d anos %s apenas %d %s, e o prazo mínimo é de %d anos.',
            $oldestAge === null ? 'a idade indicada' : $oldestAge.' anos',
            $maxAgeAtPayoff,
            $remaining === 1 ? 'sobraria' : 'sobrariam',
            $remaining,
            $remaining === 1 ? 'ano' : 'anos',
            $minTerm
        );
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
            'maxTermYears' => CreditSimulatorService::maxTermYears(),
            'minBirthDate' => now()->subYears(self::MAX_AGE_YEARS)->format('Y-m-d'),
            'maxBirthDate' => now()->subDay()->format('Y-m-d'),
            // LF-14 — o frontend usa a idade limite para calcular o prazo máximo
            // a partir das datas de nascimento, e o limite de esforço para o
            // aviso. Os tipos de financiamento e os seus rótulos vivem no
            // servidor (uma só fonte de verdade com a validação).
            'maxAgeAtPayoff' => (int) config('credit_simulator.max_age_at_payoff', 75),
            'maxEffortRatePct' => (float) config('credit_simulator.max_effort_rate_pct', 45),
            'financingTypes' => CreditSimulatorService::financingTypeOptions(),
        ];
    }

    /**
     * A última submissão desta lead foi há menos tempo do que a janela de
     * dedupe? Dentro dela é a mesma pessoa a corrigir a simulação (sem novo
     * aviso); fora dela é alguém que voltou. Com a janela a 0 tudo conta como
     * regresso.
     *
     * (A correspondência pessoa ↔ contactos — email OU telefone normalizado,
     * a regra do #267 — vive agora em LeadPerson::resolveFor; a janela só
     * decide se a equipa é reavisada.)
     */
    private function withinDedupeWindow(Lead $lead): bool
    {
        $minutes = (int) config('credit_simulator.lead_dedupe_minutes', 30);
        if ($minutes <= 0) {
            return false;
        }

        $last = $lead->creditSimulation?->last_submitted_at ?? $lead->updated_at;

        return $last !== null && $last->greaterThanOrEqualTo(now()->subMinutes($minutes));
    }

    /**
     * LF-1131 — aviso interno de lead nova, gated pelas Definições de Email
     * (EmailNotificationSetting): com o tipo desligado, não sai nada.
     *
     * Best effort, como manda o EmailNotificationService: qualquer falha é
     * registada e engolida — a pessoa do outro lado tem de ver os resultados
     * dela, aconteça o que acontecer ao email.
     */
    private function notifyNewLead(Lead $lead, bool $returning = false, $previousLeads = null, ?Lead $latestClosed = null, ?array $unconfirmedContacts = null): void
    {
        $simulation = $lead->creditSimulation;

        try {
            \App\Services\EmailNotificationService::send('new_credit_simulation_lead', [
                'lead_id' => $lead->id,
                'lead_name' => $lead->name,
                'lead_email' => $lead->email,
                'lead_phone' => $lead->phone,
                'loan_amount' => $simulation?->loan_amount,
                'acquisition_value' => $simulation?->acquisition_value,
                'term_years' => $simulation?->term_years,
                'marketing_consent' => (bool) $simulation?->marketing_consent,
                // LF-100171 — o que a pessoa pediu: é a diferença entre "deixou
                // o contacto" e "está à espera de uma chamada".
                'request_email' => (bool) $simulation?->request_email,
                'request_call' => (bool) $simulation?->request_call,
                // LF-1137 — a pessoa já tinha esta lead aberta e voltou a
                // simular (fora da janela de dedupe).
                'returning' => $returning,
                // LF-100637 — a submissão casou por um contacto sem os restantes.
                'contacts_unconfirmed' => $unconfirmedContacts !== null,
                'submitted_contacts' => $unconfirmedContacts,
                // LF-1137 (André, 05/09, tarde) — pessoa já conhecida: tinha
                // leads do simulador, todas fechadas; esta é uma lead NOVA
                // ligada à mesma pessoa. As antigas ficam como estão.
                'known_person' => $latestClosed !== null,
                'previous_leads_count' => $latestClosed !== null ? $previousLeads->count() : 0,
                'previous_lead_reference' => $latestClosed?->reference(),
                'previous_status_label' => $latestClosed ? Lead::statusLabel($latestClosed->status) : null,
                'previous_assignee_name' => $latestClosed?->assignedConsultant?->name,
                'detail_url' => route('leads.show', $lead->id),
            ], $lead);
        } catch (\Exception $e) {
            Log::warning('Failed to send new credit simulation lead notification: ' . $e->getMessage());
        }
    }

    /**
     * A4 — o consentimento de marketing vai também para o registo canónico.
     *
     * `lead_credit_simulations.marketing_consent` continua a existir (é o que a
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
    private function recordMarketingConsent(Lead $lead, string $email, ?string $name, bool $consented): void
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
                // This submission's address and name, never the lead's (A3).
                'email' => $email,
                'name' => $name,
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
        // LF-100235 — 0 escrito à mão NÃO é o mesmo que campo vazio: com o
        // campo vazio a linha da taxa de esforço não existe (é o caso do
        // público); com 0 escrito ela some-se sem dizer porquê. Passa-se 0.0
        // adiante para o motor poder explicar (ver taxa_esforco_nota).
        $given = array_values(array_filter(
            [$inputs['income_1'] ?? null, $inputs['income_2'] ?? null],
            fn ($v) => $v !== null
        ));
        $monthlyIncome = $given === [] ? null : (float) array_sum($given);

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
        $liveCalls = 0;
        $liveFailed = false;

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

            $rates = self::quoteRates($def);

            try {
                $quote = $insurer->quoteMonthly([
                    'birth_date_1' => $inputs['birth_date_1'],
                    'birth_date_2' => $inputs['birth_date_2'],
                    'capital' => $inputs['loan_amount'],
                    'term_years' => $inputs['term_years'],
                    'spread' => $rates['spread'],
                    'euribor' => $rates['euribor'],
                ]);
                $liveCalls++;
                $monthly = $quote['monthly'] ?? null;
                $quotes[$type] = is_numeric($monthly) && $monthly > 0 ? (float) $monthly : false;
                $insurerDown = $quotes[$type] === false;
                $liveFailed = $liveFailed || $insurerDown;
            } catch (\RuntimeException $e) {
                // Validação nossa ou recusa de negócio explicada pelo segurador.
                $liveFailed = true;
                Log::info('Simulador de crédito: seguro de vida indisponível', [
                    'cenario' => $type,
                    'motivo' => self::logSafe($e->getMessage()),
                ]);
                $quotes[$type] = false;
                $insurerDown = true;
            } catch (\Throwable $e) {
                // LF-100261: só a avaria DELES (5xx / 401 / sem resposta) conta.
                $liveFailed = true;
                $status = $e instanceof \App\Exceptions\InsurerHttpException ? $e->status : null;
                if ($e instanceof \Illuminate\Http\Client\ConnectionException || ($status !== null && ($status >= 500 || $status === 401))) {
                    RvsOutageAlerter::failure('VH', $status, $e);
                }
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

        // LF-100261: no máximo UM sucesso por pedido (quatro cenários bons não
        // podem valer por si só as «3 seguidas» da retoma).
        if ($liveCalls > 0 && ! $liveFailed) {
            RvsOutageAlerter::success('VH');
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

    /**
     * Chave das cotações em cache: mudar um input OU uma taxa invalida-as todas.
     *
     * O prémio depende do par (spread, euribor) de cada cenário (ver
     * quoteScenarios), e a TAN é recalculada da config a cada pedido. Sem as
     * taxas na chave, uma Euribor alterada com a simulação aberta mostrava a TAN
     * nova ao lado de um prémio cotado com a antiga (LF-100555). The pairs are
     * the ones quoteRates() sends to the insurer (LF-1529), so a change in how a
     * TAN is split also invalidates quotes already cached in a session.
     */
    private function quotesKey(array $inputs): string
    {
        $rates = array_map(
            fn (array $def) => [$def['type'], self::quoteRates($def)],
            CreditSimulatorService::scenarioDefinitions()
        );

        return md5(json_encode([
            $inputs['birth_date_1'] ?? null,
            $inputs['birth_date_2'] ?? null,
            $inputs['loan_amount'] ?? null,
            $inputs['term_years'] ?? null,
            $rates,
            // A data de início que vai para o segurador (amanhã): uma sessão
            // aberta além da meia-noite não pode ficar com a cotação de ontem.
            RealVidaHabitacaoSimulator::futureStartDate(null),
        ]));
    }

    /**
     * LF-1529 — a scenario's TAN and spread (the "TAN"/"Spread" rows of the
     * results, see CreditSimulatorService::scenarioDefinitions()) as the Euribor
     * + spread pair the insurer accepts. One source for the quote and its cache key.
     *
     * @return array{euribor: float, spread: float}
     */
    private static function quoteRates(array $def): array
    {
        return RealVidaHabitacaoSimulator::ratesFor(
            (float) $def['tan'],
            isset($def['spread']) ? (float) $def['spread'] : null
        );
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
