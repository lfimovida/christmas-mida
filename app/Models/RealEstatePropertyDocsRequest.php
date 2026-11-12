<?php

namespace App\Models;

use App\Services\EmailNotificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The link that asks the owner for the property documents (Ricardo,
 * 23/09/2026) — the real-estate counterpart of credit's docs request, built
 * like RealEstateListingContractRequest.
 *
 * The request only carries the link. What the owner sends is a `documents` row
 * with review_status 'pending': it counts towards the checklist only once the
 * consultant approves it, so a wrong file never pushes the process to
 * «Marketing do Imóvel» on its own.
 *
 * No expiry: the link is open while the process sits in the stage.
 */
class RealEstatePropertyDocsRequest extends Model
{
    public const STAGE = 'Requisição de Documentos do Imóvel';

    protected $guarded = [];

    protected $casts = [
        'sent_at' => 'datetime',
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

    public function consultant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'consultant_id');
    }

    /**
     * Uploads are accepted only while the process is in the documents stage
     * and the round has not been approved («Concluir e aprovar» closes it).
     */
    public function acceptsUploads(): bool
    {
        $process = $this->process;

        return $this->superseded_at === null
            && $process !== null
            && ! $process->isCompleted()
            && $process->stage === self::STAGE
            && $process->property_docs_approved_at === null;
    }

    public function publicUrl(): string
    {
        return \App\Support\AppUrl::route('public.real-estate-property-docs.show', ['token' => $this->token]);
    }

    public static function activeFor(RealEstateProcess $process): ?self
    {
        return self::where('real_estate_process_id', $process->id)
            ->whereNull('superseded_at')
            ->latest('id')
            ->first();
    }

    /**
     * Sends the request when the process enters the stage — once. Moving out
     * and back in, or the automatism re-evaluating, must not email the owner
     * again: resending is a deliberate act, from the consultant's button.
     */
    public static function dispatchIfNotSent(RealEstateProcess $process, ?int $consultantId = null): ?self
    {
        $active = self::activeFor($process);
        if ($active && $active->sent_at !== null) {
            return null;
        }

        return self::dispatchForProcess($process, $consultantId);
    }

    /**
     * Emails the owner the link, reusing the active request so a resend keeps
     * the URL he may already have open. `sent_at` goes back to null when the
     * email did not leave, so the detail never shows an undelivered request
     * as sent (the same discipline as the RGPD and the contract).
     */
    public static function dispatchForProcess(RealEstateProcess $process, ?int $consultantId = null): self
    {
        $request = self::activeFor($process);

        if ($request) {
            $request->update(['sent_at' => now()]);
            $request = $request->fresh();
        } else {
            $request = self::create([
                'real_estate_process_id' => $process->id,
                'consultant_id' => $consultantId ?? $process->assigned_user_id ?? $process->creator_id,
                'sent_at' => now(),
            ]);
        }

        if (! filter_var($process->owner_email, FILTER_VALIDATE_EMAIL)) {
            $request->update(['sent_at' => null]);
            Log::warning('Documentos do imóvel NÃO pedidos — email do proprietário inválido', [
                'process_id' => $process->id,
            ]);

            return $request->fresh();
        }

        $sent = EmailNotificationService::send(
            'real_estate_property_documents_request',
            [
                'client_name' => $process->owner_name,
                'client_email' => $process->owner_email,
                'consultant_name' => $process->responsibleConsultant()?->name,
                'process_number' => $process->number,
                'property_label' => $process->resolvedHouse()?->location,
                'documents' => array_column($process->propertyDocumentsOwedByOwner(), 'title'),
                'upload_url' => $request->publicUrl(),
            ],
            $process,
            (string) $process->owner_email
        );

        if (! $sent) {
            $request->update(['sent_at' => null]);
            Log::warning('Documentos do imóvel: o email do pedido não saiu', [
                'process_id' => $process->id,
                'request_id' => $request->id,
            ]);
        }

        return $request->fresh();
    }
}
