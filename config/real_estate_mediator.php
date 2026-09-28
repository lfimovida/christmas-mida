<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Real-estate mediation identity and contacts
    |--------------------------------------------------------------------------
    |
    | What the owner-facing real-estate emails and the public real-estate pages
    | show in their footer, instead of the credit-intermediation identity
    | (config/credit_intermediary.php). Before this file those surfaces told a
    | property owner to write to financiamento@ in Portimão and showed him the
    | Banco de Portugal registration — a different activity and a different
    | company.
    |
    | Read through App\Support\RealEstateMediator; React receives it as the
    | shared Inertia prop `realEstateMediator`. No env() below: dev and
    | production make the same declaration.
    |
    | The entity, NIF and sede are the group's, as the public site footer has
    | always shown them. Contacts per Ricardo, 23/09/2026.
    |
    */

    'entity' => 'GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA',

    'nif' => '515326720',

    'address' => 'Regia Douro Park, Edif. Incubadora, Sala Cowork, 5000-033 Andrães',

    'maps_url' => 'https://www.google.com/maps/search/?api=1&query=Regia-Douro+Park,+Vila+Real,+Portugal,+5000-033',

    'email' => 'imobiliaria@lfimovida.pt',

    // Display form, dialable form and the WhatsApp id of the same number.
    'phone' => '+351 912 653 866',
    'phone_e164' => '+351912653866',
    'whatsapp' => '351912653866',

    /*
    | A mediadora imobiliária has to show its AMI licence number (Lei 15/2013).
    | Still to be confirmed by L&F: while null the disclosure simply leaves the
    | licence out rather than printing a placeholder number.
    */
    'ami_license' => null,

];
