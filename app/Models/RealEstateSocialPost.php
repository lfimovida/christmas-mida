<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Publicação para redes sociais do imóvel — LF-100460 (parte 1).
 *
 * O mesmo princípio dos flyers (RealEstateFlyer, LF-100243): nasce preenchida
 * a partir do imóvel e o consultor edita por cima. O que muda é o objeto:
 *
 *  - a IMAGEM tem o tamanho exato de uma rede (FORMATS, em píxeis) e é
 *    desenhada no browser (resources/js/lib/socialPost.js) — a mesma função
 *    desenha a pré-visualização e o PNG que se descarrega, para o que se vê e
 *    o que se publica não poderem divergir;
 *  - a LEGENDA (`caption`) é o texto da publicação, a copiar para a rede.
 *
 * Não publica em rede nenhuma: não há ligação às contas da L&F. O consultor
 * descarrega a imagem, copia a legenda e publica.
 */
class RealEstateSocialPost extends Model
{
    protected $guarded = [];

    protected $casts = [
        'real_estate_process_id' => 'integer',
        'hero_house_image_id' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
        'fields' => 'array',
        'source_snapshot' => 'array',
    ];

    /**
     * Os formatos: chave => [largura, altura] em píxeis, os tamanhos que as
     * redes recomendam para uma imagem de publicação.
     */
    public const FORMATS = [
        'square' => [1080, 1080],
        'portrait' => [1080, 1350],
        'story' => [1080, 1920],
        'landscape' => [1200, 630],
    ];

    public const FORMAT_LABELS = [
        'square' => 'Quadrado (Instagram e Facebook)',
        'portrait' => 'Vertical 4:5 (Instagram)',
        'story' => 'Story / Reels 9:16',
        'landscape' => 'Horizontal (Facebook e LinkedIn)',
    ];

    /** O texto que vai SOBRE a imagem, pela ordem do ecrã. */
    public const TEXT_FIELDS = [
        'kicker' => 'Etiqueta',
        'headline' => 'Título',
        'price_label' => 'Preço',
        'location_label' => 'Localização',
        'cta' => 'Chamada à ação',
    ];

    /** Curtos de propósito: é texto sobre uma fotografia vista num telemóvel. */
    public const FIELD_MAX = [
        'kicker' => 30,
        'headline' => 80,
        'price_label' => 30,
        'location_label' => 80,
        'cta' => 60,
    ];

    /** O limite de texto de uma publicação no Instagram (o mais curto das três redes). */
    public const CAPTION_MAX = 2200;

    /** O texto do anúncio que entra na legenda nova (o resto fica no anúncio). */
    private const CAPTION_BODY_MAX = 1200;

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

    /** O que mudou no imóvel desde que esta publicação foi gravada (a comparação dos flyers). */
    public function changesSinceSnapshot(?House $house): array
    {
        return RealEstateFlyer::changesBetween($this->source_snapshot ?: [], $house);
    }

    /**
     * O texto sobre a imagem de uma publicação nova: o mesmo ponto de partida
     * do flyer (RealEstateFlyer::defaultFields), cortado aos limites daqui.
     *
     * @return array<string, string>
     */
    public static function defaultFields(RealEstateProcess $process, ?House $house): array
    {
        $flyer = RealEstateFlyer::defaultFields($process, $house);
        $fields = [];
        foreach (self::FIELD_MAX as $key => $max) {
            $fields[$key] = mb_substr((string) ($flyer[$key] ?? ''), 0, $max);
        }
        $fields['location_label'] = mb_substr(self::publicLocality($house), 0, self::FIELD_MAX['location_label']);
        $fields['cta'] = mb_substr('Marque a sua visita com a L&F Imovida.', 0, self::FIELD_MAX['cta']);

        return $fields;
    }

    /**
     * A legenda de uma publicação nova, a partir do que o processo já sabe:
     * título, o texto do anúncio (ou a descrição do imóvel), preço, tipologia
     * e localização, o contacto do consultor e hashtags dos próprios dados.
     * Sem dados não se inventa: a linha não entra.
     */
    public static function defaultCaption(RealEstateProcess $process, ?House $house): string
    {
        $consultant = $process->responsibleConsultant();
        $isRent = ($house?->listing_type) === 'rent';
        $headline = trim((string) ($house?->title ?: $house?->property_type ?: ''));
        $body = trim((string) ($process->marketing_listing_text ?: $house?->description ?: ''));
        if (mb_strlen($body) > self::CAPTION_BODY_MAX) {
            $body = rtrim(mb_substr($body, 0, self::CAPTION_BODY_MAX - 1)) . '…';
        }
        $location = self::publicLocality($house);
        $facts = array_filter([
            ($price = RealEstateFlyer::formatPrice($house?->price)) ? ($isRent ? 'Renda: ' : 'Preço: ') . $price : null,
            $house?->property_type ?: null,
            ($area = RealEstateFlyer::formatArea($house?->area)) ? $area : null,
            $location !== '' ? $location : null,
        ]);
        $contact = $consultant
            ? trim('Contacte ' . $consultant->name . ': ' . implode(' · ', array_filter([$consultant->phone_number, $consultant->email])), ': ')
            : null;

        $blocks = array_filter([
            $headline !== '' ? ($isRent ? 'Arrenda-se — ' : 'Vende-se — ') . $headline : null,
            $body !== '' ? $body : null,
            $facts !== [] ? implode(' · ', $facts) : null,
            $contact,
            implode(' ', self::hashtags($house, $isRent)),
        ], fn ($b) => $b !== null && $b !== '');

        return mb_substr(implode("\n\n", $blocks), 0, self::CAPTION_MAX);
    }

    /**
     * A localização que uma publicação pública pode levar: a localidade e o
     * distrito, nunca `houses.location`. No processo imobiliário esse campo é
     * a «Morada» (Create.jsx, Detail.jsx): rua e número de porta do
     * proprietário, que não vão para as redes (LF-100460, revisão do #840).
     */
    public static function publicLocality(?House $house): string
    {
        $parts = [];
        foreach ([$house?->city, $house?->district] as $part) {
            $part = trim((string) $part);
            if ($part !== '' && ! in_array(mb_strtolower($part), array_map('mb_strtolower', $parts), true)) {
                $parts[] = $part;
            }
        }

        return implode(', ', $parts);
    }

    /** @return string[] hashtags a partir dos dados (cidade, tipologia, negócio) */
    public static function hashtags(?House $house, bool $isRent): array
    {
        $tag = fn (?string $text) => ($t = preg_replace('/[^\pL\pN]+/u', '', (string) $text)) !== '' ? '#' . $t : null;

        return array_values(array_unique(array_filter([
            '#LFImovida',
            '#imobiliario',
            $isRent ? '#arrendamento' : '#venda',
            $tag($house?->city),
            $tag($house?->property_type),
        ])));
    }
}
