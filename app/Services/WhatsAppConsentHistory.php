<?php

namespace App\Services;

use App\Models\ProposalStatusHistory;

/**
 * LF-1646 — a WhatsApp permission given or withdrawn leaves a line in the
 * process history (Art. 7 proof: when, and what). One row per real change,
 * written by the public RGPD toggle and by the staff card.
 *
 * Every description starts with PREFIX, which is how the process timeline
 * (WhatsAppConsentSource) finds them, the same way PortalRobotHistory does.
 * The text names the holder only as 1.º / 2.º titular: no name, contact or IP.
 */
final class WhatsAppConsentHistory
{
    public const PREFIX = 'Consentimento WhatsApp: ';

    public static function byClient(int $proposalId, ?int $statusId, ?int $userId, bool $firstHolder, bool $granted): ProposalStatusHistory
    {
        $who = $firstHolder ? 'O 1.º titular' : 'O 2.º titular';

        return self::write($proposalId, $statusId, $userId, $who.($granted
            ? ' autorizou o contacto por WhatsApp na página pública.'
            : ' retirou a autorização de contacto por WhatsApp na página pública.'));
    }

    public static function byStaff(int $proposalId, ?int $statusId, ?int $userId, bool $firstHolder, bool $granted): ProposalStatusHistory
    {
        $holder = $firstHolder ? '1.º' : '2.º';

        return self::write($proposalId, $statusId, $userId, 'A equipa '.($granted
            ? "registou a autorização de contacto por WhatsApp do {$holder} titular."
            : "retirou a autorização de contacto por WhatsApp do {$holder} titular."));
    }

    private static function write(int $proposalId, ?int $statusId, ?int $userId, string $text): ProposalStatusHistory
    {
        return ProposalStatusHistory::create([
            'proposal_id' => $proposalId,
            'proposal_status_id' => $statusId,
            'user_id' => $userId,
            'description' => self::PREFIX.$text,
        ]);
    }
}
