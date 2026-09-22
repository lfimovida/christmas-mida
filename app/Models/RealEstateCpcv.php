<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CPCV — Contrato-Promessa de Compra e Venda (LF-100244, ecrã 54 do XD).
 *
 * **Não há template.** A Margarida foi explícita (09/09, Q6): cada CPCV é
 * diferente, a Mida *ajuda a redigir*, mas as cláusulas são escritas pelo
 * consultor. Por isso esta classe não tem nem uma linha de texto jurídico:
 * tem uma lista ordenada de cláusulas que nasce vazia. O apoio jurídico ao
 * conteúdo é do Francisco e não está nesta fatia.
 *
 * ## Snapshot e comparação
 *
 * `source_snapshot` guarda o que era verdade quando as cláusulas foram
 * gravadas: o valor da proposta escolhida, o preço pedido, o nome do comprador
 * e o do proprietário. `changesSinceSnapshot()` compara com o presente. Um
 * rascunho de CPCV que descreve um preço que mudou é exactamente o defeito que
 * esta fatia não pode repetir — não se promete frescura, compara-se.
 */
class RealEstateCpcv extends Model
{
    protected $guarded = [];

    protected $casts = [
        'real_estate_process_id' => 'integer',
        'real_estate_offer_id' => 'integer',
        'clauses' => 'array',
        'source_snapshot' => 'array',
        'clauses_updated_at' => 'datetime',
        'signed_registered_at' => 'datetime',
    ];

    public const CLAUSE_TITLE_MAX = 160;

    public const CLAUSE_BODY_MAX = 8000;

    public const MAX_CLAUSES = 40;

    public const SNAPSHOT_LABELS = [
        'offer_amount' => 'Valor da proposta',
        'asking_price' => 'Preço pedido',
        'buyer_name' => 'Comprador',
        'owner_name' => 'Proprietário',
        'property_label' => 'Imóvel',
    ];

    public function process(): BelongsTo
    {
        return $this->belongsTo(RealEstateProcess::class, 'real_estate_process_id');
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(RealEstateOffer::class, 'real_estate_offer_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'clauses_updated_by');
    }

    public function signedDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'signed_document_id');
    }

    public function signedRegistrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_registered_by');
    }

    /** @return array<int, array{title: string, body: string}> */
    public function clauseList(): array
    {
        return array_values(array_filter(
            (array) ($this->clauses ?: []),
            fn ($c) => is_array($c) && (trim((string) ($c['body'] ?? '')) !== '' || trim((string) ($c['title'] ?? '')) !== '')
        ));
    }

    public function hasClauses(): bool
    {
        return $this->clauseList() !== [];
    }

    public function hasSignedDocument(): bool
    {
        return $this->signed_document_id !== null;
    }

    /**
     * O que era verdade no momento em que as cláusulas foram gravadas.
     *
     * @return array<string, mixed>
     */
    public static function snapshotOf(RealEstateProcess $process, ?RealEstateOffer $offer): array
    {
        $house = $process->resolvedHouse();

        return [
            'offer_amount' => $offer ? (float) $offer->amount : null,
            'asking_price' => $house?->price !== null ? (float) $house->price : null,
            'buyer_name' => $offer?->buyer_name,
            'owner_name' => $process->owner_name,
            'property_label' => $house?->location,
        ];
    }

    /**
     * O que mudou desde então. Lista vazia = o rascunho continua a descrever o
     * negócio que descrevia.
     *
     * @return array<int, array{field: string, label: string, before: mixed, after: mixed}>
     */
    public function changesSinceSnapshot(RealEstateProcess $process, ?RealEstateOffer $offer): array
    {
        $then = $this->source_snapshot ?: [];

        // Sem snapshot não há comparação possível — e dizer «nada mudou» seria
        // afirmar o que não se verificou. Devolve-se vazio, e o ecrã distingue
        // «nada mudou» de «nunca foi gravado» pelo `clauses_updated_at`.
        if (! $then) {
            return [];
        }

        $now = self::snapshotOf($process, $offer);
        $changes = [];

        foreach ($now as $key => $value) {
            $before = $then[$key] ?? null;
            if ((string) $before !== (string) $value) {
                $changes[] = [
                    'field' => $key,
                    'label' => self::SNAPSHOT_LABELS[$key] ?? $key,
                    'before' => $before,
                    'after' => $value,
                ];
            }
        }

        return $changes;
    }
}
