<?php

// LF-100212 — verificações determinísticas da extração da FINE.
//
// O «Rever» da revisão da FINE dependia só da confiança que o próprio modelo
// declara, e o modelo responde 1,0 quase sempre: um valor errado de que ele
// tem a certeza aparecia a 100 %. Estas verificações correm no servidor, na
// normalização (FineFieldMapper / FineValueChecks), e baixam a confiança do
// campo para 0,5 com o motivo em pt-PT — o diálogo mostra «Rever» e o motivo.
//
// Os intervalos são LARGOS de propósito: servem para apanhar uma leitura
// grosseiramente errada (um campo trocado, uma fração em vez de percentagem,
// um prazo em anos lido como meses), não para julgar a oferta do banco.
// Medido no DEV (cópia de prod, 26/10/2026, 100 extrações concluídas = 102
// cenários, só agregados): spread 0,5–1,99 %; TAN 2,25–4,55 %; taxa fixa
// 2,25–4,55 %; prazo 288–444 meses; montante 50 000–280 000 €; prestação
// 118,75–1 422 €; TAN − spread 1,6–2,71. O esquema da FINE não tem TAEG/MTIC
// nem o valor do indexante (só o nome), por isso não há intervalo para eles.
//
// Os intervalos são POR TIPO DE CRÉDITO (funding_proposals.financing_type):
// os de cima são de crédito habitação. Um crédito pessoal a 9,5 % em 48 meses
// ou um spread empresarial de 4,5 % são normais e não podem ir para «Rever».
// No DEV não há FINEs de Crédito Pessoal, Consumo ou Empresarial (as 3 dos
// processos «Crédito Pessoal» são as FINEs de habitação de amostra), por isso
// esses tipos ficam SEM verificação de intervalo até haver dados reais. A
// verificação prestação × anuidade vale para todos os tipos.
//
// Ficheiro simples (sem env): é lido por config('fine_checks') e, nos testes
// unitários sem aplicação, diretamente (FineValueChecks::defaults()).

return [
    // Intervalos plausíveis por perfil: campo da FINE => [mínimo, máximo], inclusive.
    'ranges' => [
        'habitacao' => [
            // Pontos percentuais. Um spread 0 existe (ofertas promocionais); entre
            // 0 e 0,1 sem «%» já vai para «Rever» pelo N5 (0,05 % ou 5 %?). Acima
            // de 4 % é quase de certeza outro número (a TAN, a TAEG, o LTV).
            'spread' => [0.0, 4.0],
            // Euribor mínima histórica (-0,6 %) + spread mínimo dá ~0 %; Euribor
            // máxima recente (~4,2 %, 2023) + spread de 4 % dá ~8,2 %.
            'tan' => [0.3, 8.5],
            'taxa_fixa_taxa' => [0.3, 8.5],
            // Meses. 480 = 40 anos, o prazo máximo da recomendação macroprudencial
            // do Banco de Portugal; abaixo de 5 anos não é crédito habitação.
            'prazo_meses' => [60, 480],
            // Euros.
            'montante_credito' => [10000, 5000000],
            // Euros por mês (prestação do período inicial).
            'prestacao' => [50, 20000],
        ],
    ],

    // Tipo de crédito do processo => perfil de intervalos; null = sem
    // verificação de intervalo (sem dados no DEV para os escolher).
    'range_profile_by_type' => [
        'Financiamento a 100%' => 'habitacao',
        'Nova Aquisição' => 'habitacao',
        'Transferência' => 'habitacao',
        'Crédito Pessoal' => null,
        'Crédito ao Consumo' => null,
        'Crédito Empresarial' => null,
    ],

    // Tipo vazio ou texto livre antigo («Aquisição», «Transferência BBVA»,
    // «Construção - Linha de Crédito»): no DEV são todos variantes de crédito
    // habitação, e a FINE é a ficha do crédito habitação.
    'default_range_profile' => 'habitacao',

    // TAN − spread = o indexante que a TAN implica, SÓ numa taxa variável: numa
    // mista ou fixa a TAN é a do período fixo e não tem de bater. Fora disto,
    // a TAN ou o spread estão mal lidos (ex.: trocados). Euribor histórica:
    // -0,6 % (2021) a ~4,2 % (2023), com folga.
    'implied_index' => [-0.6, 4.5],

    // Prestação vs. a anuidade calculada com montante, taxa (TAN ou taxa fixa)
    // e prazo: diferença relativa máxima. No DEV, 91 de 102 cenários batem a
    // menos de 1 %, um a 3 %, e os outros 10 ficam a 7,8 % ou mais — leituras
    // incoerentes (prestação de carência, a TAN da parte variável sem a taxa
    // fixa, a prestação de outro cenário). 5 % fica no meio desse intervalo.
    'installment_tolerance' => 0.05,

    // Montante da FINE vs. o pedido no processo (loan_capital, senão
    // requested_capital): diferença relativa a partir da qual o diálogo deixa
    // uma NOTA (sem «Rever» nem descida de confiança). O banco pode financiar
    // menos do que o pedido (limite de LTV), e o pedido pode estar desatualizado.
    'process_amount_tolerance' => 0.30,
];
