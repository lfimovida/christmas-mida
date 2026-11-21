<?php

namespace App\Support;

use App\Models\ClientContactConsent;
use App\Models\Policyholder;

/**
 * LF-1773 — what the policy and proposal pages show about the client's
 * authorisation to be contacted: the answer in force per channel, where the
 * latest came from, the history, and whether this user may change it.
 */
final class ContactConsentSummary
{
    /**
     * `never_asked`: no row at all — a proposal from before LF-1773 («Por
     * perguntar»). `email_by_default`: a newer proposal whose email was never
     * answered — authorised by default until the client answers (19/11).
     * `client_answered`: the client answered on a public page at least once.
     * `refused_all`: both «Não» in force.
     *
     * @return array{email: ?bool, whatsapp: ?bool, email_by_default: bool, client_answered: bool, refused_all: bool, origin: ?string, history: array, never_asked: bool, can_edit: bool, update_url: ?string, questions: array<string,string>}
     */
    public static function for(Policyholder $holder, bool $canEdit, ?string $updateUrl): array
    {
        $current = ClientContactConsent::currentFor($holder);
        $history = ClientContactConsent::historyFor($holder);
        $latest = $history[0] ?? null;

        return [
            'email' => $current[ClientContactConsent::CHANNEL_EMAIL],
            'whatsapp' => $current[ClientContactConsent::CHANNEL_WHATSAPP],
            'email_by_default' => $latest !== null && $current[ClientContactConsent::CHANNEL_EMAIL] === null,
            'client_answered' => ClientContactConsent::clientEverAnswered($holder),
            'refused_all' => ClientContactConsent::refusedAll($holder),
            'origin' => $latest ? $latest['source_label'] . ' · ' . $latest['at_formatted'] : null,
            'history' => $history,
            'never_asked' => $latest === null,
            'can_edit' => $canEdit && $updateUrl !== null,
            'update_url' => $canEdit ? $updateUrl : null,
            'questions' => ClientContactConsent::CONSULTANT_QUESTIONS,
        ];
    }
}
