<?php

namespace App\Services\TeamWhatsApp;

use App\Models\Policy;
use App\Models\Proposal;
use App\Models\RealEstateProcess;
use App\Models\WhatsAppMessage;
use Illuminate\Database\Eloquent\Builder;

/**
 * LF-100389 phase 2 — where a team conversation lives (Ricardo, 23/11/2026).
 *
 *  - Insurance with a proposal: ONE conversation per proposal. The proposal
 *    detail shows it, and after issue the policy shows it whole (proposal
 *    phase included). Its messages carry `proposal_id`, like the template
 *    sends («proposta recebida», «apólice emitida») already did.
 *  - A policy without a proposal (legacy import): its own conversation,
 *    anchored on the policy (`subject_type` policy), as in phase 1.
 *  - Real estate: the process (`subject_type` real_estate_process).
 *
 * The record key (`subjectType` + `subjectId`) also keys the meetings and the
 * recording consent (team_meetings / team_recording_consents), with
 * `proposal` as the type of an insurance proposal. Rows a policy of the
 * proposal got before it was linked to it (policy-keyed) still belong here,
 * so nothing written earlier disappears from view.
 */
final class Conversation
{
    public const SUBJECT_PROPOSAL = 'proposal';

    /**
     * @param  list<int>  $policyIds  the proposal's policies (their own pre-link rows belong here too)
     */
    private function __construct(
        public readonly string $sector,
        public readonly ?int $proposalId,
        public readonly string $subjectType,
        public readonly int $subjectId,
        public readonly array $policyIds = [],
    ) {}

    public static function forProposal(Proposal $proposal): self
    {
        return new self(
            WhatsAppMessage::SECTOR_INSURANCE,
            (int) $proposal->id,
            self::SUBJECT_PROPOSAL,
            (int) $proposal->id,
            Policy::where('proposal_id', $proposal->id)->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );
    }

    /** The proposal's conversation when the policy has one, else the policy's own. */
    public static function forPolicy(Policy $policy): self
    {
        $proposal = $policy->proposal_id
            ? Proposal::query()->whereKey($policy->proposal_id)->insurance()->first()
            : null;

        return $proposal !== null
            ? self::forProposal($proposal)
            : new self(WhatsAppMessage::SECTOR_INSURANCE, null, WhatsAppMessage::SUBJECT_POLICY, (int) $policy->id);
    }

    public static function forRealEstate(RealEstateProcess $process): self
    {
        return new self(WhatsAppMessage::SECTOR_REAL_ESTATE, null, WhatsAppMessage::SUBJECT_REAL_ESTATE, (int) $process->id);
    }

    /** From a record key (demo seed, tests): policy | proposal | real_estate_process. */
    public static function of(string $subjectType, int $subjectId): self
    {
        return match ($subjectType) {
            WhatsAppMessage::SUBJECT_POLICY => self::forPolicy(Policy::findOrFail($subjectId)),
            self::SUBJECT_PROPOSAL => self::forProposal(Proposal::findOrFail($subjectId)),
            WhatsAppMessage::SUBJECT_REAL_ESTATE => self::forRealEstate(RealEstateProcess::findOrFail($subjectId)),
        };
    }

    /** The team of the panel (seguros | imobiliario), the same key as the sector. */
    public function team(): string
    {
        return $this->sector;
    }

    public function isInsurance(): bool
    {
        return $this->sector === WhatsAppMessage::SECTOR_INSURANCE;
    }

    /**
     * The record keys whose meetings and recording consent belong here, the
     * one new ones are written on first.
     *
     * @return list<array{0: string, 1: int}>
     */
    public function recordKeys(): array
    {
        $keys = [[$this->subjectType, $this->subjectId]];
        foreach ($this->policyIds as $id) {
            $keys[] = [WhatsAppMessage::SUBJECT_POLICY, $id];
        }

        return $keys;
    }

    /** The policies whose client emails the timeline shows. */
    public function emailPolicyIds(): array
    {
        return $this->subjectType === WhatsAppMessage::SUBJECT_POLICY ? [$this->subjectId] : $this->policyIds;
    }

    /**
     * Every message of this conversation: panel rows and, on insurance, the
     * template sends. A proposal's are read by proposal_id across all sectors:
     * the proposal already says it is insurance (ids are unique), and a send
     * the old container wrote during a deploy carries the column default
     * `credito` (C1, review 23/11/2026). Subject rows are read in the sector.
     */
    public function messages(): Builder
    {
        if ($this->proposalId === null) {
            return WhatsAppMessage::ofSector($this->sector)
                ->where('whatsapp_messages.subject_type', $this->subjectType)
                ->where('whatsapp_messages.subject_id', $this->subjectId);
        }

        return WhatsAppMessage::allSectors()->where(function (Builder $q) {
            $q->where('whatsapp_messages.proposal_id', $this->proposalId);
            if ($this->policyIds !== []) {
                $q->orWhere(fn (Builder $p) => $p->where('whatsapp_messages.sector', $this->sector)
                    ->where('whatsapp_messages.subject_type', WhatsAppMessage::SUBJECT_POLICY)
                    ->whereIn('whatsapp_messages.subject_id', $this->policyIds));
            }
        });
    }

    /** An issued policy is part of this conversation (the record is a policy, or the proposal has one). */
    public function hasPolicy(): bool
    {
        return $this->subjectType === WhatsAppMessage::SUBJECT_POLICY || $this->policyIds !== [];
    }

    /** The columns a new message of this conversation is written with. */
    public function messageAttributes(): array
    {
        return $this->proposalId !== null
            ? ['sector' => $this->sector, 'proposal_id' => $this->proposalId, 'subject_type' => null, 'subject_id' => null]
            : ['sector' => $this->sector, 'proposal_id' => null, 'subject_type' => $this->subjectType, 'subject_id' => $this->subjectId];
    }
}
