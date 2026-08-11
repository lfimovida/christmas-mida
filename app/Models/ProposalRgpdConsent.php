<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ProposalRgpdConsent extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'sent_at' => 'datetime',
        'signed_at' => 'datetime',
        'rejected_at' => 'datetime',
        'superseded_at' => 'datetime',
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
     * Generate one consent record per account holder of the given proposal
     * and dispatch the RGPD consent request email to each. If at least one
     * email leaves the system, the proposal stage is promoted to
     * "RGPD enviado" and the creator is notified via funding_stage_changed.
     *
     * Centralised here (instead of being duplicated across the public and
     * staff creation flows) so the two entry points stay in lockstep.
     *
     * Returns true if at least one consent email was dispatched.
     */
    public static function dispatchForProposal(\App\Models\Proposal $proposal): bool
    {
        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        if (!$details) {
            return false;
        }

        $holders = $details->accountHolders()->get();
        if ($holders->isEmpty()) {
            return false;
        }

        $anyEmailSent = false;
        $firstHolderRecord = null;

        foreach ($holders as $holder) {
            $hasValidEmail = filter_var($holder->email, FILTER_VALIDATE_EMAIL);

            $consent = self::create([
                'proposal_id'       => $proposal->id,
                'account_holder_id' => $holder->id,
                'consultant_id'     => $proposal->creator_id,
                'client_email'      => $holder->email,
                'client_name'       => $holder->name,
                'sent_at'           => $hasValidEmail ? now() : null,
            ]);

            if ($holder->first_holder) {
                $firstHolderRecord = $holder;
            }

            if (!$hasValidEmail) {
                \Illuminate\Support\Facades\Log::warning('RGPD consent NOT sent — invalid email for holder', [
                    'proposal_id' => $proposal->id,
                    'holder_id'   => $holder->id,
                    'email'       => $holder->email,
                ]);
                continue;
            }

            $signingUrl = route('public.rgpd.show', ['token' => $consent->token]);
            $emailSent = \App\Services\EmailNotificationService::send(
                'rgpd_consent_request',
                [
                    'client_name'        => $consent->client_name,
                    'consultant_name'    => $proposal->creator?->name,
                    'financing_type'     => $details?->financing_type,
                    'signing_url'        => $signingUrl,
                    'rgpd_withdraw_url'  => $signingUrl,
                    'proposal_id'        => $proposal->id,
                ],
                $proposal,
                $consent->client_email
            );

            if ($emailSent) {
                $anyEmailSent = true;
            } else {
                $consent->update(['sent_at' => null]);
                \Illuminate\Support\Facades\Log::warning('RGPD consent email NOT sent for holder', [
                    'proposal_id' => $proposal->id,
                    'consent_id'  => $consent->id,
                    'holder_id'   => $holder->id,
                ]);
            }

            // Also send via WhatsApp when the channel is enabled + the holder
            // opted in (LF-152). Best-effort and fully gated inside the service —
            // never affects the email flow above.
            try {
                \App\Services\WhatsAppService::sendTemplateForType(
                    'rgpd_consent_request',
                    (bool) $holder->whatsapp_opt_in,
                    $holder->phone_number,
                    [
                        $consent->client_name,
                        $proposal->creator?->name,
                        $signingUrl,
                    ],
                    "Olá {$consent->client_name}, o Grupo L&F precisa do seu consentimento RGPD para avançar com o seu processo de crédito. Aceda aqui: {$signingUrl}",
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
                $creator = $proposal->creator;
                if ($creator) {
                    $creator->notify(new \App\Notifications\FundingStageChangedNotification([
                        'old_stage'       => 'Novo',
                        'new_stage'       => 'RGPD enviado',
                        'proposal_id'     => $proposal->id,
                        'proposal_number' => $proposal->number,
                        'client_name'     => $firstHolderRecord?->name,
                    ], $proposal));
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to notify creator of RGPD enviado stage', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        return $anyEmailSent;
    }
}
