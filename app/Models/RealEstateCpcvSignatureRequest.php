<?php

namespace App\Models;

use App\Services\EmailNotificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pedido do CPCV assinado por link — LF-100244.
 *
 * O irmão do [[RealEstateListingContractRequest]], linha a linha, e com a
 * mesma diferença que importa: **o ficheiro que chega por aqui não é o CPCV
 * assinado do processo**. Fica preso ao pedido até o consultor o validar, e só
 * a validação escreve o `signed_document_id` do CPCV.
 *
 * A única coisa que muda é o destinatário: aqui pode não ser o proprietário —
 * o CPCV assina-se entre promitente-vendedor e promitente-comprador, e o
 * ficheiro tanto pode vir de um como do outro. Por isso o nome e o email do
 * destinatário ficam no pedido, e não se lêem do processo.
 */
class RealEstateCpcvSignatureRequest extends Model
{
    protected $guarded = [];

    /** Prova de auditoria: fica na base de dados, não sai para o browser. */
    protected $hidden = [
        'uploaded_ip',
        'uploaded_user_agent',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'uploaded_at' => 'datetime',
        'validated_at' => 'datetime',
        'superseded_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $request) {
            if (empty($request->token)) {
                $request->token = self::generateUniqueToken();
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

    public function process(): BelongsTo
    {
        return $this->belongsTo(RealEstateProcess::class, 'real_estate_process_id');
    }

    public function cpcv(): BelongsTo
    {
        return $this->belongsTo(RealEstateCpcv::class, 'real_estate_cpcv_id');
    }

    public function consultant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'consultant_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function isOpen(): bool
    {
        return $this->superseded_at === null && $this->validated_at === null;
    }

    public function awaitsValidation(): bool
    {
        return $this->document_id !== null
            && $this->validated_at === null
            && $this->superseded_at === null;
    }

    public function acceptsUpload(): bool
    {
        return $this->isOpen();
    }

    public function publicUrl(): string
    {
        return route('public.real-estate-cpcv.show', ['token' => $this->token]);
    }

    public static function activeFor(RealEstateProcess $process): ?self
    {
        return self::where('real_estate_process_id', $process->id)
            ->whereNull('superseded_at')
            ->whereNull('validated_at')
            ->latest('id')
            ->first();
    }

    /**
     * Põe o pedido na caixa de quem tem de assinar.
     *
     * Reaproveita o pedido activo quando o destinatário é o mesmo (reenviar é
     * o que se faz quando o email se perde, e um token novo invalidaria o link
     * que a pessoa talvez já tenha aberto). Destinatário diferente = pedido
     * novo, e o anterior fica substituído.
     */
    public static function dispatchForProcess(
        RealEstateProcess $process,
        RealEstateCpcv $cpcv,
        string $recipientName,
        string $recipientEmail,
        ?int $consultantId = null
    ): self {
        $request = self::activeFor($process);

        if ($request && strcasecmp((string) $request->recipient_email, $recipientEmail) === 0) {
            $request->update(['sent_at' => now(), 'recipient_name' => $recipientName, 'real_estate_cpcv_id' => $cpcv->id]);
            $request = $request->fresh();
        } else {
            if ($request) {
                $request->update(['superseded_at' => now()]);
            }

            $request = self::create([
                'real_estate_process_id' => $process->id,
                'real_estate_cpcv_id' => $cpcv->id,
                'consultant_id' => $consultantId ?? $process->assigned_user_id ?? $process->creator_id,
                'recipient_name' => $recipientName,
                'recipient_email' => $recipientEmail,
                'sent_at' => now(),
            ]);
        }

        if (! filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            $request->update(['sent_at' => null]);
            Log::warning('CPCV NÃO pedido — email do destinatário inválido', [
                'process_id' => $process->id,
            ]);

            return $request->fresh();
        }

        $sent = EmailNotificationService::send(
            'real_estate_cpcv_signature_request',
            [
                'client_name' => $recipientName,
                'client_email' => $recipientEmail,
                'consultant_name' => $process->responsibleConsultant()?->name,
                'process_number' => $process->number,
                'property_label' => $process->resolvedHouse()?->location,
                'upload_url' => $request->publicUrl(),
            ],
            $process,
            $recipientEmail
        );

        if (! $sent) {
            $request->update(['sent_at' => null]);
            Log::warning('CPCV: o email do pedido não saiu', [
                'process_id' => $process->id,
                'request_id' => $request->id,
            ]);
        }

        return $request->fresh();
    }
}
