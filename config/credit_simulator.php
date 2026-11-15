<?php

// LF-264 — Simulador de crédito genérico (público + privado).
//
// TODOS os valores abaixo são pressupostos "da casa" — valores indicativos,
// afináveis pela L&F sem tocar em código (override por variável de ambiente
// ou edição deste ficheiro). Estão sinalizados no PR para validação.
//
// Regra D2 (reunião 20/08): NUNCA projetar uma prestação futura de taxa
// variável — a prestação calculada é sempre a do período inicial, e a
// estrutura da taxa é comunicada por extenso (campo "estrutura").
//
// ------------------------------------------------------------------ L-A
// ATENÇÃO — LEIA ANTES DE EDITAR ESTE FICHEIRO PARA MUDAR UM VALOR.
//
// A partir de LF-264 (A1) este ficheiro é apenas o DEFAULT DE FÁBRICA. A
// migração `create_credit_simulator_settings_table` semeia a tabela
// `credit_simulator_settings` com estes valores, e a partir daí
// `CreditSimulatorSettings::stored()` SOBREPÕE-SE a `defaults()` em todas as
// chaves geridas (as de CreditSimulatorSettings::KEYS: escalões de IMT, Selo,
// confirmação da L&F, apresentação da TAEG, custo total na página pública,
// interruptor público).
//
// Consequência prática: num ambiente já instalado, editar as chaves geridas
// AQUI não muda nada — a linha da base de dados continua a ganhar. Para mudar
// esses valores use Administração → "Simulador de Crédito — Valores"
// (/admin/definicoes-simulador-credito), que também deixa rasto no histórico.
// Este ficheiro só volta a mandar numa instalação nova, ou nas chaves que NÃO
// são geridas pelo backoffice (as de `rates`, `onetime`, os limites e a janela
// de dedupe), essas sim editáveis aqui ou por variável de ambiente.

