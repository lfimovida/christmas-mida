<?php

return [
    // Deliberately curated validation sets. Adding an entry never triggers
    // discovery: every document and official representation is explicit.
    'manifests' => [
        'lf-validation-2026-09' => [
            [
                'series' => 'I',
                'part' => null,
                'title' => 'Decreto-Lei n.º 79/2026 - Diário da República n.º 53/2026, Série I de 2026-03-17',
                'description' => 'Presidência do Conselho de Ministros Regulamenta a Lei n.º 75/2021, de 18 de novembro, que reforça o acesso ao crédito e contrato de seguros por pessoas que tenham superado ou mitigado situações de risco agravado de saúde ou de deficiência, proibindo práticas discriminatórias e consagrando o direito ao esquecimento.',
                'origin_institution' => 'Presidência do Conselho de Ministros',
                'official_url' => 'https://data.dre.pt/eli/dec-lei/79/2026/03/17/p/dre/pt/pdf',
            ],
            [
                'series' => 'I',
                'part' => null,
                'title' => 'Decreto-Lei n.º 81-C/2017 - Diário da República n.º 130/2017, 2.º Suplemento, Série I de 2017-07-07',
                'description' => 'Finanças Aprova o regime jurídico que estabelece os requisitos de acesso e de exercício da atividade de intermediário de crédito e da prestação de serviços de consultoria, transpondo parcialmente a Diretiva 2014/17/UE.',
                'origin_institution' => 'Finanças',
                'official_url' => 'https://data.dre.pt/eli/dec-lei/81-c/2017/07/07/p/dre/pt/pdf',
            ],
            [
                'series' => 'I',
                'part' => null,
                'title' => 'Lei n.º 83/2017 - Diário da República n.º 159/2017, Série I de 2017-08-18',
                'description' => 'Assembleia da República Estabelece medidas de combate ao branqueamento de capitais e ao financiamento do terrorismo, transpõe parcialmente as Diretivas 2015/849/UE e 2016/2258/UE.',
                'origin_institution' => 'Assembleia da República',
                'official_url' => 'https://data.dre.pt/eli/lei/83/2017/08/18/p/dre/pt/pdf',
            ],
            [
                'series' => 'II',
                'part' => 'E',
                'title' => 'Norma Regulamentar da Autoridade de Supervisão de Seguros e Fundos de Pensões n.º 6/2024-R - Diário da República n.º 177/2024, Série II de 2024-09-12',
                'description' => 'Autoridade de Supervisão de Seguros e Fundos de Pensões Sistema de governação das entidades gestoras de fundos de pensões.',
                'origin_institution' => 'Autoridade de Supervisão de Seguros e Fundos de Pensões',
                'official_url' => 'https://files.diariodarepublica.pt/2s/2024/09/177000000/0017400245.pdf',
            ],
            [
                'series' => 'II',
                'part' => 'E',
                'title' => 'Aviso do Banco de Portugal n.º 1/2022 - Diário da República n.º 109/2022, Série II de 2022-06-06',
                'description' => 'Banco de Portugal Estabelece os aspetos necessários a assegurar o cumprimento dos deveres preventivos do branqueamento de capitais e do financiamento do terrorismo, no âmbito da atividade das entidades financeiras sujeitas à supervisão do Banco de Portugal.',
                'origin_institution' => 'Banco de Portugal',
                'official_url' => 'https://files.diariodarepublica.pt/2s/2022/06/109000000/0009100152.pdf',
            ],
            [
                'series' => 'II',
                'part' => 'E',
                'title' => 'Aviso do Banco de Portugal n.º 3/2024 - Diário da República n.º 108/2024, Série II de 2024-06-05',
                'description' => 'Banco de Portugal Procede à alteração do Aviso do Banco de Portugal n.º 1/2022, de 6 de junho.',
                'origin_institution' => 'Banco de Portugal',
                'official_url' => 'https://files.diariodarepublica.pt/2s/2024/06/108000000/0013400135.pdf',
            ],
        ],
        // LF-101012 (8/12 demo, DEV 16/11): «regras da ASF para a distribuição de
        // seguros» answered with NR 6/2026-R (DORA) and NR 6/2024-R (pension funds),
        // the only ASF acts indexed. The distribution regime itself was missing.
        'lf-distribution-2026-11' => [
            [
                'series' => 'I',
                'part' => null,
                'title' => 'Lei n.º 7/2019 - Diário da República n.º 11/2019, Série I de 2019-01-16',
                'description' => 'Assembleia da República Aprova o regime jurídico da distribuição de seguros e de resseguros, transpondo a Diretiva (UE) 2016/97, altera a Lei n.º 147/2015, de 9 de setembro, que aprova o regime jurídico de acesso e exercício da atividade seguradora e resseguradora.',
                'origin_institution' => 'Assembleia da República',
                'official_url' => 'https://data.dre.pt/eli/lei/7/2019/01/16/p/dre/pt/pdf',
            ],
        ],
    ],
];
