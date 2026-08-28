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

    // Imposto do Selo.
    'selo' => [
        // Verba 1.1 — 0,8% sobre o valor de aquisição.
        'aquisicao_pct' => 0.8,
        // Verba 17.1.4 — 0,6% sobre o capital mutuado (prazo >= 5 anos).
        'credito_pct' => 0.6,
    ],

    // IMT — habitação própria e permanente, Continente, tabela 2026
    // (Ofício Circulado n.º 40129/2026). Cada escalão: [limite superior,
    // taxa marginal %, parcela a abater €]. 'null' = sem limite.
    // Os dois últimos escalões são de TAXA ÚNICA (sem parcela a abater).
    'imt_hpp_continente' => [
        ['limit' => 106346.0, 'rate' => 0.0, 'abate' => 0.0],
        ['limit' => 145470.0, 'rate' => 2.0, 'abate' => 2126.92],
        ['limit' => 198347.0, 'rate' => 5.0, 'abate' => 6491.02],
        ['limit' => 330539.0, 'rate' => 7.0, 'abate' => 10457.96],
        ['limit' => 660982.0, 'rate' => 8.0, 'abate' => 13763.35],
        ['limit' => 1150853.0, 'rate' => 6.0, 'abate' => null], // taxa única
        ['limit' => null, 'rate' => 7.5, 'abate' => null],      // taxa única
    ],
];
