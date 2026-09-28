<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CPCV — Contrato-Promessa de Compra e Venda (LF-100244, ecrã 54 do XD).
 *
 * **Generated from the process data, plus manual clauses** (meeting of
 * 24/09, which superseded Margarida's 09/09 «no template»). The part the
 * system knows — the parties, the property and the price — comes from
 * `generatedSections()`, derived live and never stored, so it cannot go stale.
 * What the system does not know (the deposit, the deed deadline, identity
 * documents) is left as `[a preencher]` for the consultant to settle in the
 * clauses. The clauses themselves are still written by the consultant, with
 * the Mida's help. No legal clause text is invented here: the draft must be
 * validated by Francisco before anyone signs it.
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

    /** What the system cannot know; printed as-is for the consultant to fill in. */
    public const MISSING = '[a preencher]';

    public const MISSING_IN_CLAUSES = '[a definir nas cláusulas]';

    /**
     * The part of the CPCV generated from the process data.
     *
     * Derived on every call from the process and the deal offer — the same
     * `dealOffer()` the card and the credit analysis use — so the printed
     * contract always names the deal the screen names.
     *
     * @return array<int, array{key: string, title: string, lines: array<int, array{label: string, value: string, missing: bool}>}>
     */
    public static function generatedSections(RealEstateProcess $process, ?RealEstateOffer $offer): array
    {
        $house = $process->resolvedHouse();
        $line = function (string $label, $value, string $missing = self::MISSING): array {
            $value = is_string($value) ? trim($value) : $value;
            $absent = $value === null || $value === '';

            return ['label' => $label, 'value' => $absent ? $missing : (string) $value, 'missing' => $absent];
        };

        $area = $house && (float) $house->area > 0
            ? rtrim(rtrim(number_format((float) $house->area, 2, ',', ' '), '0'), ',') . ' m²'
            : null;

        return [
            [
                'key' => 'seller',
                'title' => 'Primeiro outorgante — promitente-vendedor',
                'lines' => [
                    $line('Nome', $process->owner_name),
                    $line('NIF', $process->owner_nif),
                    $line('Morada e documento de identificação', null),
                ],
            ],
            [
                'key' => 'buyer',
                'title' => 'Segundo outorgante — promitente-comprador',
                'lines' => [
                    $line('Nome', $offer?->buyer_name),
                    $line('NIF', $offer?->buyer_nif),
                    $line('Morada e documento de identificação', null),
                ],
            ],
            [
                'key' => 'property',
                'title' => 'Imóvel prometido vender',
                'lines' => [
                    $line('Morada', $house?->location),
                    $line('Zona e localidade', trim(implode(', ', array_filter([$house?->district, $house?->city])))),
                    $line('Tipologia', $house?->property_type),
                    $line('Área', $area),
                    $line('Descrição predial e inscrição matricial', null),
                ],
            ],
            [
                'key' => 'price',
                'title' => 'Preço',
                'lines' => [
                    $line('Preço acordado', $offer ? number_format((float) $offer->amount, 2, ',', ' ') . ' €' : null),
                    $line('Sinal e forma de pagamento', null, self::MISSING_IN_CLAUSES),
                    $line('Prazo para a escritura', null, self::MISSING_IN_CLAUSES),
                ],
            ],
        ];
    }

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
