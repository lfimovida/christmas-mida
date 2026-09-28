<?php

namespace Tests\Feature;

use App\Models\RealEstateOffer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * Propostas de compra do lado de dentro — LF-100244 (ecrã 53 do XD).
 *
 * O que estes testes protegem:
 *
 *  1. **«Recebida» não é «registada».** É a regra que mais pesa nesta fatia e
 *     tem testes nos dois sentidos: uma proposta por registar não vai ao
 *     proprietário, não se aceita e não conta para o registo descarregável.
 *  2. **O estado é derivado das datas**, não de uma coluna que se possa
 *     contradizer.
 *  3. **A diferença face ao preço pedido é calculada ao vivo**, e quando o
 *     preço mudou desde que a proposta entrou, isso é dito — em vez de se
 *     mostrar uma percentagem sobre um preço que o comprador nunca viu.
 */
class RealEstateOfferTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    private User $consultant;

    private \App\Models\RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake('private');
        Storage::fake('public');

        $this->consultant = $this->userWithRole('RealEstateAgent');
        $this->process = $this->makeAdvertisedProcess($this->consultant);
    }

    // ------------------------------------------------------- entrada manual

    public function test_the_consultant_registers_an_offer_by_hand_and_it_is_registered_from_the_start(): void
    {
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.store-offer', ['id' => $this->process->id]), [
                'buyer_name' => 'João Comprador',
                'buyer_email' => 'joao@example.test',
                'amount' => 225000,
                'wants_our_credit' => true,
            ])
            ->assertSessionHasNoErrors();

        $offer = $this->process->offers()->first();

        $this->assertSame(RealEstateOffer::SOURCE_CONSULTANT, $offer->source);
        // Quem a escreveu foi o consultor: nasce registada.
        $this->assertNotNull($offer->registered_at);
        $this->assertSame($this->consultant->id, (int) $offer->registered_by);
        $this->assertSame('registada', $offer->status());
        // E guarda o preço pedido do momento, para a comparação futura.
        $this->assertEquals(240000, (float) $offer->asking_price_snapshot);
    }

    public function test_an_offer_needs_a_buyer_name_and_a_positive_amount(): void
    {
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.store-offer', ['id' => $this->process->id]), [
                'buyer_name' => '', 'amount' => 0,
            ])
            ->assertSessionHasErrors(['buyer_name', 'amount']);
    }

    // ---------------------------------------- «recebida» não é «registada»

    public function test_a_received_offer_is_not_a_registered_offer(): void
    {
        $offer = $this->receivedOffer();

        $this->assertSame('recebida', $offer->status());
        $this->assertTrue($offer->awaitsRegistration());
        $this->assertFalse($offer->isLive());
        // E não aparece na lista das que contam.
        $this->assertCount(0, $this->process->liveOffers());
    }

    public function test_a_received_offer_cannot_be_sent_to_the_owner(): void
    {
        $offer = $this->receivedOffer();

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.send-offer-choice', ['id' => $this->process->id]), [
                'offer_ids' => [$offer->id],
            ])
            ->assertSessionHasErrors('offer_ids');

        $this->assertDatabaseCount('real_estate_offer_choice_requests', 0);
    }

    public function test_a_received_offer_cannot_be_accepted(): void
    {
        $offer = $this->receivedOffer();

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.accept-offer', ['id' => $this->process->id, 'offerId' => $offer->id]))
            ->assertSessionHasErrors('offers');

        $this->assertNull($offer->fresh()->accepted_at);
    }

    public function test_registering_is_what_turns_a_received_offer_into_one_that_counts(): void
    {
        $offer = $this->receivedOffer();

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.register-offer', ['id' => $this->process->id, 'offerId' => $offer->id]), [
                'consultant_notes' => 'Falei com ele ao telefone.',
            ])
            ->assertSessionHasNoErrors();

        $offer = $offer->fresh();
        $this->assertSame('registada', $offer->status());
        $this->assertSame($this->consultant->id, (int) $offer->registered_by);
        $this->assertSame('Falei com ele ao telefone.', $offer->consultant_notes);
        $this->assertCount(1, $this->process->liveOffers());
    }

    public function test_registering_saves_the_buyer_nif_given_in_the_registration(): void
    {
        $offer = $this->receivedOffer();

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.register-offer', ['id' => $this->process->id, 'offerId' => $offer->id]), [
                'buyer_nif' => '123456789',
                'buyer_nif_foreign' => false,
            ])
            ->assertSessionHasNoErrors();

        $offer = $offer->fresh();
        $this->assertSame('registada', $offer->status());
        $this->assertSame('123456789', $offer->buyer_nif);
    }

    public function test_a_buyer_nif_that_is_not_nine_digits_is_refused_and_the_offer_stays_received(): void
    {
        $offer = $this->receivedOffer();

        foreach (['12345678', '1234567890', '12345678A'] as $nif) {
            $this->actingAs($this->consultant)
                ->post(route('real-estate.process.register-offer', ['id' => $this->process->id, 'offerId' => $offer->id]), [
                    'buyer_nif' => $nif,
                ])
                ->assertSessionHasErrors(['buyer_nif' => 'O NIF deve ter exatamente 9 dígitos.']);
        }

        $offer = $offer->fresh();
        $this->assertSame('recebida', $offer->status());
        $this->assertNull($offer->buyer_nif);
    }

    public function test_a_foreign_buyer_nif_takes_letters_and_digits_from_5_to_20(): void
    {
        $offer = $this->receivedOffer();

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.register-offer', ['id' => $this->process->id, 'offerId' => $offer->id]), [
                'buyer_nif' => 'AB12',
                'buyer_nif_foreign' => true,
            ])
            ->assertSessionHasErrors(['buyer_nif' => 'O NIF estrangeiro deve ter entre 5 e 20 letras ou números.']);
        $this->assertSame('recebida', $offer->fresh()->status());

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.register-offer', ['id' => $this->process->id, 'offerId' => $offer->id]), [
                'buyer_nif' => 'ES12345678Z',
                'buyer_nif_foreign' => true,
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame('ES12345678Z', $offer->fresh()->buyer_nif);
    }

    public function test_registering_without_sending_a_nif_keeps_the_one_the_buyer_gave(): void
    {
        $offer = $this->receivedOffer(['buyer_nif' => '987654321', 'consultant_notes' => 'Ligar à tarde.']);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.register-offer', ['id' => $this->process->id, 'offerId' => $offer->id]))
            ->assertSessionHasNoErrors();

        $offer = $offer->fresh();
        $this->assertSame('987654321', $offer->buyer_nif);
        $this->assertSame('Ligar à tarde.', $offer->consultant_notes);
    }

    public function test_clearing_the_nif_and_notes_shown_in_the_registration_clears_them(): void
    {
        // The dialog opens with the stored values; emptying a field is a
        // decision, not «leave it as it was».
        $offer = $this->receivedOffer(['buyer_nif' => '987654321', 'consultant_notes' => 'Nota errada.']);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.register-offer', ['id' => $this->process->id, 'offerId' => $offer->id]), [
                'buyer_nif' => '',
                'consultant_notes' => '',
            ])
            ->assertSessionHasNoErrors();

        $offer = $offer->fresh();
        $this->assertSame('registada', $offer->status());
        $this->assertNull($offer->buyer_nif);
        $this->assertNull($offer->consultant_notes);
    }

    public function test_registering_twice_is_refused(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.register-offer', ['id' => $this->process->id, 'offerId' => $offer->id]))
            ->assertSessionHasErrors('offers');
    }

    // ------------------------------------------------------ estado derivado

    public function test_the_status_is_derived_from_the_dates_in_a_deliberate_order(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $this->assertSame('registada', $offer->status());

        $offer->update(['accepted_at' => now(), 'accepted_by' => $this->consultant->id]);
        $this->assertSame('aceite', $offer->fresh()->status());

        // Retirada ganha a aceite: nunca se mostra «Aceite» sobre uma proposta
        // que o comprador retirou.
        $offer->update(['withdrawn_at' => now()]);
        $this->assertSame('retirada', $offer->fresh()->status());
    }

    public function test_a_closed_offer_is_not_editable(): void
    {
        $offer = $this->makeRegisteredOffer($this->process, ['rejected_at' => now()]);

        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-offer', ['id' => $this->process->id, 'offerId' => $offer->id]), [
                'buyer_name' => 'Outro', 'amount' => 1,
            ])
            ->assertSessionHasErrors('offers');
    }

    public function test_rejecting_an_offer_demands_a_reason_that_stays_on_the_record(): void
    {
        $offer = $this->receivedOffer();

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.reject-offer', ['id' => $this->process->id, 'offerId' => $offer->id]), [])
            ->assertSessionHasErrors('reason');

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.reject-offer', ['id' => $this->process->id, 'offerId' => $offer->id]), [
                'reason' => 'Valor irrealista, sem contacto verificável.',
            ])
            ->assertSessionHasNoErrors();

        $offer = $offer->fresh();
        $this->assertSame('recusada', $offer->status());
        $this->assertSame('Valor irrealista, sem contacto verificável.', $offer->rejection_reason);
    }

    public function test_accepting_one_offer_unaccepts_the_previous_one(): void
    {
        $first = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Primeiro']);
        $second = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Segundo', 'amount' => 235000]);

        foreach ([$first, $second] as $offer) {
            $this->actingAs($this->consultant)
                ->post(route('real-estate.process.accept-offer', ['id' => $this->process->id, 'offerId' => $offer->id]))
                ->assertSessionHasNoErrors();
        }

        $this->assertNull($first->fresh()->accepted_at);
        $this->assertNotNull($second->fresh()->accepted_at);
    }

    // --------------------------------------- diferença face ao preço pedido

    public function test_the_difference_is_computed_live_against_the_current_asking_price(): void
    {
        $this->makeRegisteredOffer($this->process, ['amount' => 216000]);

        $payload = $this->offersPayload();
        $item = $payload['items'][0];

        // 216 000 contra 240 000 = −24 000 (−10 %).
        $this->assertEquals(-24000, $item['difference']['amount']);
        $this->assertEquals(-10.0, $item['difference']['pct']);

        // O preço muda; a diferença muda com ele, sem ninguém reescrever nada.
        $this->process->house->update(['price' => 200000]);
        $item = $this->offersPayload()['items'][0];
        $this->assertEquals(16000, $item['difference']['amount']);
    }

    /**
     * O defeito da família da F3 aplicado aqui: uma diferença calculada contra
     * um preço que mudou é uma frase verdadeira sobre um estado que já não
     * existe. O snapshot não é a resposta — a resposta é **comparar e dizer**.
     */
    public function test_the_screen_says_when_the_asking_price_moved_since_the_offer_arrived(): void
    {
        $this->makeRegisteredOffer($this->process, ['amount' => 230000]);

        $this->assertNull($this->offersPayload()['items'][0]['asking_price_change']);

        $this->process->house->update(['price' => 215000]);
        $change = $this->offersPayload()['items'][0]['asking_price_change'];

        $this->assertEquals(240000, $change['before']);
        $this->assertEquals(215000, $change['after']);
    }

    /**
     * `houses.price` é NOT NULL, por isso o caso sem preço é o processo **sem
     * imóvel** — e aí não se inventa uma diferença de zero: não há nada contra
     * que a calcular, e dizê-lo é mais honesto do que escrever «0 %».
     */
    public function test_without_an_asking_price_there_is_no_difference_invented(): void
    {
        $this->process->forceFill(['house_id' => null])->save();
        $this->makeRegisteredOffer($this->process->fresh());

        $payload = $this->offersPayload();
        $this->assertNull($payload['asking_price']);
        $this->assertNull($payload['items'][0]['difference']);
        $this->assertNull($payload['items'][0]['difference_formatted']);
    }

    /**
     * O caso real sem preço: a casa existe com preço 0 (a F4 guarda assim a
     * ausência). O cartão do consultor dizia «Preço pedido: 0,00 €» e, se o
     * preço aparecesse depois, «O preço pedido era 0,00 €». Controlo com um
     * preço de 4 dígitos para o agrupamento do number_format (1 500,00 €).
     */
    public function test_a_house_priced_at_zero_has_no_asking_price_on_the_consultant_card(): void
    {
        $this->process->house->update(['price' => 1500]);
        $payload = $this->offersPayload();
        $this->assertEquals(1500, $payload['asking_price']);
        $this->assertSame('1 500,00 €', $payload['asking_price_formatted']);

        $this->process->house->update(['price' => 0]);
        // A proposta entra com o snapshot que a fixture tira da casa: 0.
        $this->makeRegisteredOffer($this->process->fresh());

        $payload = $this->offersPayload();
        $this->assertCount(1, $payload['items']);
        $this->assertNull($payload['asking_price']);
        $this->assertNull($payload['asking_price_formatted']);
        $this->assertNull($payload['items'][0]['difference']);

        // Aparece um preço: de «sem preço» não se diz «era 0,00 €».
        $this->process->house->update(['price' => 250000]);
        $payload = $this->offersPayload();
        $this->assertSame('250 000,00 €', $payload['asking_price_formatted']);
        $this->assertNull($payload['items'][0]['asking_price_change']);
    }

    // ------------------------------------------------ registo descarregável

    public function test_the_register_lists_registered_offers_and_never_the_ones_still_awaiting(): void
    {
        $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Registada Silva']);
        $this->receivedOffer(['buyer_name' => 'Por Registar Costa']);

        $response = $this->actingAs($this->consultant)
            ->get(route('real-estate.process.offer-register', ['id' => $this->process->id]));

        $response->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('Registada Silva', $csv);
        $this->assertStringNotContainsString('Por Registar Costa', $csv);
    }

    /**
     * O nome do comprador entra por um formulário público e anónimo e sai num
     * CSV que a L&F abre no Excel — o par exacto da injeção de fórmulas.
     */
    public function test_the_register_neutralises_csv_formula_injection(): void
    {
        $this->makeRegisteredOffer($this->process, ['buyer_name' => '=cmd|\' /C calc\'!A1']);

        $csv = $this->actingAs($this->consultant)
            ->get(route('real-estate.process.offer-register', ['id' => $this->process->id]))
            ->streamedContent();

        $this->assertStringContainsString("'=cmd", $csv);
    }

    /** A negative difference is a number the spreadsheet can add up, not text with a plica. */
    public function test_the_register_keeps_a_negative_difference_a_number(): void
    {
        $asking = (float) $this->process->resolvedHouse()->price;
        $this->makeRegisteredOffer($this->process, ['amount' => $asking - 5000]);

        $csv = $this->actingAs($this->consultant)
            ->get(route('real-estate.process.offer-register', ['id' => $this->process->id]))
            ->streamedContent();

        $this->assertStringContainsString(';-5000,00;', $csv);
        $this->assertStringNotContainsString("'-5000,00", $csv);
    }

    // ------------------------------------------------------------ permissões

    public function test_a_consultant_from_another_structure_cannot_touch_the_offers(): void
    {
        $other = $this->userWithRole('Consultant');
        $offer = $this->makeRegisteredOffer($this->process);

        // 404 e não 403: o processo não é dele, e o scope de visibilidade
        // apanha-o antes da permissão.
        $this->actingAs($other)
            ->post(route('real-estate.process.accept-offer', ['id' => $this->process->id, 'offerId' => $offer->id]))
            ->assertNotFound();
    }

    public function test_the_operations_director_sees_the_offers_but_cannot_change_them(): void
    {
        $director = $this->userWithRole('OperationsDirector');
        $offer = $this->makeRegisteredOffer($this->process);

        $this->actingAs($director)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertOk();

        $this->actingAs($director)
            ->post(route('real-estate.process.accept-offer', ['id' => $this->process->id, 'offerId' => $offer->id]))
            ->assertForbidden();

        $this->assertNull($offer->fresh()->accepted_at);
    }

    public function test_offers_are_locked_behind_the_f2_gate(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant); // sem RGPD nem contrato

        $this->actingAs($consultant)
            ->post(route('real-estate.process.store-offer', ['id' => $process->id]), [
                'buyer_name' => 'João', 'amount' => 1000,
            ])
            ->assertSessionHasErrors('offers');

        // In «Novo» the true sentence is the stage one: the RGPD alone does
        // not open offers, so «abrem depois disso» would mislead.
        $this->assertStringContainsString('«Anúncio do Imóvel»', session('errors')->first('offers'));
    }

    /**
     * Gate cleared is not enough: offers open with the listing. Before
     * «Anúncio do Imóvel» every offer write is refused, and the card gets the
     * sentence instead of buttons (Ricardo, 28/09/2026 — dev rehearsal).
     */
    public function test_offers_stay_closed_until_the_property_is_advertised(): void
    {
        $received = $this->receivedOffer();
        $registered = $this->makeRegisteredOffer($this->process);

        foreach (['Angariação do Imóvel', 'Requisição de Documentos do Imóvel', 'Marketing do Imóvel'] as $stage) {
            $this->process->forceFill(['stage' => $stage])->save();
            $as = $this->actingAs($this->consultant);

            $as->post(route('real-estate.process.store-offer', ['id' => $this->process->id]), ['buyer_name' => 'João', 'amount' => 1000])
                ->assertSessionHasErrors('offers');
            $as->post(route('real-estate.process.create-offer-link', ['id' => $this->process->id]))
                ->assertSessionHasErrors('offers');
            $as->post(route('real-estate.process.register-offer', ['id' => $this->process->id, 'offerId' => $received->id]))
                ->assertSessionHasErrors('offers');
            $as->post(route('real-estate.process.accept-offer', ['id' => $this->process->id, 'offerId' => $registered->id]))
                ->assertSessionHasErrors('offers');
            $as->post(route('real-estate.process.send-offer-choice', ['id' => $this->process->id]), ['offer_ids' => [$registered->id]])
                ->assertSessionHasErrors('offers');

            $this->assertStringContainsString('«Anúncio do Imóvel»', (string) $this->offersPayload()['locked_reason'], $stage);
        }

        $this->assertSame(2, $this->process->offers()->count());
        $this->assertSame(0, $this->process->offerLinks()->count());
        $this->assertNull($received->fresh()->registered_at);
        $this->assertNull($registered->fresh()->accepted_at);

        // Positive control: the same process once advertised takes offers.
        $this->process->forceFill(['stage' => 'Anúncio do Imóvel'])->save();
        $this->assertNull($this->offersPayload()['locked_reason']);
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.store-offer', ['id' => $this->process->id]), ['buyer_name' => 'João', 'amount' => 1000])
            ->assertSessionHasNoErrors();
        $this->assertSame(3, $this->process->offers()->count());
    }

    // ------------------------------------------------------------- helpers

    private function receivedOffer(array $attrs = []): RealEstateOffer
    {
        return $this->process->offers()->create($attrs + [
            'source' => RealEstateOffer::SOURCE_PUBLIC_LINK,
            'buyer_name' => 'Comprador Anónimo',
            'buyer_email' => 'anon@example.test',
            'amount' => 220000,
            'asking_price_snapshot' => 240000,
            'wants_our_credit' => false,
            'received_at' => now(),
        ])->fresh();
    }

    private function offersPayload(): array
    {
        return $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->viewData('page')['props']['process']['offers'];
    }
}
