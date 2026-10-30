<?php

use App\Support\EnvDefault;

return [
    'enabled' => EnvDefault::get('MIDA_TICKET_AUTO_SUPPORT_ENABLED', false),
    'inform_escalation' => EnvDefault::get('MIDA_TICKET_INFORM_ESCALATION', false),

    // LF-100457 (client, 29/10: «não pode ser tão conservadora»). Only read while
    // `enabled` is on. publish_answers: a validated answer goes to the author as an
    // automatic MIDA reply with «Resolveu / Não resolveu» (false = every answer stays
    // an internal draft for a manager, the 27/10 behaviour).
    'publish_answers' => EnvDefault::get('MIDA_TICKET_AUTO_PUBLISH_ANSWERS', true),
    // The answer may use general platform/sector knowledge besides the manual; any
    // part that is not from the manual is marked «isto não vem do manual».
    'general_knowledge' => EnvDefault::get('MIDA_TICKET_GENERAL_KNOWLEDGE', true),
    // Minimum similarity of a manual passage (0-1). The MIDA chat uses 0.25.
    'manual_min_score' => (float) EnvDefault::get('MIDA_TICKET_MANUAL_MIN_SCORE', 0.25),
    // The scheduler drains the `mida_tickets` queue every minute (routes/console.php).
    // false when a dedicated `queue:work mida_tickets` worker runs instead.
    'scheduled_worker' => EnvDefault::get('MIDA_TICKET_SCHEDULED_WORKER', true),
];
