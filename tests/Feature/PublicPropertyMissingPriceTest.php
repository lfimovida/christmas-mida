<?php

namespace Tests\Feature;

use App\Models\House;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100295 — um imóvel sem preço não sai para o site público como «0€».
 *
 * `houses.price` e `houses.area` são NOT NULL e a validação aceita `min:0`
 * (RealEstateProcessController), por isso **0 é a única forma que a ausência
 * tem de ser guardada** nesta base. Um terreno por orçamentar era gravado
 * assim e chegava ao comprador, sem sessão iniciada, como «0€» / «0 m²» — e
 * como `terreno em Tavira - 0€` no título da página.
 *
 * Cada asserção negativa deste ficheiro anda com o seu CONTROLO POSITIVO: sem
 * ele, um acessor que devolvesse sempre null passaria em tudo e não se provava
 * nada. Por isso quase todos os testes criam DOIS imóveis — um por preencher e
 * um real — e verificam a resposta dos dois ao mesmo tempo.
 */
class PublicPropertyMissingPriceTest extends TestCase
{
    use RefreshDatabase;

    private function house(array $overrides = []): House
    {
        return House::create(array_merge([
            'title'         => 'Terreno em Tavira',
            'listing_type'  => 'buy',
            'location'      => 'Tavira',
            'city'          => 'Tavira',
            'property_type' => 'terreno',
            'price'         => 240000,
            'bedrooms'      => 0,
            'bathrooms'     => 0,
            'area'          => 120,
            'is_active'     => true,
        ], $overrides));
    }

    /** Como o consultor grava um terreno «sob consulta»: zeros. */
    private function unpriced(array $overrides = []): House
    {
        return $this->house(array_merge(['price' => 0, 'area' => 0, 'lot_size' => 0], $overrides));
    }

    // ----------------------------------------------------------- os acessores

    public function test_zero_price_has_no_formatted_price(): void
    {
        $this->assertNull($this->unpriced()->formatted_price);
    }

    /** O controlo positivo do preço: com preço, o preço aparece, formatado. */
    public function test_a_real_price_is_still_formatted(): void
    {
        $this->assertSame('240.000€', $this->house(['price' => 240000])->formatted_price);
    }

    public function test_zero_area_has_no_formatted_area(): void
    {
        $this->assertNull($this->unpriced()->formatted_area);
    }

    /** O controlo positivo da área. */
    public function test_a_real_area_is_still_formatted(): void
    {
        $this->assertSame('120 m²', $this->house(['area' => 120])->formatted_area);
    }

    /**
     * O lote tinha guarda — mas só contra o null. `lot_size` é lançado para
     * `decimal:2`, ou seja a string "0.00", e "0.00" é VERDADEIRA em PHP (só ""
     * e "0" são falsas): com 0 no lote o `$this->lot_size ?` deixava passar
     * «0 m²» na mesma. Era o acessor «que já guardava».
     */
    public function test_zero_lot_size_has_no_formatted_lot_size(): void
    {
        $house = $this->unpriced();

        // A PREMISSA, ASSERIDA e não só escrita em comentário. A correcção
        // inteira existe porque um idioma que PARECIA uma guarda não era uma;
        // um comentário a explicar isso sofre da mesma doença — lê-se bem e
        // não verifica nada. Se o cast deixar de devolver a string, ou se o
        // PHP mudar o que é verdadeiro, falha aqui em vez de este teste passar
        // a dizer outra coisa em silêncio.
        $this->assertSame('0.00', $house->lot_size, 'o cast decimal:2 deixou de devolver a string');
        $this->assertTrue((bool) $house->lot_size, '"0.00" deixou de ser verdadeira em PHP');
        $this->assertFalse((float) $house->lot_size > 0, 'o `> 0` deixou de distinguir o zero');

        $this->assertNull($house->formatted_lot_size);
    }

    public function test_a_null_lot_size_has_no_formatted_lot_size(): void
    {
        $this->assertNull($this->house(['lot_size' => null])->formatted_lot_size);
    }

    /** O controlo positivo do lote. */
    public function test_a_real_lot_size_is_still_formatted(): void
    {
        $this->assertSame('500 m²', $this->house(['lot_size' => 500])->formatted_lot_size);
    }

    // ------------------------------------------- a ficha pública, sem sessão

