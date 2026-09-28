<?php

namespace App\Models;

use App\Services\EmailNotificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pedido do contrato de angariação assinado, feito ao proprietário por link —
 * o mesmo mecanismo do [[RealEstateRgpdConsent]]: token de 64 caracteres,
 * página pública, prova com data, hora e endereço.
 *
 * **A diferença que importa:** o RGPD assinado vale por si; o contrato que
 * chega por aqui **não**. Fica «recebido, por validar» até o consultor o abrir
 * e validar, e só a validação escreve o `listing_contract_document_id` do
 * processo — que é o campo que o `hasListingContract()` lê e, através dele, o
 * portão da etapa. Um PDF trocado pelo proprietário não faz o processo andar.
 */
class RealEstateListingContractRequest extends Model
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

    /** O link ainda abre? Um pedido substituído ou já validado não abre. */
    public function isOpen(): bool
    {
        return $this->superseded_at === null && $this->validated_at === null;
    }

    /** Chegou ficheiro e ainda ninguém o validou — o que o detalhe destaca. */
    public function awaitsValidation(): bool
    {
        return $this->document_id !== null
            && $this->validated_at === null
            && $this->superseded_at === null;
    }

    /**
     * O propietário ainda pode enviar (ou substituir) o ficheiro: o link só
     * fecha com a validação ou com um pedido novo. Enquanto não for validado,
     * enviar outra vez é a forma de corrigir um PDF errado sem nos ligar.
     */
    public function acceptsUpload(): bool
    {
        return $this->isOpen();
    }

    public function publicUrl(): string
    {
        return route('public.real-estate-listing-contract.show', ['token' => $this->token]);
    }

    /** O pedido activo do processo, ou null. */
    public static function activeFor(RealEstateProcess $process): ?self
    {
        return self::where('real_estate_process_id', $process->id)
            ->whereNull('superseded_at')
            ->whereNull('validated_at')
            ->latest('id')
            ->first();
    }

    /**
     * Why the contract request cannot go out right now, or null when it can.
     *
     * One rule, read by three places: the manual «Pedir ao proprietário»
     * (which throws it), the automatic dispatch on the RGPD signature (which
     * stays silent), and the detail page (which shows it to the consultant).
     * Three copies of these conditions would drift apart.
     *
     * Order matters — it is the order the consultant has to resolve them in,
     * and only the first is shown.
     */
    public static function blockReason(RealEstateProcess $process): ?string
    {
        if ($process->hasListingContract()) {
            return 'O contrato de angariação já está registado.';
        }

        // The consent comes first: it is what lets us process the owner's
        // data, and the request carries his name, the property and the fee.
        if (! $process->rgpdSigned()) {
            return 'O proprietário ainda não assinou o consentimento RGPD — só depois disso lhe podemos pedir o contrato. Se já tens o contrato assinado em papel, carrega o PDF.';
        }

        if ($missing = $process->missingListingContractTerms()) {
            $list = count($missing) > 1
                ? implode(', ', array_slice($missing, 0, -1)) . ' e ' . end($missing)
                : $missing[0];

            return 'Faltam condições do contrato: ' . $list . '.';
        }

        // The agency drafts the contract; the owner only signs it. Without a
        // prepared document the owner's page would ask him to return a
        // contract nobody gave him.
        if (! $process->listing_contract_draft_document_id) {
            return 'Falta carregar o contrato preparado — é o documento que o proprietário vai descarregar e assinar.';
        }

        if (! filter_var($process->owner_email, FILTER_VALIDATE_EMAIL)) {
            return 'O proprietário não tem um email válido — preenche-o nos Detalhes do Proprietário antes de pedir o contrato.';
        }

        return null;
    }

    /**
     * Sends the request on its own when everything is in place — called when
     * the owner signs the RGPD and when the consultant completes whatever was
     * missing. Null when it did not send: something is missing (the detail
     * page says what), or a request is already out (resending is a deliberate
     * act, from the button, never a side effect).
     */
    public static function dispatchIfReady(RealEstateProcess $process, ?int $consultantId = null): ?self
    {
        if (self::blockReason($process) !== null || self::activeFor($process)) {
            return null;
        }

        return self::dispatchForProcess($process, $consultantId);
    }

    /**
     * Põe o pedido na caixa do proprietário, reaproveitando o pedido activo se
     * já houver um — reenviar é o que o consultor faz quando o email se perdeu,
     * e emitir um token novo invalidaria o link que o proprietário talvez já
     * tenha aberto.
     *
     * `sent_at` a null é o que o detalhe lê para dizer que o email NÃO saiu.
     * Mesma disciplina do [[RealEstateRgpdConsent]]: um pedido que existe na
     * base mas cujo email falhou não pode parecer entregue.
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
            Log::warning('Contrato de angariação NÃO pedido — email do proprietário inválido', [
                'process_id' => $process->id,
            ]);

            return $request->fresh();
        }

        $sent = EmailNotificationService::send(
            'real_estate_listing_contract_request',
            [
                'client_name' => $process->owner_name,
                'client_email' => $process->owner_email,
                'consultant_name' => $process->responsibleConsultant()?->name,
                'process_number' => $process->number,
                'property_label' => $process->resolvedHouse()?->location,
                'upload_url' => $request->publicUrl(),
            ],
            $process,
            (string) $process->owner_email
        );

        if (! $sent) {
            $request->update(['sent_at' => null]);
            Log::warning('Contrato de angariação: o email do pedido não saiu', [
                'process_id' => $process->id,
                'request_id' => $request->id,
            ]);
        }

        return $request->fresh();
    }
}
