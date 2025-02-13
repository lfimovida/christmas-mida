<?php

return [

    'first_year_commissions' => [
        'Consultant' => [
            [
                'base_commission' =>  0.05,
                'complementary_commission' => 0.05,
                'insurance_types_slugs' => ['home-life', 'full-life']
            ],
            [
                'base_commission' =>  0.10,
                'complementary_commission' => 0.10,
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
                'insurance_types_slugs' => ['home-life', 'full-life']
            ]

        ],
        'Coordinator' => [
            [
                'base_commission' => 0.04,
                'complementary_commission' => 0.04,
                'insurance_types_slugs' => ['home-life', 'full-life']
            ],
            [
                'base_commission' => 0.02,
                'complementary_commission' => 0.02,
                'insurance_types_slugs' => ['home-life', 'full-life']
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
                'insurance_types_slugs' => ['home-life', 'full-life']
            ]
        ]
    ],

    'unlocked_wallet_commitions' => [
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

    'rappel' => [
        'Consultant' => [
            'values' => [
                '1000' => 100,
                '2000' => 250,
                '3000' => 500,
                '4000' => 700,
                '5000' => 1000,
                '7000' => 1500
            ],
            'insurance_types_slugs' => ['health-hospitalization', 'personal-accidents']
        ],
        'TeamDirector' => [
            'values' => [
                '6000' => 150,
                '12000' => 300,
                '18000' => 500,
                '24000' => 800,
                '30000' => 1000
            ],
            'insurance_types_slugs' => ['health-hospitalization', 'personal-accidents']
        ]
    ],

    'splitting_factor_for_months_to_pay' => [
        'Mensal' => 1,
        'Semestral' => 6,
        'Trimestral' => 3,
        'Anual' => 12
    ],
    'splitting_factor_for_comission' => [
        'Mensal' => 12,
        'Semestral'  => 6,
        'Trimestral' => 3,
        'Anual'  => 1
    ],

    'retention_fund_percentage' => 0.05

];
