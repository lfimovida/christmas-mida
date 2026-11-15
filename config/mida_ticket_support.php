<?php

use App\Support\EnvDefault;

return [
    'enabled' => EnvDefault::get('MIDA_TICKET_AUTO_SUPPORT_ENABLED', false),
    'inform_escalation' => EnvDefault::get('MIDA_TICKET_INFORM_ESCALATION', false),

    // LF-100457 (client, 29/10: «não pode ser tão conservadora»). Only read while
    // `enabled` is on, and all OFF by default: with only the master switch on, the
    // flow is the 27/10 one (every answer an internal draft for a manager, manual only,
    // score 0.5). DEV turns them on for validation.
    // publish_answers: a validated answer goes to the author as an automatic MIDA reply
    // with «Resolveu / Não resolveu».
    'publish_answers' => EnvDefault::get('MIDA_TICKET_AUTO_PUBLISH_ANSWERS', false),
    // General knowledge, only for topics outside the LF platform; the page marks such a
    // reply «não vem do manual» from the comment's manual_coverage.
    'general_knowledge' => EnvDefault::get('MIDA_TICKET_GENERAL_KNOWLEDGE', false),
    // Minimum similarity of a manual passage (0-1). The MIDA chat uses 0.25.
    'manual_min_score' => (float) EnvDefault::get('MIDA_TICKET_MANUAL_MIN_SCORE', 0.5),
    // A second model call checks every answer: with sources, the cited passage must support
    // each LF instruction; without sources, the answer must make no claim about the platform.
    // Always on while publish_answers is on (it runs in the publish path, on the exact text);
    // this flag only turns it on for internal drafts (MidaTicketSuggestionService::semanticCheckEnabled()).
    'semantic_check' => EnvDefault::get('MIDA_TICKET_SEMANTIC_CHECK'),
    // The scheduler drains the `mida_tickets` queue every minute (routes/console.php).
    // false when a dedicated `queue:work mida_tickets` worker runs instead.
    'scheduled_worker' => EnvDefault::get('MIDA_TICKET_SCHEDULED_WORKER', true),
];
