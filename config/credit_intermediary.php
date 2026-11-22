<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Credit-intermediary legal disclosure (LF-100167)
    |--------------------------------------------------------------------------
    |
    | THIS IS A REGULATED STATEMENT, NOT COPY. It reproduces the registration
    | held with the Banco de Portugal under n.º 0007611. Changing a value here
    | changes what the company declares to consumers on every public page and in
    | every automatic email at once — which is the point, but it means an edit
    | needs the registration in front of you, not a guess.
    |
    | It lived, byte-for-byte, in three unrelated files until this config
    | existed: the public footer (GuestFooter.jsx), the numbered "Informação ao
    | Consumidor" box (CreditIntermediationDisclosure.jsx) and the email footer
    | (emails/partials/footer.blade.php). It drifted twice. Novo Banco was
    | missing from all three while the site advertised a product sold
    | exclusively through it, and adding it on 01/09 meant three edits in
    | lockstep with nothing to catch a miss.
    |
    | Read from PHP through App\Support\CreditIntermediary; Blade reads that (or
    | config()) directly, React receives it as the shared Inertia prop
    | `creditIntermediary`. There is deliberately NO fallback copy on the JS
    | side: a default list living in a component is the duplication this file
    | removes, so if the prop ever fails to arrive the disclosure must be
    | visibly absent rather than quietly stale.
    |
    | No env() anywhere below. These are not per-environment values — dev and
    | production make the same legal declaration.
    |
    | The mutable half of the disclosure is NOT here. The civil-liability policy
    | and the insurance-contract numbers change on renewal and live in
    | general_settings, editable by an admin in Definições Gerais (see
    | Admin\GeneralSettingsController and FinanciamentoController::show).
    |
    */

    'entity' => 'LIBERDADE FINANCEIRA, LDA',

    /*
    | NOT the credit intermediary: the insurance agent registered with the ASF
    | under n.º 419555048 (the company the public footer names on the default
    | side). It is the controller of the data on an insurance proposal, so the
    | insurance RGPD consent page (LF-1113) names it instead of `entity`.
    */
    'insurance_agent_entity' => 'GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA',

    'nif' => '517750201',

    'group' => 'GRUPO LIBERDADE FINANCEIRA',

    'bdp_registration_number' => '0007611',

    /*
    | Two forms of the same sede, on purpose. The short one is what the site
    | footer and the email legal bar have always shown; the long one is what
    | field 2 of the Informação ao Consumidor box has always shown. They already
    | differed before this file existed, in two separate components, where the
    | difference read as an accident. Keeping both here preserves the rendered
    | text exactly and makes the choice deliberate and visible in one place.
    */

    'address' => 'Rua João Pinto Delgado, Lote 17, 6º 9.D, 8500-326 Portimão',

    'address_full' => 'Rua João Pinto Delgado, Lote 17, 6º 9.D, caixa 609 - Urbanização Encosta do Vau da Rocha, 8500-326 Portimão',

    /*
    | The lenders L&F holds a contrato de vinculação with, in the order they are
    | disclosed. Spelling is the registered legal name of each institution, not
    | the short code the platform uses internally ("CGD", "CA") — the two
    | vocabularies meet through App\Support\BankNameMatcher::canonical(), never
    | through string equality.
    |
    | CreditIntermediaryDisclosureTest asserts every entry here resolves to a
    | bank present in bank_contacts, the registry the send-to-banks flow reads.
    | That is what would have caught Novo Banco being disclosed on the site
    | while not existing as a bank in the application at all.
    |
    | Adding one is a two-sided change: the contrato has to be reflected in the
    | operational registry too, or the test fails — which is the intended
    | behaviour, not an obstacle.
    */

    'lenders' => [
        'Caixa Geral de Depósitos, S.A.',
        'Banco BPI, S.A.',
        'Banco Santander Totta, S.A.',
        'Unión de Créditos Inmobiliarios, Sucursal em Portugal',
        'Caixa Central – Caixa Central de Crédito Agrícola Mútuo, C.R.L.',
        'Bankinter, S.A. - Sucursal em Portugal',
        'Novo Banco, S.A.',
    ],

];
