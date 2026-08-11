<?php

return [
    'role_reference' => [
        'Consultant' => 'people',
        'TeamDirector' => 'people',
        'JuniorDistrictDirector' => 'people',
        'Coordinator' => 'people',
        'NationalCoordinator' => 'people',
        'FinancialDirector' => 'payments',
        'AdministrativeCoordinator' => 'analyse',
        'OperationsDirector' => '',
        'MarketingDirector' => '',
        'CEO' => '',
        'AcademyDirector' => '',
        'CreditManager' => '',
        'NorthCoordinator' => '',
        'SouthCoordinator' => ''
    ],

    // Seconds between counted visits to the same feature by the same user
    // (CountFeatureVisit). Keeps an F5 burst from inflating the "Navegar por
    // objetivo" ranking. Set to 0 locally to test without waiting.
    'feature_visit_throttle' => env('LF_FEATURE_VISIT_THROTTLE', 600),

    'vp_coverages' => [
        // Mandatory coverages
        ["name" => "Morte", "mandatory" => true, 'rv_code' => 0],
        ['name' => "Invalidez Absoluta e Definitiva", "mandatory" => true, 'rv_code' => 3],
        // Optional coverages
        ['name' => "Invalidez Total e Permanente 60%", "mandatory" => false, 'rv_code' => 27],
        ['name' => "Invalidez Total e Permanente 65%", "mandatory" => false, 'rv_code' => 26],
        ['name' => "Morte por Acidente", "mandatory" => false, 'rv_code' => 4],
        ['name' => "Morte por Acidente de Circulação", "mandatory" => false, 'rv_code' => 5],
        ['name' => "Subsídio Diário por Hospitalização por Acidente", "mandatory" => false, 'rv_code' => 18],
        ['name' => "Doenças Graves e Medicina de Precisão", "mandatory" => false, 'rv_code' => 52],
        ['name' => "Filhos Menores a Cargo", "mandatory" => false, 'rv_code' => 62],
        ['name' => "Lista de Espera", "mandatory" => false, 'rv_code' => 59],
        ['name' => "Subsídio de Funeral", "mandatory" => false, 'rv_code' => 63],
        // Mandatory coverages (Oferta)
        ['name' => "Médico Online", "mandatory" => true, 'rv_code' => 19],
        ['name' => "Médico ao Domicílio", "mandatory" => true, 'rv_code' => 56],
        ['name' => "Aconselhamento Médico Telefónico", "mandatory" => true, 'rv_code' => 55]
    ],
    'vh_coverages' => [
        // Mandatory coverages
        ["name" => "Morte", "mandatory" => true],
        ["name" => "Morte Por Acidente (Oferta)", "mandatory" => true],
        ['name' => "Filhos Menores a Cargo (Oferta)", "mandatory" => true],
        ['name' => "Invalidez Absoluta e Definitiva", "mandatory" => true],
        // Optional coverages
        ['name' => "Invalidez Total e Permanente 60%", "mandatory" => false],
        ['name' => "Doenças Graves", "mandatory" => false]
    ],
    'personal_accidents_coverages' => [
        // All coverages are optional - can be adjusted if business requirements change
        ["name" => "Morte", "mandatory" => false, 'rv_code' => 0],
        ['name' => "Invalidez Absoluta e Definitiva", "mandatory" => false, 'rv_code' => 3],
        ['name' => "Morte por Acidente", "mandatory" => false, 'rv_code' => 4],
        ['name' => "Morte por Acidente de Circulação", "mandatory" => false, 'rv_code' => 5],
        ['name' => "Invalidez Total e Permanente 60%", "mandatory" => false, 'rv_code' => 27],
        ['name' => "Invalidez Total e Permanente 65%", "mandatory" => false, 'rv_code' => 26],
    ]
];
