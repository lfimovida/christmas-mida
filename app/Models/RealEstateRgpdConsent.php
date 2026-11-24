<?php

namespace App\Models;

use App\Services\EmailNotificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Consentimento RGPD do proprietário num processo de imobiliário — o mesmo
 * mecanismo do crédito (ProposalRgpdConsent): token de 64 caracteres, página
 * pública, assinatura com IP/user-agent e prova. Tabela irmã porque a do
 * crédito tem FKs físicas para proposals/account_holders.
 */
class RealEstateRgpdConsent extends Model
{
    protected $guarded = [];

    /** Prova de auditoria: fica na base de dados, não sai para o browser. */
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
        'marketing_consent' => 'boolean',
        'marketing_consent_at' => 'datetime',
    ];

    protected static function booted(): void
    {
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
     * LF-252 — the owner's link to withdraw, for the footer of every email to
     * him: the public page of the process's active consent (64-character
     * random token; the withdrawal itself still asks for the NIF). Only when
     * the email goes to the owner himself (his address on the consent or on the
     * process): the page shows his data. Null otherwise, or with no consent.
     */
    public static function withdrawUrlForProcess(?RealEstateProcess $process, string $recipient): ?string
    {
        $consent = $process?->activeRgpdConsent();
        $recipient = mb_strtolower(trim($recipient));
        if (! $consent || $recipient === '') {
            return null;
        }

        $owner = array_filter(array_map(fn ($e) => mb_strtolower(trim((string) $e)), [$consent->client_email, $process->owner_email]));

        return in_array($recipient, $owner, true)
            ? route('public.real-estate-rgpd.show', ['token' => $consent->token])
            : null;
    }

    /**
     * A confirmação ao proprietário que assinou, com o link de retirada.
     */
    public function sendConfirmedEmail(): bool
    {
        try {
            $consent = $this->fresh();
            $process = $consent->process;
            $email = $process?->owner_email ?: $consent->client_email;

            return (bool) EmailNotificationService::send('real_estate_rgpd_consent_confirmed', [
                'client_name' => $consent->client_name,
                'client_email' => $email,
                'client_nif' => $consent->client_nif,
                'client_phone' => $consent->client_phone,
                'process_number' => $process?->number,
                'signed_at_formatted' => $consent->signed_at?->format('d-m-Y H:i:s'),
                'marketing_consent' => $consent->marketing_consent,
                'rgpd_withdraw_url' => route('public.real-estate-rgpd.show', ['token' => $consent->token]),
            ], $process, $email);
        } catch (\Throwable $e) {
            Log::warning('real_estate_rgpd_consent_confirmed não enviado', ['consent_id' => $this->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * LF-100646 — o email do proprietário foi corrigido e o token rodou: o aviso
     * e o link novo, sem nenhum dado dele (o endereço pode estar mal escrito).
     */
    public function sendLinkReissuedEmail(string $email): ?bool
    {
        try {
            $process = RealEstateProcess::find($this->real_estate_process_id);
            $consent = self::whereKey($this->id)->where('token', $this->token)->first();
            if (! $process || ! $consent || $consent->superseded_at !== null || $consent->isRejected()
                || strcasecmp(trim((string) $process->owner_email), trim($email)) !== 0
                || \App\Http\Controllers\RealEstateRgpdConsentController::withdrawnAt($consent) !== null) {
                return null;
            }
            if (! EmailNotificationService::addressesClient('real_estate_rgpd_consent_confirmed', $process, $email)) {
                return false;
            }

            return (bool) EmailNotificationService::send('real_estate_rgpd_consent_confirmed', [
                'link_reissued' => true,
                'email_brand' => 'real_estate',
                'rgpd_withdraw_url' => route('public.real-estate-rgpd.show', ['token' => $consent->token]),
            ], $process, $email);
        } catch (\Throwable $e) {
            Log::warning('Novo link RGPD do proprietário não enviado', ['consent_id' => $this->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    public function process(): BelongsTo
    {
        return $this->belongsTo(RealEstateProcess::class, 'real_estate_process_id');
    }

    public function consultant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'consultant_id');
    }

    public function isPending(): bool
    {
        return $this->signed_at === null && $this->rejected_at === null && $this->superseded_at === null;
    }

    public function isSigned(): bool
    {
        return $this->signed_at !== null;
    }

    public function isRejected(): bool
    {
        return $this->rejected_at !== null;
    }

    public function publicUrl(): string
    {
        return route('public.real-estate-rgpd.show', ['token' => $this->token]);
    }

    /**
     * Cria (ou reaproveita) o consentimento activo do proprietário e põe o
     * pedido na caixa dele. `sent_at` fica a null quando o email não saiu —
     * é o que o detalhe lê para oferecer «Enviar novo pedido».
     *
     * Um consentimento já assinado ou recusado é devolvido intacto e nada é
     * enviado: voltar a pedir a quem já decidiu reabriria um registo fechado.
     */
    public static function dispatchForProcess(RealEstateProcess $process, ?int $consultantId = null): self
    {
        $active = self::where('real_estate_process_id', $process->id)
            ->whereNull('superseded_at')
            ->latest('id')
            ->first();

        // Assinado: devolve-se intacto, nada é enviado. Recusado: só conta
        // enquanto o processo estiver fechado; num processo activo (reaberto
        // pelo Gestor(a)/CEO) a recusa antiga é substituída e pede-se de novo.
        if ($active && $active->signed_at !== null) {
            return $active;
        }
        if ($active && $active->rejected_at !== null) {
            if ($process->isCompleted()) {
                return $active;
            }
            $active->update(['superseded_at' => now()]);
            $active = null;
        }

        if ($active) {
            $active->update([
                'sent_at' => now(),
                'client_email' => $process->owner_email,
                'client_name' => $process->owner_name,
                'client_nif' => $process->owner_nif,
                'client_phone' => $process->owner_phone,
            ]);
            $consent = $active->fresh();
        } else {
            $consent = self::create([
                'real_estate_process_id' => $process->id,
                'consultant_id' => $consultantId ?? $process->assigned_user_id ?? $process->creator_id,
                'client_email' => (string) $process->owner_email,
                'client_name' => $process->owner_name,
                'client_nif' => $process->owner_nif,
                'client_phone' => $process->owner_phone,
                'sent_at' => now(),
            ]);
        }

        if (! filter_var($process->owner_email, FILTER_VALIDATE_EMAIL)) {
            $consent->update(['sent_at' => null]);
            Log::warning('RGPD imobiliário NÃO enviado — email do proprietário inválido', [
                'process_id' => $process->id,
            ]);

            return $consent->fresh();
        }

        $sent = EmailNotificationService::send(
            'real_estate_rgpd_consent_request',
            [
                'client_name' => $consent->client_name,
                'client_email' => $consent->client_email,
                'consultant_name' => $process->responsibleConsultant()?->name,
                'process_number' => $process->number,
                'property_label' => $process->house?->location,
                'signing_url' => $consent->publicUrl(),
            ],
            $process,
            $consent->client_email
        );

        if (! $sent) {
            $consent->update(['sent_at' => null]);
            Log::warning('RGPD imobiliário: o email do pedido não saiu', [
                'process_id' => $process->id,
                'consent_id' => $consent->id,
            ]);
        }

        return $consent->fresh();
    }

    /**
     * O email do proprietário mudou com um pedido pendente: o link antigo
     * deixa de contar (fica para auditoria) e o consultor reenvia de propósito.
     */
    /** Ao reabrir um processo recusado, a recusa antiga deixa de ser o consentimento activo. */
    public static function supersedeRejectedFor(RealEstateProcess $process): void
    {
        self::where('real_estate_process_id', $process->id)
            ->whereNull('superseded_at')
            ->whereNotNull('rejected_at')
            ->update(['superseded_at' => now()]);
    }

    public static function supersedePendingFor(RealEstateProcess $process): void
    {
        self::where('real_estate_process_id', $process->id)
            ->whereNull('superseded_at')
            ->whereNull('signed_at')
            ->whereNull('rejected_at')
            ->update(['superseded_at' => now()]);
    }
}
