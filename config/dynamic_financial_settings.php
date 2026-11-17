<?php

return [
    // LF confirmed monthly averages for credit and housing life insurance.
    // Set null to disable collection; daily fixing is a different series.
    'euribor_frequency' => 'monthly_average',
    // One external fetch per source; each consumer has independent proposals.
    'bpstat_consumers' => [
        'rates.euribor_6m' => ['rates.euribor_6m'],
        'rates.euribor_12m' => ['rates.euribor_12m', 'vh_default_euribor'],
    ],
    'dre_enabled' => true,
    // Additional in-app recipients may read proposals, but cannot approve them.
    'recipient_user_ids' => [],
];
