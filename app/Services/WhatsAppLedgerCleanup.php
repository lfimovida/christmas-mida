<?php

namespace App\Services;

use App\Models\Policy;
use App\Models\Proposal;
use App\Models\WhatsAppMessage;
use App\Services\TeamWhatsApp\Conversation;
use App\Services\TeamWhatsApp\TeamMeetings;
use Illuminate\Support\Facades\DB;

/**
 * LF-100389 — what goes with a record's WhatsApp when the record is deleted,
 * in one place, called by the models' delete hooks (Proposal, Policy,
 * RealEstateProcess). No foreign key does it: whatsapp_messages.proposal_id is
 * nullOnDelete (rows would survive with the client's number, text and files,
 * reachable by no screen) and dev has MyISAM tables, where nothing cascades.
 *
 *  - A proposal (credit or insurance): every WhatsApp row of it, whatever
 *    the sector — transcription and media columns go with the row — and, once
 *    the delete commits, its conversation files (WhatsAppMediaService, as the
 *    credit deletes did by hand); plus the meetings and recording consent of
 *    an insurance proposal's Comunicações.
 *  - A policy: without a proposal, its own conversation; with one, what is
 *    still keyed on the policy moves to the proposal (the conversation is the
 *    proposal's and stays, Ricardo 23/11/2026).
 *  - A real-estate process: its conversation, meetings and consent.
 */
final class WhatsAppLedgerCleanup
{
    /** Proposal::deleting — before the row goes, so the foreign key has not nulled proposal_id yet. */
    public static function proposal(Proposal $proposal): void
    {
        $id = (int) $proposal->id;
        TeamMeetings::forgetSubject(Conversation::SUBJECT_PROPOSAL, $id);
        WhatsAppMessage::allSectors()->where('proposal_id', $id)->delete();

        // The files after the commit (immediately when there is no
        // transaction): a rolled-back delete keeps its rows and must keep the
        // files they point at. Without the rows and the process, no RGPD
        // withdrawal would reach them again.
        DB::afterCommit(fn () => WhatsAppMediaService::purgeFilesFor($id));
    }

    /** Policy::deleted. */
    public static function policy(Policy $policy): void
    {
        $proposal = $policy->proposal_id
            ? Proposal::query()->whereKey($policy->proposal_id)->insurance()->first()
            : null;
        if ($proposal === null) {
            self::subject(WhatsAppMessage::SUBJECT_POLICY, (int) $policy->id);

            return;
        }

        WhatsAppMessage::allSectors()->where('subject_type', WhatsAppMessage::SUBJECT_POLICY)->where('subject_id', $policy->id)
            ->update(['proposal_id' => $proposal->id, 'subject_type' => null, 'subject_id' => null]);
        TeamMeetings::handOver(WhatsAppMessage::SUBJECT_POLICY, (int) $policy->id, Conversation::SUBJECT_PROPOSAL, (int) $proposal->id);
    }

    /** A record without a proposal (a legacy policy, a real-estate process): its conversation, meetings and consent. */
    public static function subject(string $subjectType, int $subjectId): int
    {
        TeamMeetings::forgetSubject($subjectType, $subjectId);

        return WhatsAppMessage::allSectors()->where('subject_type', $subjectType)->where('subject_id', $subjectId)->delete();
    }
}