return [

    // Pressupostos de mercado (agosto 2026). Euribor: médias correntes;
    // spread: spread "da casa" tipicamente negociado.
    'rates' => [
        'euribor_6m' => (float) env('CREDIT_SIM_EURIBOR_6M', 2.75),
        'euribor_12m' => (float) env('CREDIT_SIM_EURIBOR_12M', 2.95),
        'spread' => (float) env('CREDIT_SIM_SPREAD', 0.90),
        // Taxa mista: TAN do período fixo inicial + duração desse período.
        'mista_tan_fixa' => (float) env('CREDIT_SIM_MISTA_TAN', 3.10),
        'mista_anos_fixos' => (int) env('CREDIT_SIM_MISTA_ANOS', 2),
        // Taxa fixa a prazo completo.
        'fixa_tan' => (float) env('CREDIT_SIM_FIXA_TAN', 3.30),
    ],

    // Custos únicos de escritura — estimativas por defeito (indicativas).
    'onetime' => [
        // Comissões bancárias típicas (avaliação + dossier + formalização).
        'custos_contratuais' => (float) env('CREDIT_SIM_CUSTOS_CONTRATUAIS', 1000.0),
        // DPA / escritura (documento particular autenticado).
        'dpa' => (float) env('CREDIT_SIM_DPA', 700.0),
    ],

    // LF-100232 — what each bank bundles into the Mapa de Simulações "DPA" row
    // (the post-escritura costs). Shown under the bank's DPA cell. Not sent to
    // the FINE extractor: listing every bank in the prompt made a real
    // unlisted-bank FINE unstable (15/09/2026); it returns generic parts instead.
    // Editable in /admin/definicoes-simulador-credito; banks not listed keep
    // the generic DPA row. "Ortogra" is spelled as L&F wrote it (unconfirmed).
    'dpa_composicao' => [
        ['bank' => 'CGD', 'parts' => ['DPA']],
        ['bank' => 'BPI', 'parts' => ['Registos prediais', 'Documentos particulares']],
        ['bank' => 'SANTANDER', 'parts' => ['Certificado de cópia', 'Depósito Online', 'Registo Online', 'Registo de hipoteca', 'Molduramento de hipoteca']],
        ['bank' => 'UCI', 'parts' => ['Serviço de solicitadoria', 'Casa Pronta']],
        ['bank' => 'NOVOBANCO', 'parts' => ['Formalização de escritura', 'Ortogra', 'DPA']],
    ],

    // Janela (minutos) em que uma nova submissão pública com o MESMO email e
    // telefone reaproveita o lead existente em vez de criar outra linha.
    'lead_dedupe_minutes' => (int) env('CREDIT_SIM_LEAD_DEDUPE_MINUTES', 30),

    // ------------------------------------------------------------------ LF-14
    // Regras que as Gestoras aplicam na prática, para o simulador dar prazos e
    // esforços realistas (feedback 13/14).
    //
    // Idade a que o crédito TEM de estar pago: o prazo máximo de uma simulação
    // é `max_age_at_payoff − idade do proponente mais velho` (ex.: com 50 anos,
    // o máximo são 25). Continua limitado pelo teto do segurador
    // (RealVidaHabitacaoSimulator::MAX_TERM_YEARS).
    'max_age_at_payoff' => (int) env('CREDIT_SIM_MAX_AGE_PAYOFF', 75),

    // LF-1726 — prazo máximo do crédito à habitação: 40 anos (o máximo da
    // recomendação macroprudencial do Banco de Portugal; validação do cliente
    // de 10/11: o simulador aceitava 45). O teto do segurador (57,
    // RealVidaHabitacaoSimulator::MAX_TERM_YEARS) continua a valer acima deste
    // (CreditSimulatorService::maxTermYears nunca o passa).
    'max_term_years' => (int) \App\Support\EnvDefault::get('CREDIT_SIM_MAX_TERM_YEARS', 40),

    // Taxa de esforço máxima (prestação ÷ rendimento mensal dos tomadores). É a
    // norma dos bancos (45%). DECISÃO LF: acima disto o simulador interno
    // ASSINALA a vermelho mas NÃO bloqueia — é uma ferramenta de estimativa e a
    // Gestora precisa de ver o quão acima ficou.
    'max_effort_rate_pct' => (float) env('CREDIT_SIM_MAX_EFFORT_PCT', 45),

    // ------------------------------------------------------------------ LF-1131
    // GANCHO DE RETENÇÃO — deliberadamente DESLIGADO.
    //
    // A LF-100135 (§6 da política de privacidade) ainda não está aplicada: não
    // existe prazo decidido para guardar leads do simulador, e por isso este
    // código NÃO apaga nada sozinho. O que existe é a costura:
    //   - esta chave (null = sem política de retenção definida);
    //   - o scope Lead::creditSimulatorRetentionDue() (LF-1137: as leads do
    //     simulador vivem no Centro de Leads), que devolve VAZIO enquanto a
    //     chave for null.
    // Quando a LF-100135 fixar o prazo, basta pôr aqui o número de meses e
    // ligar-lhe um comando/agendamento — nada mais deste ficheiro muda.
    'lead_retention_months' => env('CREDIT_SIM_LEAD_RETENTION_MONTHS') !== null
        ? (int) env('CREDIT_SIM_LEAD_RETENTION_MONTHS')
        : null,

    // LF-1404 — a mesma costura para o histórico do simulador INTERNO
    // (internal_credit_simulations: consultor + resumo, pseudónimo). Sem prazo
    // decidido pela LF-100135 fica null e o comando diário
    // `credit-simulator:purge-internal-history` não apaga nada; com N meses,
    // apaga as linhas com mais de N meses. EnvDefault: "" do compose = null.
    'internal_history_retention_months' => \App\Support\EnvDefault::get('CREDIT_SIM_INTERNAL_RETENTION_MONTHS') === null
        ? null
        : (int) \App\Support\EnvDefault::get('CREDIT_SIM_INTERNAL_RETENTION_MONTHS'),

    // M-E — o piso do que este motor sabe simular.
    //
    // O simulador é, de uma ponta à outra, um motor de CRÉDITO À HABITAÇÃO:
    // IMT de habitação própria e permanente, Selo verba 17.1, cotação do seguro
    // de vida "habitação" da Real Vida, custos contratuais de 1.000 € que são o
    // dossier de uma escritura. Fora da gama do crédito à habitação nenhum
    // número da página quer dizer nada — não só a TAEG.
    //
    // Sem estes pisos, 1.500 € a 1 ano dava (aritmeticamente bem) uma TAEG de
    // 1.210% numa página pública, porque 1.000 € de encargos fixos sobre 1.500 €
    // de capital são isso mesmo. Escondemos o piso, não o sintoma: suprimir só
    // a TAEG deixaria na mesma três números sem sentido à frente do cliente.
    'min_loan_amount' => (float) env('CREDIT_SIM_MIN_LOAN', 25000.0),
    'min_term_years' => (int) env('CREDIT_SIM_MIN_TERM_YEARS', 5),

    // Imposto do Selo. TAXAS POR CONFIRMAR PELA L&F (ver corpo do PR).
    'selo' => [
        // Verba 1.1 — 0,8% sobre o valor de aquisição.
        'aquisicao_pct' => 0.8,
        // Crédito à habitação, sobre o capital mutuado (CIS, verba 17.1):
        //  - verba 17.1.2 — prazo INFERIOR a 5 anos;
        //  - verba 17.1.3 — prazo igual ou superior a 5 anos.
        // Antes desta correção o selo do crédito era 0 € em prazos de 1 a 4
        // anos (só existia a taxa dos >= 5 anos), o que subestimava os custos
        // de escritura de qualquer crédito curto.
        'credito_pct_ate_5_anos' => 0.5,
        'credito_pct_5_ou_mais_anos' => 0.6,
    ],

    // IMT — habitação própria e permanente, Continente. ESTIMATIVA 2026 POR
    // CONFIRMAR: os escalões abaixo são um pressuposto da casa e ainda NÃO
    // foram validados contra a tabela oficial de 2026 (ver corpo do PR — a
    // confirmação é da L&F). A página diz ao cliente que são estimativas.
    // Cada escalão: [limite superior, taxa marginal %, parcela a abater €].
    // 'null' = sem limite. Os dois últimos escalões são de TAXA ÚNICA (sem
    // parcela a abater).
    //
    // A PARTIR DE LF-264 (A1) estes valores são apenas o DEFAULT: a fonte de
    // verdade passou a ser a tabela `credit_simulator_settings`, editável em
    // Administração → "Simulador de Crédito — Valores". A migração que cria
    // essa tabela semeia-a com exatamente os valores deste ficheiro, por isso
    // o simulador comporta-se como antes enquanto ninguém tocar na página.
    'imt_hpp_continente' => [
        ['limit' => 106346.0, 'rate' => 0.0, 'abate' => 0.0],
        ['limit' => 145470.0, 'rate' => 2.0, 'abate' => 2126.92],
        ['limit' => 198347.0, 'rate' => 5.0, 'abate' => 6491.02],
        ['limit' => 330539.0, 'rate' => 7.0, 'abate' => 10457.96],
        ['limit' => 660982.0, 'rate' => 8.0, 'abate' => 13763.35],
        ['limit' => 1150853.0, 'rate' => 6.0, 'abate' => null], // taxa única
        ['limit' => null, 'rate' => 7.5, 'abate' => null],      // taxa única
    ],

    // Confirmação da tabela de IMT pela L&F. Enquanto for `false`, a página de
    // resultados mostra o aviso "IMT e Imposto do Selo são ESTIMATIVAS, ainda
    // por confirmar". Um administrador confirma a tabela na página de
    // configuração e o aviso passa a "tabela confirmada pela L&F em <data>".
    'imt_confirmed' => false,
    'imt_confirmed_at' => null,

    // H-A — impressão digital (SHA-256) dos escalões de IMT e das taxas de Selo
    // que estavam em vigor quando a L&F confirmou. A página de resultados só
    // mostra "confirmada pela L&F em <data>" se esta impressão continuar a bater
    // certo com os valores em vigor; qualquer alteração desfaz a confirmação.
    // Sem isto, a confirmação da Alice ficava a atestar a tabela que o Bruno
    // mudou a seguir. Ver CreditSimulatorSettings::fingerprint().
    'imt_confirmed_fingerprint' => null,

    // ---------------------------------------------------------------- TAEG
    //
    // A TAEG é CALCULADA (taxa interna de rendibilidade dos fluxos do
    // consumidor — ver CreditSimulatorService::taeg()), nunca escrita à mão.
    // O que é configurável é: mostrá-la ou não, o exemplo representativo, e
    // QUE encargos entram no cálculo.
    //
    // SAI DESLIGADA DE ORIGEM (decisão do Francisco, 29/08). A TAEG que
    // calculamos é um limite INFERIOR: há encargos que a lei manda incluir e
    // que não modelamos (seguro multirriscos, comissão de processamento da
    // prestação, manutenção de conta) e que só a fariam subir. Uma TAEG
    // subestimada na página pública de um intermediário de crédito registado é
    // exposição que nenhuma configuração corrige. Ligá-la é um interruptor em
    // /admin/definicoes-simulador-credito — um ato deliberado de quem leu isto,
    // depois de a L&F decidir ou de os encargos em falta serem modelados.
    'taeg_enabled' => false,

    // Encargos incluídos no custo total do crédito. Os defaults seguem o
    // DL 74-A/2017 (art. 15.º): entram os encargos do CRÉDITO conhecidos do
    // mutuante; ficam de fora os custos notariais e os impostos da AQUISIÇÃO
    // do imóvel (IMT e Selo verba 1.1), que se pagariam com ou sem crédito.
    // A prestação (capital + juros) entra sempre — é o próprio crédito.
    'taeg_charges' => [
        'seguro_vida' => true,            // exigido para conceder o crédito
        'custos_contratuais' => true,     // comissões bancárias (avaliação, dossier, formalização)
        'dpa' => false,                   // custos notariais — excluídos por lei
        'imposto_selo_credito' => true,   // Selo verba 17.1 sobre o capital mutuado
        'impostos_aquisicao' => false,    // IMT + Selo verba 1.1 — custo da compra, não do crédito
    ],

    // Exemplo representativo (texto livre, mostrado junto aos resultados).
    // Vazio por defeito: um exemplo errado é pior do que exemplo nenhum — o
    // texto é escrito por quem responde pelo compliance.
    'taeg_exemplo_representativo' => '',

    // Vista "Até fim do empréstimo" / "Custo total da operação" na página
    // PÚBLICA. O simulador interno mostra-a sempre.
    'show_total_cost_public' => true,

    // Interruptor geral da superfície PÚBLICA do simulador (/simular-credito).
    //
    // A página pública é a superfície mais arriscada que temos: depende de uma
    // chamada SOAP externa à Real Vida e mostra números fiscais a clientes. Se
    // uma das duas coisas se portar mal, sem este interruptor o único remédio
    // era um deploy. Desligado, as rotas públicas respondem com uma página
    // "temporariamente indisponível" em português (nunca um 404), não se captura
    // nenhum lead, e o simulador INTERNO continua a funcionar — a equipa não
    // perde a ferramenta por a página pública estar em pausa.
    //
    // LF-1598 (André, 04/11) — LIGADO a partir desta versão. Entre 01/09 e esta
    // versão saiu desligado (Opção A) à espera de a L&F confirmar IMT, TAEG e
    // custo total; a L&F valida esses valores já com a página no ar.
    //
    // Este valor é só o de fábrica. Em runtime vale a linha `simulador_publico_ativo`
    // de `credit_simulator_settings` (CreditSimulatorSettings::apply() puxa-a
    // para a config em cada pedido), que é o que o interruptor em
    // Administração → Simulador de Crédito grava — a L&F pode desligá-lo outra
    // vez aí. Nas bases onde a linha já existia desligada, a migração
    // 2026_11_05_100000 liga-a, mas só se ninguém a tiver gravado.
    'simulador_publico_ativo' => true,
];
