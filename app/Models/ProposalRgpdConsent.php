<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ProposalRgpdConsent extends Model
{
    use HasFactory;

    protected $guarded = [];

    /**
     * Atributos ocultos na serialização (toArray/toJson, payloads Inertia, respostas API).
     *
     * O IP e o user-agent com que o titular assinou ou recusou o consentimento são prova
     * de auditoria: ficam na base de dados, mas não têm de sair para browser nenhum. Hoje
     * todos os leitores (RgpdConsentController, ProcessManagementController) mapeiam campo
     * a campo e apenas testam `rejected_ip !== null`, pelo que isto é defesa em profundidade
     * contra uma futura regressão que passe o modelo inteiro para uma prop.
     */
    protected $hidden = [
        'signed_ip',
        'signed_user_agent',
        'rejected_ip',
        'rejected_user_agent',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'signed_at' => 'datetime',
        'rejected_at' => 'datetime',
        'superseded_at' => 'datetime',
        // Nullable on purpose: null = "not collected" (consent predates the
        // granular-marketing feature). Laravel's boolean cast preserves null.
        'marketing_consent' => 'boolean',
        'marketing_consent_at' => 'datetime',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $consent) {
            if (empty($consent->token)) {
                $consent->token = self::generateUniqueToken();
            }
        });
    }

    public static function generateUniqueToken(): string
    {
        do {
            $token = Str::random(64);
        } while (self::where('token', $token)->exists());

        return $token;
    }

    /**
     * Public URL the client should follow to retire (or revisit) their RGPD
     * consent. We resolve it from the first holder's active (non-superseded)
     * consent — that's the canonical entry point the client received in the
     * original signing email. Returns null for legacy proposals that never
     * went through the consent flow, so callers can skip injection silently.
     */
    public static function withdrawUrlForProposal(?\App\Models\Proposal $proposal): ?string
    {
        if (!$proposal) {
            return null;
        }

        $consent = self::where('proposal_id', $proposal->id)
            ->whereNull('superseded_at')
            ->whereHas('accountHolder', fn ($q) => $q->where('first_holder', true))
            ->latest('id')
            ->first();

        if (!$consent) {
            // Fall back to any active consent on the proposal — covers older
            // proposals where first_holder wasn't flagged.
            $consent = self::where('proposal_id', $proposal->id)
                ->whereNull('superseded_at')
                ->latest('id')
                ->first();
        }

        return $consent
            ? route('public.rgpd.show', ['token' => $consent->token])
            : null;
    }

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function accountHolder()
    {
        return $this->belongsTo(AccountHolder::class);
    }

    public function consultant()
    {
        return $this->belongsTo(User::class, 'consultant_id');
    }

    public function scopeExpiredUnsigned($query, int $days = 7)
    {
        // Calendar-day arithmetic (send DATE → today), matching the reminder
        // command: the client keeps the whole of day 7 (which gets the
        // "expira hoje" final reminder) and expiry only fires from day 8 on.
        // Timestamp comparison would let a morning send expire on the same
        // 07:00 run that delivers the last-day alert.
        return $query
            ->whereNull('signed_at')
            ->whereNull('rejected_at')
            ->whereNull('superseded_at')
            ->whereNotNull('sent_at')
            ->whereDate('sent_at', '<=', today()->subDays($days + 1));
    }

    public function isPending(): bool
    {
        return $this->signed_at === null
            && $this->rejected_at === null
            && $this->superseded_at === null;
    }

    public function isSigned(): bool
    {
        return $this->signed_at !== null;
    }

    public function isRejected(): bool
    {
        return $this->rejected_at !== null;
    }

    public function isSuperseded(): bool
    {
        return $this->superseded_at !== null;
    }

    /**
     * Whether this consent belongs to a titular who joined a process that was
     * already under way (LF-100084), rather than one registered with it.
     *
     * Two things hang off this: such a consent is exempt from the 7-day
     * auto-refusal, and refusing it does not close the process. The deadline
     * exists to stop a brand-new process from sitting unsigned forever;
     * applying it to a titular added halfway would kill a process already deep
     * in the funnel — possibly with the 1st titular's documentation approved —
     * because the newcomer took a week to click. His consent is parked instead
     * and the gestor(a) chases him, or removes him.
     *
     * The question is about the TITULAR, so it is answered from
     * account_holders.added_at. Comparing consent timestamps against the
     * documents request — the first shape of this check — also matched the 1st
     * titular whenever his consent was recreated after an email correction,
     * quietly exempting an ordinary process from the deadline.
     *
     * relationLoaded/explicit query because preventLazyLoading is on outside
     * production.
     */
    public function isLateAddition(): bool
    {
        $holder = $this->relationLoaded('accountHolder')
            ? $this->accountHolder
            : $this->accountHolder()->first();

        return $holder?->added_at !== null;
    }

    /**
     * Create (or refresh) the active consent for ONE holder and put the RGPD
     * request in their inbox. Returns the consent row; `sent_at` is null when
     * the email did not leave the system, which is what the detail page reads
     * to offer "Enviar novo pedido".
     *
     * Superseded consents (the holder's email was corrected) are left alone
     * for audit and a fresh row is created instead. A consent already signed
     * or refused is returned untouched and nothing is emailed: re-asking a
     * holder who has decided would both re-open a settled record and put a
     * confusing message in his inbox.
     */
    public static function dispatchForHolder(
        \App\Models\Proposal $proposal,
        AccountHolder $holder,
        ?int $consultantId = null
    ): self {
        $active = self::where('proposal_id', $proposal->id)
            ->where('account_holder_id', $holder->id)
            ->whereNull('superseded_at')
            ->latest('id')
            ->first();

        if ($active && ($active->signed_at !== null || $active->rejected_at !== null)) {
            return $active;
        }

        if ($active) {
            $active->update([
                'sent_at'      => now(),
                'client_email' => $holder->email,
                'client_name'  => $holder->name,
            ]);
            $consent = $active->fresh();
        } else {
            $consent = self::create([
                'proposal_id'       => $proposal->id,
                'account_holder_id' => $holder->id,
                'consultant_id'     => $consultantId ?? $proposal->creator_id,
                'client_email'      => $holder->email,
                'client_name'       => $holder->name,
                'sent_at'           => now(),
            ]);
        }

        if (!filter_var($holder->email, FILTER_VALIDATE_EMAIL)) {
            $consent->update(['sent_at' => null]);
            \Illuminate\Support\Facades\Log::warning('RGPD consent NOT sent — invalid email for holder', [
                'proposal_id' => $proposal->id,
                'holder_id'   => $holder->id,
            ]);

            return $consent->fresh();
        }

        $signingUrl = route('public.rgpd.show', ['token' => $consent->token]);
        $emailSent = \App\Services\EmailNotificationService::send(
            'rgpd_consent_request',
            [
                'client_name'        => $consent->client_name,
                'consultant_name'    => $proposal->creator?->name,
                'financing_type'     => $proposal->proposalDetails?->financing_type,
                'signing_url'        => $signingUrl,
                'rgpd_withdraw_url'  => $signingUrl,
                'proposal_id'        => $proposal->id,
                // Âmbito do consentimento (LF-225), o mesmo bloco que a página de
                // assinatura mostra. O NIF e o telefone ainda não existem neste
                // ponto — é o cliente que os preenche — e saem como «—».
                'client_email'       => $consent->client_email,
                'client_nif'         => $consent->client_nif,
                'client_phone'       => $consent->client_phone,
                'scope_documents'    => \App\Support\ConsentDocumentScope::forProposal($proposal),
            ],
            $proposal,
            $consent->client_email
        );

        if (!$emailSent) {
            $consent->update(['sent_at' => null]);
            \Illuminate\Support\Facades\Log::warning('RGPD consent email NOT sent for holder', [
                'proposal_id' => $proposal->id,
                'consent_id'  => $consent->id,
                'holder_id'   => $holder->id,
            ]);
        }

        return $consent->fresh();
    }

    /**
     * Generate one consent record per account holder of the given proposal
     * and dispatch the RGPD consent request email to each. If at least one
     * email leaves the system, the proposal stage is promoted to
     * "RGPD enviado" and the creator is notified via funding_stage_changed.
     *
     * Centralised here (instead of being duplicated across the public and
     * staff creation flows) so the two entry points stay in lockstep.
     *
     * Returns true if at least one consent email was dispatched. A false
     * return is logged HERE, with the reason — this is the only place that
     * knows which of the three no-send paths applied (no details, no holders,
     * or every holder email failing). `$context` labels the entry point in
     * the log line; callers must still not discard the return silently.
     */
    public static function dispatchForProposal(\App\Models\Proposal $proposal, ?string $context = null): bool
    {
        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        if (!$details) {
            self::logDispatchNoop($proposal, $context, 'proposal has no proposalDetails');

            return false;
        }

        $holders = $details->accountHolders()->get();
        if ($holders->isEmpty()) {
            self::logDispatchNoop($proposal, $context, 'proposal has no account holders');

            return false;
        }

        $anyEmailSent = false;
        $firstHolderRecord = null;

        foreach ($holders as $holder) {
            if ($holder->first_holder) {
                $firstHolderRecord = $holder;
            }

            $consent = self::dispatchForHolder($proposal, $holder, $proposal->creator_id);

            if ($consent->sent_at !== null) {
                $anyEmailSent = true;
            }

            // Also send via WhatsApp when the channel is enabled + the holder
            // opted in (LF-152). Best-effort and fully gated inside the service —
            // never affects the email flow above. The signing URL is rebuilt from
            // the consent token because dispatchForHolder (main's refactor) owns
            // the per-holder URL now.
            try {
                $signingUrl = route('public.rgpd.show', ['token' => $consent->token]);
                \App\Services\WhatsAppService::sendTemplateForType(
                    'rgpd_consent_request',
                    (bool) $holder->whatsapp_opt_in,
                    $holder->phone_number,
                    [
                        $consent->client_name,
                        $proposal->creator?->name,
                        $signingUrl,
                    ],
                    // Snapshot espelha o corpo do template Meta e usa as TRÊS variáveis
                    // ({{1}} nome, {{2}} consultor(a), {{3}} link) — o template aprovado
                    // tem de as usar todas, por ordem. Curto de propósito.
                    "Olá {$consent->client_name}, {$proposal->creator?->name} (Grupo L&F) precisa do seu consentimento RGPD. Assine aqui: {$signingUrl}",
                    $proposal,
                    $holder->id,
                    $proposal->creator_id,
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to send RGPD consent WhatsApp for holder', [
                    'proposal_id' => $proposal->id,
                    'holder_id'   => $holder->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        if ($anyEmailSent) {
            $proposal->stage = 'RGPD enviado';
            $proposal->save();

            try {
                // Encaminha pela gestão central de Definições de Email: o serviço
                // resolve o criador (creator_id) e outros destinatários configurados
                // e respeita o toggle is_enabled do tipo 'funding_stage_changed'.
                \App\Services\EmailNotificationService::send('funding_stage_changed', [
                    'old_stage'       => 'Novo',
                    'new_stage'       => 'RGPD enviado',
                    'proposal_id'     => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'client_name'     => $firstHolderRecord?->name,
                ], $proposal);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to notify creator of RGPD enviado stage', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        if (!$anyEmailSent) {
            // Consent rows exist (dispatchForHolder created them) but not one
            // email left — different failure from the two above, and the rows
            // keep the RGPD gate closed, so the fix is a resend, not a create.
            self::logDispatchNoop($proposal, $context, 'consents created but no email was sent to any holder');
        }

        return $anyEmailSent;
    }

    /**
     * A no-op dispatch leaves a funding process without a single consent (or
     * without a single email out) — a state the RGPD gates now block, so it
     * must never pass silently (LF-100141).
     */
    private static function logDispatchNoop(\App\Models\Proposal $proposal, ?string $context, string $reason): void
    {
        \Illuminate\Support\Facades\Log::error('RGPD consent dispatch sent NOTHING — ' . $reason, [
            'proposal_id' => $proposal->id,
            'context'     => $context,
        ]);
    }
}
