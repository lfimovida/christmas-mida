<?php

use App\Support\EnvDefault;

return [
    'enabled' => EnvDefault::get('MIDA_TICKET_AUTO_SUPPORT_ENABLED', false),
    'inform_escalation' => EnvDefault::get('MIDA_TICKET_INFORM_ESCALATION', false),

];
