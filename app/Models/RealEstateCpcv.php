<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * CPCV — Contrato-Promessa de Compra e Venda (LF-100244, ecrã 54 do XD).
 *
 * **Generated from the process data, plus manual clauses** (meeting of
 * 24/09, which superseded Margarida's 09/09 «no template»). The part the
 * system knows — the parties, the property and the price — comes from
 * `generatedSections()`, derived live and never stored, so it cannot go stale.
 * What the system does not know (identity documents, addresses, the land
 * registry, place and date) the consultant completes on the card
 * (`particulars`, LF-100386); until then it prints as `[a preencher]`. The
 * deposit and the deed deadline point to the clause that settles them. The clauses themselves are still written by the consultant, with
 * the Mida's help. No legal clause text is invented here: the draft must be
 * validated by Francisco Barbosa (CEO) before anyone signs it.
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
        'particulars' => 'array',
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
     * LF-100386 — what the process cannot know, completed on the CPCV card and
     * stored in `particulars`. The buyer's NIF is not here: it belongs to the
     * deal offer and is saved there.
     */
    public const PARTICULARS = [
        'seller_marital_status' => 'Estado civil e regime de bens',
        'seller_id_document' => 'Documento de identificação',
        'seller_address' => 'Morada',
        'buyer_marital_status' => 'Estado civil e regime de bens',
        'buyer_id_document' => 'Documento de identificação',
        'buyer_address' => 'Morada',
        'land_registry' => 'Descrição predial',
        'tax_registration' => 'Inscrição matricial',
        'use_licence' => 'Licença de utilização',
        'signing_place' => 'Local',
        'signing_date' => 'Data',
    ];

    /**
     * The buyer's own elements belong to the offer they were written for
     * (`particulars.buyer_offer_id`): when the deal moves to another buyer
     * they must not print next to the new name.
     */
    public const BUYER_PARTICULARS = ['buyer_marital_status', 'buyer_id_document', 'buyer_address'];

    public const PARTICULAR_MAX = 500;

    /** Example shown inside each empty field, so the consultant knows what the contract expects. */
    public const PARTICULAR_PLACEHOLDERS = [
        'seller_marital_status' => 'Ex.: casado com Maria Silva, comunhão de adquiridos',
        'seller_id_document' => 'Ex.: CC n.º 12345678 9ZZ0, válido até 01-01-2030',
        'seller_address' => 'Ex.: Rua Direita, 10, 5000-000 Vila Real',
        'buyer_marital_status' => 'Ex.: solteiro, maior',
        'buyer_id_document' => 'Ex.: CC n.º 12345678 9ZZ0, válido até 01-01-2030',
        'buyer_address' => 'Ex.: Rua Direita, 10, 5000-000 Vila Real',
        'land_registry' => 'Ex.: n.º 1234/Mateus, CRP de Vila Real',
        'tax_registration' => 'Ex.: artigo urbano 567 de Mateus',
        'use_licence' => 'Ex.: n.º 123/2005, de 12-03-2005, CM Vila Real',
        'signing_place' => 'Ex.: Vila Real',
        'signing_date' => '',
    ];

    private const MONTHS = [1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

    /**
     * The part of the CPCV generated from the process data.
     *
     * Derived on every call from the process and the deal offer — the same
     * `dealOffer()` the card and the credit analysis use — so the printed
     * contract always names the deal the screen names. What the consultant
     * completed on the card (`$cpcv->particulars`) fills the lines the process
     * cannot know; the deposit and the deed deadline point to the clause whose
     * title names them.
     *
     * A line with `field` is completed on the CPCV card; `input` is its raw
     * value for the form.
     *
     * @return array<int, array{key: string, title: string, lines: array<int, array{label: string, value: string, missing: bool, field: ?string, input: ?string}>}>
     */
    public static function generatedSections(RealEstateProcess $process, ?RealEstateOffer $offer, ?self $cpcv = null): array
    {
        $house = $process->resolvedHouse();
        $particulars = $cpcv ? $cpcv->particularValuesFor($offer) : [];
        $line = function (string $label, $value, string $missing = self::MISSING, ?string $field = null, ?string $input = null): array {
            $value = is_string($value) ? trim($value) : $value;
            $absent = $value === null || $value === '';

            return [
                'label' => $label,
                'value' => $absent ? $missing : (string) $value,
                'missing' => $absent,
                'field' => $field,
                'input' => $field ? ($input ?? ($absent ? '' : (string) $value)) : null,
            ];
        };
        $own = fn (string $key) => $line(self::PARTICULARS[$key], $particulars[$key] ?? null, self::MISSING, $key);

        $area = $house && (float) $house->area > 0
            ? rtrim(rtrim(number_format((float) $house->area, 2, ',', ' '), '0'), ',') . ' m²'
            : null;

        $clauses = $cpcv ? $cpcv->clauseList() : [];
        $date = $particulars['signing_date'] ?? null;

        return [
            [
                'key' => 'seller',
                'title' => 'Primeiro outorgante — promitente-vendedor',
                'lines' => [
                    $line('Nome', $process->owner_name),
                    $line('NIF', $process->owner_nif),
                    $own('seller_marital_status'),
                    $own('seller_id_document'),
                    $own('seller_address'),
                ],
            ],
            [
                'key' => 'buyer',
                'title' => 'Segundo outorgante — promitente-comprador',
                'lines' => [
                    $line('Nome', $offer?->buyer_name),
                    // Saved on the deal offer, so it can only be completed once there is one.
                    $line('NIF', $offer?->buyer_nif, self::MISSING, $offer ? 'buyer_nif' : null),
                    $own('buyer_marital_status'),
                    $own('buyer_id_document'),
                    $own('buyer_address'),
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
                    $own('land_registry'),
                    $own('tax_registration'),
                    $own('use_licence'),
                ],
            ],
            [
                'key' => 'price',
                'title' => 'Preço',
                'lines' => [
                    $line('Preço acordado', $offer ? number_format((float) $offer->amount, 2, ',', ' ') . ' €' : null),
                    $line('Sinal e forma de pagamento', self::clausePointer($clauses, 'sinal'), self::MISSING_IN_CLAUSES),
                    $line('Prazo para a escritura', self::clausePointer($clauses, 'escritura'), self::MISSING_IN_CLAUSES),
                ],
            ],
            [
                'key' => 'signing',
                'title' => 'Local e data',
                'lines' => [
                    $own('signing_place'),
                    $line(self::PARTICULARS['signing_date'], self::longDate($date), self::MISSING, 'signing_date', $date ?? ''),
                ],
            ],
        ];
    }

    /**
     * «ver Cláusula 2.ª» for the clause whose title names the subject, by the
     * same numbering the printed contract uses. Matched on the title, not on a
     * stored position, so reordering the clauses keeps it right.
     */
    private static function clausePointer(array $clauses, string $word): ?string
    {
        $numbers = [];
        foreach (array_values($clauses) as $i => $clause) {
            if (str_contains(Str::lower(Str::ascii((string) ($clause['title'] ?? ''))), $word)) {
                $numbers[] = ($i + 1) . '.ª';
            }
        }

        if ($numbers === []) {
            return null;
        }

        return count($numbers) === 1
            ? 'ver Cláusula ' . $numbers[0]
            : 'ver Cláusulas ' . implode(', ', array_slice($numbers, 0, -1)) . ' e ' . end($numbers);
    }

    private static function longDate(?string $date): ?string
    {
        if (! $date || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        $d = Carbon::createFromFormat('!Y-m-d', $date);

        return $d->day . ' de ' . self::MONTHS[$d->month] . ' de ' . $d->year;
    }

    /** @return array<string, string> the completed particulars, blanks dropped. */
    public function particularValues(): array
    {
        return array_filter(
            array_intersect_key((array) ($this->particulars ?: []), self::PARTICULARS),
            fn ($v) => is_string($v) && trim($v) !== ''
        );
    }

    /**
     * The particulars that still apply to this deal: the buyer's own elements
     * are dropped when they were written for another offer.
     *
     * @return array<string, string>
     */
    public function particularValuesFor(?RealEstateOffer $offer): array
    {
        $values = $this->particularValues();

        return $this->buyerElementsBelongElsewhere($offer)
            ? array_diff_key($values, array_flip(self::BUYER_PARTICULARS))
            : $values;
    }

    /**
     * The buyer's name the dropped elements were written for, so the card can
     * say whose they were; null when nothing was dropped.
     */
    public function previousBuyerName(?RealEstateOffer $offer): ?string
    {
        if (! $this->buyerElementsBelongElsewhere($offer)) {
            return null;
        }

        return RealEstateOffer::whereKey($this->particulars['buyer_offer_id'])->value('buyer_name') ?: 'outro comprador';
    }

    private function buyerElementsBelongElsewhere(?RealEstateOffer $offer): bool
    {
        $writtenFor = $this->particulars['buyer_offer_id'] ?? null;

        return $writtenFor !== null
            && (int) $writtenFor !== $offer?->id
            && array_intersect_key($this->particularValues(), array_flip(self::BUYER_PARTICULARS)) !== [];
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
