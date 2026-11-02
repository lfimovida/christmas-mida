<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Flyer do imóvel — LF-100243.
 *
 * **Três modelos que se geram sozinhos** a partir dos dados do imóvel, com o
 * consultor a editar o criativo por cima (decisão do André, 22/09). Não é um
 * ecrã de desenho livre: os campos são sempre os mesmos, o que muda entre
 * modelos é a composição.
 *
 * O que preenche um flyer novo (`defaultFields`): fotografias, preço,
 * localização, tipologia, áreas, quartos, casas de banho, o texto do anúncio
 * que a F3 já guarda e os contactos do consultor responsável. A partir daí o
 * texto é do consultor — nada volta a sobrepor-se ao que ele escreveu.
 *
 * **O que impede a mentira:** ao gravar guarda-se também uma fotografia dos
 * dados do imóvel (`source_snapshot`). O ecrã não diz «gerado a partir dos
 * dados actuais» — compara, e diz o que mudou desde então. `snapshotOf()` é
 * uma função só, usada para escrever e para comparar: duas seriam a mesma
 * armadilha em que a F3 caiu com os títulos da checklist.
 */
class RealEstateFlyer extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'real_estate_process_id' => 'integer',
        'hero_house_image_id' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
        'fields' => 'array',
        'source_snapshot' => 'array',
    ];

    /** Os modelos. Três, como o André pediu («2 ou 3»). */
    public const TEMPLATES = ['classico', 'moderno', 'minimal'];

    public const TEMPLATE_LABELS = [
        'classico' => 'Clássico',
        'moderno' => 'Moderno',
        'minimal' => 'Minimal',
    ];

    public const TEMPLATE_DESCRIPTIONS = [
        'classico' => 'Fotografia em cima, faixa de preço e grelha de características.',
        'moderno' => 'Fotografia a toda a página com o texto por cima.',
        // «Tira de fotografias» era uma promessa que o desenho não cumpre: o
        // flyer tem UMA fotografia, a que o consultor escolheu. E é assim de
        // propósito — puxar as outras do imóvel faria o criativo mudar sozinho
        // quando alguém acrescentasse uma fotografia, sem ninguém o gravar, e
        // era precisamente isso que a comparação com a fotografia dos dados
        // existe para impedir. O que se corrige é a frase, que é o que o
        // consultor lê para escolher o modelo.
        'minimal' => 'Fundo branco, tipografia grande, fotografia em baixo.',
    ];

    /** Os campos editáveis do criativo, pela ordem em que aparecem no ecrã. */
    public const TEXT_FIELDS = [
        'kicker' => 'Etiqueta',
        'headline' => 'Título',
        'price_label' => 'Preço',
        'location_label' => 'Localização',
        'body' => 'Texto',
        'cta' => 'Chamada à ação',
        'contact_name' => 'Contacto — nome',
        'contact_phone' => 'Contacto — telefone',
        'contact_email' => 'Contacto — email',
    ];

    /** Limite por campo de texto, para o criativo caber no papel. */
    public const FIELD_MAX = [
        'kicker' => 40,
        'headline' => 120,
        'price_label' => 40,
        'location_label' => 120,
        'body' => 1200,
        'cta' => 120,
        'contact_name' => 120,
        'contact_phone' => 40,
        'contact_email' => 120,
    ];

    /** Quantas características (tipologia, área, quartos, WC) cabem. */
    public const MAX_SPECS = 6;

    public function process(): BelongsTo
    {
        return $this->belongsTo(RealEstateProcess::class, 'real_estate_process_id');
    }

    public function heroImage(): BelongsTo
    {
        return $this->belongsTo(HouseImage::class, 'hero_house_image_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    // ------------------------------------------------------ preenchimento

    /**
     * «250.000 €», ou null quando não há preço.
     *
     * **Zero conta como «não há».** `houses.price` é NOT NULL, por isso o ramo
     * do null nunca chegava a correr num imóvel real e o `?? 'Sob consulta'`
     * que lhe estava encostado era código morto: um terreno por orçamentar
     * saía com **«0 €» como preço de destaque num flyer impresso**, entregue
     * a um comprador. Nesta base 0 é a única forma que a ausência tem de ser
     * guardada — não há um «zero genuíno» de que isto se distinga.
     */
    public static function formatPrice($price): ?string
    {
        return ((float) $price) > 0 ? number_format((float) $price, 0, ',', '.') . ' €' : null;
    }

    /** «120 m²», ou null quando não há área. Mesma razão do preço. */
    public static function formatArea($area): ?string
    {
        return ((float) $area) > 0 ? number_format((float) $area, 0, ',', '.') . ' m²' : null;
    }

    /**
     * Os dados do imóvel que um flyer usa — a fotografia contra a qual se
     * compara mais tarde.
     *
     * **Uma função só.** É esta que escreve `source_snapshot` ao gravar e é
     * esta que produz o lado «agora» da comparação. Se fossem duas, podiam
     * concordar por acaso e discordar quando interessasse.
     *
     * @return array<string, string|null>
     */
    public static function snapshotOf(?House $house): array
    {
        return [
            'title' => $house?->title,
            'price' => self::formatPrice($house?->price),
            'location' => trim(implode(', ', array_filter([$house?->location, $house?->city]))) ?: null,
            'property_type' => $house?->property_type,
            'area' => self::formatArea($house?->area),
            'bedrooms' => $house?->bedrooms === null ? null : (string) $house->bedrooms,
            'bathrooms' => $house?->bathrooms === null ? null : (string) $house->bathrooms,
            'listing_type' => $house?->listing_type,
        ];
    }

    /** Como se chama cada linha da fotografia, para a frase do ecrã. */
    public const SNAPSHOT_LABELS = [
        'title' => 'Título',
        'price' => 'Preço',
        'location' => 'Localização',
        'property_type' => 'Tipologia',
        'area' => 'Área',
        'bedrooms' => 'Quartos',
        'bathrooms' => 'Casas de banho',
        'listing_type' => 'Tipo de negócio',
    ];

    /**
     * O que mudou no imóvel desde que este flyer foi gravado.
     *
     * Vazio = o flyer está de acordo com o imóvel. O ecrã mostra a lista; não
     * há botão nem frase que **afirme** que está actualizado sem ter comparado.
     *
     * @return array<int, array{field: string, label: string, before: ?string, after: ?string}>
     */
    public function changesSinceSnapshot(?House $house): array
    {
        // **Sem imóvel não há comparação.** `snapshotOf(null)` devolve tudo a
        // null, e comparar contra isso produzia sete linhas a afirmar
        // «Preço: 240.000 € → —», «Área: 108 m² → —». O preço não mudou: o
        // imóvel foi apagado. Quem lê o resultado desta função precisa de
        // perguntar antes se há imóvel (`property_missing` no payload) — é a
        // mesma família de defeitos ao contrário, uma afirmação concreta sobre
        // um estado que não existe.
        return self::changesBetween($this->source_snapshot ?: [], $house);
    }

    /**
     * A comparação em si, para quem guarda a mesma fotografia dos dados (as
     * publicações para redes sociais, LF-100460): uma função só, como o
     * snapshotOf().
     *
     * @param  array<string, string|null>  $then
     * @return array<int, array{field: string, label: string, before: ?string, after: ?string}>
     */
    public static function changesBetween(array $then, ?House $house): array
    {
        if (! $house) {
            return [];
        }

        $now = self::snapshotOf($house);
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

    /**
     * O criativo com que um flyer novo nasce, a partir do imóvel e do processo.
     *
     * @return array<string, mixed>
     */
    public static function defaultFields(RealEstateProcess $process, ?House $house): array
    {
        $consultant = $process->responsibleConsultant();
        $isRent = ($house?->listing_type) === 'rent';

        return [
            'kicker' => $isRent ? 'Arrenda-se' : 'Vende-se',
            'headline' => $house?->title ?: ($house?->property_type ?: 'Imóvel'),
            'price_label' => self::formatPrice($house?->price) ?? 'Sob consulta',
            // Só a localidade (e o distrito), nunca a rua: `houses.location` é a
            // «Morada» do proprietário e o flyer é impresso e distribuído.
            'location_label' => $house?->publicLocality() ?? '',
            'body' => self::bodyFrom($process, $house),
            'cta' => 'Marca a tua visita com a L&F Imovida.',
            'contact_name' => $consultant?->name ?? '',
            'contact_phone' => $consultant?->phone_number ?? '',
            'contact_email' => $consultant?->email ?? '',
            'specs' => self::defaultSpecs($house),
        ];
    }

    /**
     * O texto do flyer nasce do texto do anúncio que a F3 já guarda (escrito
     * pela Mida ou pelo consultor). Sem ele, a descrição do imóvel; sem
     * nenhuma das duas, vazio — nunca texto inventado.
     */
    private static function bodyFrom(RealEstateProcess $process, ?House $house): string
    {
        $text = trim((string) ($process->marketing_listing_text ?: $house?->description ?: ''));

        return mb_substr($text, 0, self::FIELD_MAX['body']);
    }

    /** @return array<int, array{label: string, value: string}> */
    public static function defaultSpecs(?House $house): array
    {
        $specs = [];

        if ($house?->property_type) {
            $specs[] = ['label' => 'Tipologia', 'value' => $house->property_type];
        }
        if (($area = self::formatArea($house?->area)) !== null) {
            $specs[] = ['label' => 'Área bruta', 'value' => $area];
        }
        // `> 0` e não `!== null`. E a razão é mais forte do que «zero é feio»:
        // `houses.bedrooms` e `houses.bathrooms` são **NOT NULL**, por isso o
        // `!== null` que aqui estava era inalcançável e nunca suprimiu nada.
        // Nesta base **0 é a única forma que a ausência tem de ser guardada**;
        // não existe um «zero genuíno» de que a distinguir.
        //
        // O caso do T0 fica bem — perde «Quartos», mantém «Casas de banho», e a
        // Tipologia já diz T0. O custo real é um T2 com 0 casas de banho, que
        // deixa de mostrar a lacuna nos dados — e esse aviso pertence ao ecrã
        // do imóvel, não ao flyer de marketing.
        if (($house?->bedrooms ?? 0) > 0) {
            $specs[] = ['label' => 'Quartos', 'value' => (string) $house->bedrooms];
        }
        if (($house?->bathrooms ?? 0) > 0) {
            $specs[] = ['label' => 'Casas de banho', 'value' => (string) $house->bathrooms];
        }
        if ($house?->energy_rating) {
            $specs[] = ['label' => 'Classe energética', 'value' => $house->energy_rating];
        }

        return array_slice($specs, 0, self::MAX_SPECS);
    }
}
