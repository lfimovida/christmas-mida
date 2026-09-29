<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Proposta de compra — LF-100244 (ecrã 53 do XD).
 *
 * ## «Recebida» não é «registada»
 *
 * É a regra que mais pesa nesta fatia, porque é aqui que gente de fora escreve
 * mais. Uma proposta que entra pelo link público nasce com `registered_at` a
 * NULL: está **recebida**. Não conta para nada — não vai ao proprietário, não
 * pode ser aceite, não dá origem a CPCV, não faz o processo andar. Só o acto
 * explícito e autenticado do consultor (`register()`) lhe põe a data, e é essa
 * data que a torna uma proposta do processo.
 *
 * A entrada manual do consultor nasce já registada: quem a escreveu foi ele.
 *
 * ## O estado é derivado, nunca guardado
 *
 * Não há coluna `status`. O estado lê-se das datas, por ordem de
 * irreversibilidade, para não poder haver duas verdades sobre a mesma
 * proposta — a família de defeitos que este módulo já produziu quatro vezes.
 *
 * ## A diferença face ao preço pedido
 *
 * Calcula-se **ao vivo** contra o preço actual do imóvel. O
 * `asking_price_snapshot` guarda o preço que estava em vigor quando a proposta
 * entrou, e serve só para uma coisa: poder dizer «o preço pedido mudou desde
 * que esta proposta chegou» em vez de mostrar uma percentagem sobre um preço
 * que o comprador nunca viu.
 */
class RealEstateOffer extends Model
{
    protected $guarded = [];

    /** Prova de auditoria: fica na base de dados, não sai para o browser. */
    protected $hidden = [
        'received_ip',
        'received_user_agent',
    ];

    protected $casts = [
        'real_estate_process_id' => 'integer',
        'real_estate_offer_link_id' => 'integer',
        'amount' => 'decimal:2',
        'asking_price_snapshot' => 'decimal:2',
        'wants_our_credit' => 'boolean',
        'received_at' => 'datetime',
        'registered_at' => 'datetime',
        'rejected_at' => 'datetime',
        'withdrawn_at' => 'datetime',
        'accepted_at' => 'datetime',
    ];

    public const SOURCE_CONSULTANT = 'consultor';

    public const SOURCE_PUBLIC_LINK = 'link_publico';

    public const SOURCES = [self::SOURCE_CONSULTANT, self::SOURCE_PUBLIC_LINK];

    public const SOURCE_LABELS = [
        self::SOURCE_CONSULTANT => 'Registada pelo consultor',
        self::SOURCE_PUBLIC_LINK => 'Recebida por link público',
    ];

    /** Os estados possíveis, derivados. Ver `status()`. */
    public const STATUS_LABELS = [
        'recebida' => 'Recebida — por registar',
        'registada' => 'Registada',
        'aceite' => 'Aceite',
        'recusada' => 'Recusada',
        'retirada' => 'Retirada',
    ];

    // ---------------------------------------------------------------- relações

    public function process(): BelongsTo
    {
        return $this->belongsTo(RealEstateProcess::class, 'real_estate_process_id');
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(RealEstateOfferLink::class, 'real_estate_offer_link_id');
    }

    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    // ------------------------------------------------------------------ estado

    /**
     * O estado, derivado das datas. A ordem é deliberada: o que é definitivo
     * ganha ao que é provisório, para nunca se mostrar «Aceite» sobre uma
     * proposta que o comprador entretanto retirou.
     */
    public function status(): string
    {
        return match (true) {
            $this->withdrawn_at !== null => 'retirada',
            $this->rejected_at !== null => 'recusada',
            $this->accepted_at !== null => 'aceite',
            $this->registered_at === null => 'recebida',
            default => 'registada',
        };
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status()] ?? $this->status();
    }

    /** Registada e ainda em jogo: é isto que pode ir ao proprietário. */
    public function isLive(): bool
    {
        return in_array($this->status(), ['registada', 'aceite'], true);
    }

    public function awaitsRegistration(): bool
    {
        return $this->status() === 'recebida';
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNotNull('registered_at')
            ->whereNull('rejected_at')
            ->whereNull('withdrawn_at');
    }

    public function scopeAwaitingRegistration(Builder $query): Builder
    {
        return $query->whereNull('registered_at')
            ->whereNull('rejected_at')
            ->whereNull('withdrawn_at');
    }

    // ------------------------------------------------------- diferença de preço

    /**
     * A diferença face ao preço pedido — em euros e em percentagem.
     *
     * Contra o preço que o imóvel tem AGORA. Null quando não há preço pedido:
     * sem preço não há diferença, e inventar zero seria dizer que a proposta
     * bate certo com um número que não existe.
     *
     * @return array{amount: float, pct: ?float, asking: float}|null
     */
    public function differenceAgainst(?float $askingPrice): ?array
    {
        if ($askingPrice === null || $askingPrice <= 0) {
            return null;
        }

        $amount = (float) $this->amount;

        return [
            'asking' => $askingPrice,
            'amount' => round($amount - $askingPrice, 2),
            'pct' => round((($amount - $askingPrice) / $askingPrice) * 100, 2),
        ];
    }

    /**
     * O preço pedido mudou desde que esta proposta entrou?
     *
     * @return array{before: float, after: float}|null
     */
    public function askingPriceChange(?float $askingPrice): ?array
    {
        // 0 é «sem preço» (regra da F4), não um preço de que se mudou.
        if (! ((float) $this->asking_price_snapshot > 0) || ! ($askingPrice > 0)) {
            return null;
        }

        $before = (float) $this->asking_price_snapshot;

        if (abs($before - $askingPrice) < 0.005) {
            return null;
        }

        return ['before' => $before, 'after' => $askingPrice];
    }
}