    public function test_the_public_property_page_shows_no_zero_price_to_a_visitor(): void
    {
        $unpriced = $this->unpriced();
        $priced   = $this->house(['price' => 240000, 'area' => 120, 'lot_size' => 500]);

        $property = $this->get("/imobiliario/{$unpriced->id}")
            ->assertOk()
            ->viewData('page')['props']['property'];

        $this->assertNull($property['formatted_price']);
        $this->assertNull($property['formatted_area']);
        $this->assertNull($property['formatted_lot_size']);

        // O controlo positivo NA MESMA superfície: a rota continua a formatar.
        $other = $this->get("/imobiliario/{$priced->id}")
            ->assertOk()
            ->viewData('page')['props']['property'];

        $this->assertSame('240.000€', $other['formatted_price']);
        $this->assertSame('120 m²', $other['formatted_area']);
        $this->assertSame('500 m²', $other['formatted_lot_size']);
    }

    /**
     * O que vai DENTRO do HTML servido — o `data-page` da Inertia, que é o que
     * o browser desempacota para desenhar a página.
     *
     * A primeira versão deste teste procurava «0€» no HTML em bruto e passava
     * sempre, com guarda ou sem ela: o `json_encode` escapa o Unicode, por isso
     * o que lá está é `0\u20ac`. Era uma asserção que não protegia nada. Aqui
     * o payload é descodificado antes de se procurar, e a busca vem com o seu
     * controlo positivo — se a descodificação falhasse, o preço real também não
     * apareceria e o teste dizia-o.
     */
    public function test_the_payload_delivered_to_the_browser_carries_no_zero_price(): void
    {
        $unpricedPayload = $this->deliveredPayload($this->unpriced()->id);

        $this->assertStringContainsString('"formatted_price":null', $unpricedPayload);
        $this->assertStringNotContainsString('0€', $unpricedPayload);
        $this->assertStringNotContainsString('0 m²', $unpricedPayload);

        // O controlo positivo: no mesmo formato, um preço real chega inteiro.
        $pricedPayload = $this->deliveredPayload(
            $this->house(['price' => 240000, 'area' => 120])->id
        );

        $this->assertStringContainsString('240.000€', $pricedPayload);
        $this->assertStringContainsString('120 m²', $pricedPayload);
    }

    /** O `data-page` da Inertia tal como o browser o lê: desescapado. */
    private function deliveredPayload(int $houseId): string
    {
        $html = $this->get("/imobiliario/{$houseId}")->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-page="/', $html, 'a página não trouxe data-page nenhum');
        preg_match('/data-page="([^"]*)"/', $html, $m);

        $json = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        $decoded = json_decode($json, true);
        $this->assertIsArray($decoded, 'o data-page não descodificou — a busca seria vazia');
        $this->assertArrayHasKey('property', $decoded['props'], 'o payload não traz o imóvel');

        return json_encode($decoded['props']['property'], JSON_UNESCAPED_UNICODE);
    }

    // -------------------------------------------- o índice público, sem sessão

    public function test_the_public_index_lists_no_zero_price(): void
    {
        $this->unpriced();
        $this->house(['title' => 'Moradia em Faro', 'property_type' => 'moradia', 'price' => 315000, 'area' => 180]);

        $houses = collect($this->get('/imobiliario')->assertOk()->viewData('page')['props']['houses'])
            ->keyBy('property_type');

        $this->assertCount(2, $houses, 'o índice tem de listar os dois — senão não há controlo positivo');
        $this->assertNull($houses['terreno']['formatted_price']);
        $this->assertNull($houses['terreno']['formatted_area']);

        // O controlo positivo, na mesma listagem.
        $this->assertSame('315.000€', $houses['moradia']['formatted_price']);
        $this->assertSame('180 m²', $houses['moradia']['formatted_area']);
    }

    /** A mesma lista, vista pelo JSON dos favoritos. */
    public function test_the_favourites_payload_carries_no_zero_price(): void
    {
        $unpriced = $this->unpriced();
        $priced   = $this->house(['title' => 'Moradia em Faro', 'property_type' => 'moradia', 'price' => 315000, 'area' => 180]);

        $houses = collect($this->getJson("/favoritos?ids={$unpriced->id},{$priced->id}")
            ->assertOk()
            ->json('houses'))->keyBy('id');

        $this->assertNull($houses[$unpriced->id]['formatted_price']);
        $this->assertNull($houses[$unpriced->id]['formatted_area']);
        $this->assertSame('315.000€', $houses[$priced->id]['formatted_price']);
        $this->assertSame('180 m²', $houses[$priced->id]['formatted_area']);
    }
}
