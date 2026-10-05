<?php

return [
    'insurances' => [
        'api_for_wallet_unlock' => [
            'Consultant' => 20000,
            'TeamDirector' => 55000
        ],

        'first_year_commissions' => [
            'Consultant' => [
                [
                    'base_commission' =>  0.12,
                    'complementary_commission' => 0.12,
                    'insurance_types_slugs' => ['home-life', 'full-life']
                ],
                [
                    'base_commission' =>  0.12,
                    'complementary_commission' => 0.12,
                    'insurance_types_slugs' => ['health-hospitalization', 'personal-accidents']
                ]
            ],
            'TeamDirector' => [
                [
                    'base_commission' =>  0.07,
                    'complementary_commission' => 0.07,
                    'insurance_types_slugs' => ['home-life', 'full-life']
                ],
                [
                    'base_commission' =>  0.03,
                    'complementary_commission' => 0.03,
                    'insurance_types_slugs' => ['health-hospitalization', 'personal-accidents']
                ]
            ],
            'JuniorDistrictDirector' => [
                [
                    'base_commission' => 0.06,
                    'complementary_commission' => 0.06,
                    'insurance_types_slugs' => ['home-life', 'full-life']
                ],
                [
                    'base_commission' => 0.02,
                    'complementary_commission' => 0.02,
                    'insurance_types_slugs' => ['health-hospitalization', 'personal-accidents']
                ]

            ],
            'Coordinator' => [
                [
                    'base_commission' => 0.00,
                    'complementary_commission' => 0.00,
                    'insurance_types_slugs' => ['home-life', 'full-life']
                ],
                [
                    'base_commission' => 0.00,
                    'complementary_commission' => 0.00,
                    'insurance_types_slugs' => ['health-hospitalization', 'personal-accidents']
                ]
            ],
            'OperationsDirector' => [
                [
                    'base_commission' => 0.00,
                    'complementary_commission' => 0.00,
                    'insurance_types_slugs' => ['home-life', 'full-life']
                ],
                [
                    'base_commission' => 0.00,
                    'complementary_commission' => 0.00,
                    'insurance_types_slugs' => ['health-hospitalization', 'personal-accidents']
                ]
            ]
        ],

        'unlocked_wallet_commissions' => [
            'Consultant' => [
                [
                    'base_commission' =>  0.10,
                    'complementary_commission' => 0.05,
                    'insurance_types_slugs' => ['home-life', 'full-life']
                ],
                [
                    'base_commission' =>  0.05,
                    'complementary_commission' => 0.05,
                    'insurance_types_slugs' => ['health-hospitalization', 'personal-accidents']
                ]
            ],
            'TeamDirector' => [
                [
                    'base_commission' =>  0.015,
                    'complementary_commission' => 0.015,
                    'extra_base_commission' => 0.06,
                    'extra_complementary_commission' => 0.06,
                    'insurance_types_slugs' => ['home-life', 'full-life']
                ],
                [
                    'base_commission' =>  0.015,
                    'complementary_commission' => 0.015,
                    'extra_base_commission' => 0.05,
                    'extra_complementary_commission' => 0.05,
                    'insurance_types_slugs' => ['health-hospitalization', 'personal-accidents']
                ]

            ],
        ],

        'global_commissions' => [
            'JuniorDistrictDirector' => [
                [
                    'base_commission' => 0.06,
                    'complementary_commission' => 0.06,
                    'insurance_types_slugs' => ['home-life', 'full-life']
                ],
                [
                    'base_commission' => 0.02,
                    'complementary_commission' => 0.02,
                    'insurance_types_slugs' => ['health-hospitalization', 'personal-accidents']
                ]

            ],
            'NationalCoordinator' => [
                [
                    'base_commission' => 0.04,
                    'complementary_commission' => 0.04,
                    'insurance_types_slugs' => ['home-life', 'full-life']
                ],
                [
                    'base_commission' => 0.02,
                    'complementary_commission' => 0.02,
                    'insurance_types_slugs' => ['health-hospitalization', 'personal-accidents']
                ]
            ],
            'OperationsDirector' => [
                [
                    'base_commission' => 0.02,
                    'complementary_commission' => 0.02,
                    'insurance_types_slugs' => ['home-life', 'full-life']
                ],
                [
                    'base_commission' => 0.01,
                    'complementary_commission' => 0.01,
                    'insurance_types_slugs' => ['health-hospitalization', 'personal-accidents']
                ]
            ]
        ],

        'rappel' => [
            'Consultant' => [
                'values' => [
                    1000 => 100,
                    2000 => 250,
                    3000 => 500,
                    4000 => 700,
                    5000 => 1000,
                    7000 => 1500
                ],
                'insurance_types_slugs' => ['home-life', 'full-life']
            ],
            'TeamDirector' => [
                'values' => [
                    6000 => 150,
                    12000 => 300,
                    18000 => 500,
                    24000 => 800,
                    30000 => 1000
                ],
                'insurance_types_slugs' => ['home-life', 'full-life']
            ]
        ],

        'splitting_factor_for_months_to_pay' => [
            'Mensal' => 1,
            'Semestral' => 6,
            'Trimestral' => 3,
            'Anual' => 12
        ],
        /*
        |--------------------------------------------------------------------
        | Fator de fracionamento para comissões (LF-100149)
        |--------------------------------------------------------------------
        | Número de prestações por ano. A invariante que define esta tabela:
        |
        |   splitting_factor_for_comission[X] * splitting_factor_for_months_to_pay[X] === 12
        |
        | (prestações por ano x meses por prestação = 12 meses). Está garantida
        | pelo teste tests/Unit/Commissions/SplittingFactorInvariantTest.php.
        |
        | A tabela abaixo é a CORRETA e vigora a partir da data em
        | 'splitting_factor_corrected_from'.
        */
        'splitting_factor_for_comission' => [
            'Mensal' => 12,
            'Semestral'  => 2,
            'Trimestral' => 4,
            'Anual'  => 1
        ],

        /*
        | TABELA LEGADA — OS VALORES ABAIXO ESTÃO ERRADOS E ESTÃO AQUI DE
        | PROPÓSITO. NÃO "CORRIGIR".
        |
        | Até à data de corte o sistema usou, por engano, a tabela
        | 'splitting_factor_for_months_to_pay' (meses por prestação) como
        | divisor das comissões de carteira: Semestral 6 em vez de 2 e
        | Trimestral 3 em vez de 4 — violando a invariante acima.
        |
        | Por decisão do André (30/08/2026) os meses já fechados NÃO são
        | recalculados. Estes valores são preservados para que a regeração de
        | um mês fechado reproduza exatamente o que foi pago na altura.
        | Apagá-los ou "corrigi-los" faria os meses fechados passar a gerar
        | números diferentes dos que foram efetivamente pagos.
        */
        'splitting_factor_for_comission_legacy' => [
            'Mensal' => 12,
            'Semestral'  => 6,
            'Trimestral' => 3,
            'Anual'  => 1
        ],

        /*
        | Data de corte: a partir deste dia (inclusive) usa-se a tabela
        | corrigida; antes dele, a tabela legada. 2026-09-01 = primeiro dia do
        | primeiro mês de comissões ainda não iniciado à data da correção
        | (30/08/2026), para não partir nenhum mês a meio.
        */
        'splitting_factor_corrected_from' => '2026-09-01',

    ],

    'fundings' => [
        'royal' => [
            'Consultant' => [
                'threshold' => 129999,
                'percentage_below' => 0.003,
                'percentage_qualified' => 0.001,
                'values' => [
                    130000 => 400,
                    250000 => 900,
                    400000 => 1400,
                    600000 => 2000,
                    750000 => 3000
                ]
            ],
            'TeamDirector' => [
                'threshold' => 299999,
                'percentage_below' => 0.001,
                'percentage_qualified' => 0.0005,
                'values' => [
                    300000 => 300,
                    600000 => 600,
                    1000000 => 1200,
                    1600000 => 2000,
                    2500000 => 4000
                ]
            ]
        ],

        'global_commissions' => [
            'JuniorDistrictDirector' => 0.0004
        ],

        // 12-month deed_amount target shown on the personal dashboard progress
        // bar, measured against the deeds of the last 12 rolling months (LF-1390).
        // Overridable per role in commission_settings (category funding_target,
        // setting_key annual_amount).
        'annual_target' => [
            'default' => 375000,
        ],

        // DEPRECATED (LF-148): the structure-based override was superseded by
        // the per-process fee below. Kept only so historical regenerations of
        // pre-LF-148 months keep resolving the old setting row.
        'credit_team_override' => [
            'CreditTeamManager' => 0.00225,
        ],

        // Gestor(a) de Crédito (CreditTeamManager) per-process fee (LF-148):
        // a flat fee on the deed amount (montante escriturado) of every credit
        // process ASSIGNED to her (proposals.credit_manager_id) that hits the
        // commission trigger in the month. 0.0025 = 0,25%. No retention on
        // this fee.
        'credit_gc_process_fee' => [
            'CreditTeamManager' => 0.0025,
        ],

    ],

    'retention_fund_percentage' => 0.05,
    'retention_fund_cap' => 1000.0,
];
