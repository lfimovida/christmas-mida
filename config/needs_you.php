<?php

/*
|--------------------------------------------------------------------------
| LF-1710 — motor «Precisa de ti»: o catálogo de fornecedores
|--------------------------------------------------------------------------
|
| Uma lista ordenada de classes (código, não dados): a ordem é a de desempate
| quando duas prioridades são iguais. Cada página inicial pede as chaves que
| mostra (NeedsYouService::for($user, $only)); a Mida pede todas. Um
| fornecedor fora desta lista não corre para ninguém. O interruptor é
| config('features.needs_you') (Features::needsYou()), não está aqui.
|
*/

return [

    'providers' => [
        App\Services\NeedsYou\Providers\CommissionCloseStepProvider::class,        // #12
        App\Services\NeedsYou\Providers\DeedsToRegisterProvider::class,           // C1 §3 linha 2 (LF-1687)
        App\Services\NeedsYou\Providers\RvsSyncStaleProvider::class,              // #18
        App\Services\NeedsYou\Providers\LeadsUnowned24hProvider::class,           // #3
        App\Services\NeedsYou\Providers\UsersWithoutSupervisorProvider::class,    // #16
        App\Services\NeedsYou\Providers\CreditWithoutGcProvider::class,           // #11
        App\Services\NeedsYou\Providers\InsurerProposalsStalledProvider::class,   // #17
        App\Services\NeedsYou\Providers\LeadInCentreProvider::class,              // #2
        App\Services\NeedsYou\Providers\CommissionReceiptDueProvider::class,      // #13
        App\Services\NeedsYou\Providers\CreditPendingOnConsultantProvider::class, // #4
        App\Services\NeedsYou\Providers\MonthlyCommitmentUnfilledProvider::class, // #14
        App\Services\NeedsYou\Providers\CreditDocsToValidateProvider::class,      // #5
        App\Services\NeedsYou\Providers\PostTrainingCallDueProvider::class,       // #15
        App\Services\NeedsYou\Providers\CreditFineToCheckProvider::class,         // #6
        App\Services\NeedsYou\Providers\CreditReportToWriteProvider::class,       // #7
        App\Services\NeedsYou\Providers\CreditSendToBanksProvider::class,         // #8
        App\Services\NeedsYou\Providers\CreditPendingOnGcProvider::class,         // #9
    ],

    /** Linhas por grupo nas páginas iniciais («+ N» liga a moreUrl). */
    'items_per_group' => 3,

];
