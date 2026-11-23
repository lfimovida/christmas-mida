<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single WhatsApp message (LF-152 Phase 1): of a credit process, and since
 * LF-100389 phase 2 of the insurance and real-estate teams too (`sector`).
 *
 * Written by WhatsAppService for every outbound template send. Delivery/read
 * status is reconciled asynchronously from Meta's status webhooks
 * (WhatsAppWebhookController). The process detail renders these as the
 * "WhatsApp enviados" panel — the WhatsApp analogue of ProposalEmailLog.
 *
 * A message can carry one file (LF-100371): the media_* columns describe it and
 * WhatsAppMediaService downloads, checks, serves and purges it.
 *
 * Where a message belongs (LF-100389): to its proposal (`proposal_id`) when it
 * has one — a credit process, or an insurance proposal (one conversation per
 * proposal, shown whole on its policy too); otherwise to its subject
 * (`subject_type` + `subject_id`): a policy without a proposal or a
 * real-estate process. A query reads credit rows only unless it asks for
 * allSectors() or ofSector() (global scope).
 */
class WhatsAppMessage extends Model
{
    use HasFactory;

    /**
     * Explicit: Eloquent would derive "whats_app_messages" from the class name
     * (Str::snake splits the acronym), but the migration creates
     * "whatsapp_messages". Without this every query on the ledger 500s.
     */
    protected $table = 'whatsapp_messages';

    protected $guarded = [];

    public const SECTOR_CREDIT = 'credito';

    public const SECTOR_INSURANCE = 'seguros';

    public const SECTOR_REAL_ESTATE = 'imobiliario';

    public const SUBJECT_POLICY = 'policy';

    public const SUBJECT_REAL_ESTATE = 'real_estate_process';

    /** LF-100389: a team-panel message that was only recorded (nothing sent yet). */
    public const STATUS_SIMULATED = 'simulated';

    /**
     * The delivery status as staff read it, with its tone (the credit
     * timeline's list, shared with the insurance/real-estate panel).
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const STATUS_LABELS = [
        'queued' => ['Em fila', 'neutral'],
        'sent' => ['Enviado', 'info'],
        'delivered' => ['Entregue', 'ok'],
        'read' => ['Lido', 'ok'],
        'failed' => ['Falhou', 'danger'],
        'not_sent_test' => ['Não enviado (ambiente de testes)', 'neutral'],
    ];

    protected static function booted(): void
    {
        // LF-100389: safe by default. The table holds three sectors and the
        // credit code (screens, matching, window, dedupe) predates that: a
        // query that names no sector reads credit only. Anything else asks
        // for it: allSectors() or ofSector().
        static::addGlobalScope(self::SECTOR_SCOPE, fn (Builder $q) => $q->where($q->qualifyColumn('sector'), self::SECTOR_CREDIT));

        // The sector is required. A writer that does not say it (the credit
        // senders, the webhook, the template sends) gets it from what the
        // message belongs to: the subject, else the proposal's business sector.
        static::creating(function (WhatsAppMessage $m) {
            if (blank($m->sector)) {
                $m->sector = self::sectorFor($m->proposal_id, $m->subject_type);
            }
        });

        // A message belongs to its proposal OR to its subject (Conversation::
        // messageAttributes), never both, and a subject is a type AND an id.
        // In code, not a DB CHECK: the production database version is unknown.
        static::saving(function (WhatsAppMessage $m) {
            $hasType = $m->subject_type !== null;
            $hasId = $m->subject_id !== null;
            if ($hasType !== $hasId) {
                throw new \LogicException('LF-100389: a WhatsApp message subject needs both subject_type and subject_id.');
            }
            if ($hasType && $m->proposal_id !== null) {
                throw new \LogicException('LF-100389: a WhatsApp message belongs to a proposal or to a subject, not both.');
            }
        });
    }

    public static function sectorFor(?int $proposalId, ?string $subjectType = null): string
    {
        if ($subjectType === self::SUBJECT_REAL_ESTATE) {
            return self::SECTOR_REAL_ESTATE;
        }
        if ($subjectType === self::SUBJECT_POLICY) {
            return self::SECTOR_INSURANCE;
        }
        return $proposalId !== null && Proposal::query()->whereKey($proposalId)->insurance()->exists()
            ? self::SECTOR_INSURANCE
            : self::SECTOR_CREDIT;
    }

    public const SECTOR_SCOPE = 'sector';

    /**
     * Every sector: for what is about the message itself whatever its sector —
     * Meta's status callbacks and wamid dedupe, media by id, RGPD and deletes.
     */
    public function scopeAllSectors(Builder $query): Builder
    {
        return $query->withoutGlobalScope(self::SECTOR_SCOPE);
    }

    /** One sector, named (the insurance and real-estate conversations). */
    public function scopeOfSector(Builder $query, string $sector): Builder
    {
        return $query->withoutGlobalScope(self::SECTOR_SCOPE)->where($this->qualifyColumn('sector'), $sector);
    }

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        // Ficheiro da mensagem (LF-100371, WhatsAppMediaService).
        'media_next_attempt_at' => 'datetime',
        'media_size' => 'integer',
        'media_attempts' => 'integer',
        'media_document_id' => 'integer',
        // LF-1465 — transcrição a pedido de uma nota de voz.
        'transcribed_at' => 'datetime',
        'transcription_started_at' => 'datetime',
        'subject_id' => 'integer',
    ];

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }

    public function accountHolder(): BelongsTo
    {
        return $this->belongsTo(AccountHolder::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
