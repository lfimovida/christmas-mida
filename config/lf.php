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
        // LF-1380 — aterra no próprio dashboard (separador Pessoal), como o
        // Coordenador Nacional; sem isto caía no dashboard de Consultor.
        'OperationsDirector' => 'people',
        'MarketingDirector' => '',
        'CEO' => '',
        'AcademyDirector' => '',
        'CreditManager' => '',
        'NorthCoordinator' => '',
        'SouthCoordinator' => ''
    ],

    // Instante a partir do qual TODOS os pontos de criação de processo passaram
    // a despachar consentimentos RGPD (o consentimento por titular entrou a
    // 22/05/2026; o último ponto de entrada, o formulário público de
    // Financiamento, só a 01/06, em main a 02/06 — usa-se uma semana de folga
    // para cobrir o intervalo até ao deploy).
    //
    // Lido UMA vez, pela migração 2026_08_30_090000, para marcar
    // proposals.rgpd_consent_flow_exempt nos processos genuinamente anteriores
    // ao fluxo. Em runtime ninguém compara datas: lê-se a coluna. Ajustar aqui
    // (ou por LF_RGPD_CONSENT_FLOW_LIVE_AT) ANTES de correr a migração se os
    // dados de produção disserem outra coisa.
    'rgpd_consent_flow_live_at' => env('LF_RGPD_CONSENT_FLOW_LIVE_AT', '2026-06-08 00:00:00'),

    // Seconds between counted visits to the same feature by the same user
    // (CountFeatureVisit). Keeps an F5 burst from inflating the "Navegar por
    // objetivo" ranking. Set to 0 locally to test without waiting.
    'feature_visit_throttle' => env('LF_FEATURE_VISIT_THROTTLE', 600),

    // Painéis (/painel) para quem não é CEO/CreditManager/FinancialDirector.
    // Estava num env() dentro de routes/web.php, que o `config:cache` esvazia.
    // LF-100161 — env() de propósito, com o comportamento de sempre: não
    // definida abre, VAZIA fecha (é o que o Coolify entrega hoje quando o campo
    // está em branco). Razão em EMPTY_IS_NOT_UNSET, ComposeEnvDefaultsTest.
    'dashboards_available' => filter_var(env('DASHBOARDS_AVAILABLE', true), FILTER_VALIDATE_BOOLEAN),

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
    ],

    // Instante a partir do qual o consentimento RGPD passou a ser POR TITULAR
    // (5a47935f6, em main a 22/05/2026 17:51 WEST). Antes disso o fluxo criava
    // UM consentimento, do 1.º titular, e mais nenhum — por isso um processo
    // com dois titulares dessa janela tem, de propósito, uma única linha.
    //
    // Lido por Proposal::pendingRgpdHolderNames() (via
    // holderNamesWithoutConsentRow) para NÃO exigir uma linha por titular aos
    // processos anteriores ao regime por titular. A data é o único sinal que
    // distingue esses processos da avaria LF-100147 — a forma dos dados é
    // idêntica nos dois casos.
    //
    // Usa-se 08/06/2026, a mesma fronteira "o fluxo RGPD já estava todo em
    // produção" adotada no PR #202, e não 22/05: dá folga para o intervalo
    // entre o commit em main e o deploy. Alargar a data protege processos
    // antigos; encurtá-la apanha mais processos avariados.
    'rgpd_per_holder_consent_live_at' => env('LF_RGPD_PER_HOLDER_CONSENT_LIVE_AT', '2026-06-08 00:00:00'),
];
