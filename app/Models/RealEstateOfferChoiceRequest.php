<?php

namespace App\Models;

use App\Services\EmailNotificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * O pedido de escolha ao proprietário — LF-100244.
 *
 * A página que a Margarida disse estar «por desenhar» (09/09, Q5). Sem
 * desenho, a forma vem de onde já existe: token de 64 caracteres, tabela
 * própria, prova com data, hora e endereço, e um pedido novo substitui o
 * anterior — é o `RealEstateListingContractRequest` com outra carga.
 *
 * ## O snapshot, e porque é que ele existe
 *
 * O proprietário escolhe entre as propostas **que lhe foram enviadas**. Se
 * entretanto entrar uma proposta nova, ou se uma das enviadas for retirada, a
 * página não pode continuar a mostrar a lista de ontem como se fosse a de
 * hoje — nem pode trocar a lista debaixo dos pés de quem já a estava a ler.
 *
 * Por isso guarda-se a lista enviada (`offers_snapshot`) e **compara-se** com
 * o estado de agora: o que já não está disponível aparece marcado e não se
 * pode escolher; o que é novo não aparece, mas diz-se que existe. É a resposta
 * da F4 ao defeito que este módulo repete — afirmações verdadeiras sobre
 * estados que já não existem.
 *
 * ## A escolha não move o processo
 *
 * `chosen_at` é o acto do proprietário, autenticado pelo token: guarda-se com
 * prova e vale como escolha. Nada que venha de fora empurra a etapa.
 *
 * `acknowledged_at` regista que o consultor **viu** a escolha, e mais nada —
 * não toca em `accepted_at`. Quem aceita a proposta é o `acceptOffer`, que
 * também marca este campo de caminho. São dois actos porque são duas coisas:
 * pode haver uma conversa a ter antes de fechar o negócio, e obrigar a aceitar
 * para calar o aviso faria aceitar por engano.
 */
class RealEstateOfferChoiceRequest extends Model
{
    protected $guarded = [];

    /** Prova de auditoria: fica na base de dados, não sai para o browser. */
    protected $hidden = [
        'chosen_ip',
        'chosen_user_agent',
    ];

    protected $casts = [
        'offers_snapshot' => 'array',
        'asking_price_snapshot' => 'decimal:2',
        'sent_at' => 'datetime',
        'chosen_at' => 'datetime',
        'acknowledged_at' => 'datetime',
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

    public function chosenOffer(): BelongsTo
    {
        return $this->belongsTo(RealEstateOffer::class, 'chosen_offer_id');
    }

    /** O link ainda abre? Um pedido substituído não abre. */
    public function isOpen(): bool
    {
        return $this->superseded_at === null;
    }

    /** O proprietário já escolheu e o consultor ainda não registou a escolha. */
    public function awaitsAcknowledgement(): bool
    {
        return $this->chosen_at !== null
            && $this->acknowledged_at === null
            && $this->superseded_at === null;
    }

    public function publicUrl(): string
    {
        return route('public.real-estate-offer-choice.show', ['token' => $this->token]);
    }

    /** O pedido activo do processo, ou null. */
    public static function activeFor(RealEstateProcess $process): ?self
    {
        return self::where('real_estate_process_id', $process->id)
            ->whereNull('superseded_at')
            ->latest('id')
            ->first();
    }

    /**
     * A fotografia de uma proposta no momento do envio. Só o que o
     * proprietário precisa de ver — nada de NIF nem de notas internas.
     *
     * @return array<string, mixed>
     */
    public static function snapshotOffer(RealEstateOffer $offer): array
    {
        return [
            'id' => $offer->id,
            'buyer_name' => $offer->buyer_name,
            'amount' => (float) $offer->amount,
            'wants_our_credit' => $offer->wants_our_credit,
            'message' => $offer->message,
            'received_at' => $offer->received_at?->toIso8601String(),
        ];
    }

    /**
     * Envia (ou reenvia) o pedido ao proprietário.
     *
     * Um pedido novo **substitui** o anterior de propósito: a lista mudou, e
     * deixar o link antigo a abrir sobre a lista velha era pedir ao
     * proprietário que escolhesse entre propostas que já não são as nossas.
     *
     * `sent_at` a null é o que o detalhe lê para dizer que o email NÃO saiu —
     * a mesma disciplina do RGPD e do contrato de angariação.
     *
     * @param  \Illuminate\Support\Collection<int, RealEstateOffer>  $offers
     */
    public static function dispatchForProcess(
        RealEstateProcess $process,
        $offers,
        ?int $consultantId = null
    ): self {
        // LF-1841 — the previous list is superseded only once the new email
        // went out. Superseding first meant an email that did not leave (type
        // off in Definições de Email, bad address, mail failure) killed the
        // link the owner already had and dropped a choice he had already
        // made, with nothing sent in its place.
        $house = $process->resolvedHouse();

        $request = self::create([
            'real_estate_process_id' => $process->id,
            'consultant_id' => $consultantId ?? $process->assigned_user_id ?? $process->creator_id,
            'offers_snapshot' => $offers->map(fn (RealEstateOffer $o) => self::snapshotOffer($o))->values()->all(),
            'asking_price_snapshot' => $house?->askingPrice(),
            'sent_at' => now(),
        ]);

        if (! filter_var($process->owner_email, FILTER_VALIDATE_EMAIL)) {
            $request->update(['sent_at' => null, 'superseded_at' => now()]);
            Log::warning('Escolha de propostas NÃO pedida — email do proprietário inválido', [
                'process_id' => $process->id,
            ]);

            return $request->fresh();
        }

        $sent = EmailNotificationService::send(
            'real_estate_offer_choice_request',
            [
                'client_name' => $process->owner_name,
                'client_email' => $process->owner_email,
                'consultant_name' => $process->responsibleConsultant()?->name,
                'process_number' => $process->number,
                'property_label' => $house?->location,
                'offers_count' => $offers->count(),
                'choice_url' => $request->publicUrl(),
            ],
            $process,
            (string) $process->owner_email
        );

        if (! $sent) {
            // Never active: the list the owner already has stays the open one.
            $request->update(['sent_at' => null, 'superseded_at' => now()]);
            Log::warning('Escolha de propostas: o email do pedido não saiu', [
                'process_id' => $process->id,
                'request_id' => $request->id,
            ]);

            return $request->fresh();
        }

        self::where('real_estate_process_id', $process->id)
            ->whereKeyNot($request->id)
            ->whereNull('superseded_at')
            ->update(['superseded_at' => now()]);

        return $request->fresh();
    }
}
