<?php

namespace Tests\Feature;

use App\Models\RealEstateOfferChoiceRequest;
use App\Models\RealEstateProcess;
use App\Models\User;
use App\Notifications\RealEstateOfferChoiceRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * A página onde o PROPRIETÁRIO escolhe a proposta — LF-100244.
 *
 * O ecrã que a Margarida disse estar «por desenhar» (09/09, Q5), construído
 * sobre as páginas públicas que o módulo já tem. O que estes testes protegem:
 *
 *  1. **Ele escolhe entre o que lhe foi enviado**, e não entre uma consulta
 *     viva que muda debaixo dos pés de quem está a ler. Daí o snapshot.
 *  2. **E o que mudou desde então é dito**: uma proposta retirada aparece
 *     marcada e não se escolhe; as que chegaram depois são contadas.
 *  3. **A escolha dele não move o processo.** É o consultor que a regista.
 *  4. O registo de propostas é descarregável e não leva dados de mais.
 */
class RealEstateOfferChoiceTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake('private');
        Storage::fake('public');

        $this->consultant = $this->userWithRole('RealEstateAgent');
        $this->process = $this->makeAdvertisedProcess($this->consultant);
    }

    // --------------------------------------------------------------- envio

    public function test_the_consultant_sends_the_chosen_offers_and_the_request_carries_a_snapshot(): void
    {
        Notification::fake();

        $a = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana', 'amount' => 230000]);
        $b = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Bruno', 'amount' => 238000]);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.send-offer-choice', ['id' => $this->process->id]), [
                'offer_ids' => [$a->id, $b->id],
            ])
            ->assertSessionHasNoErrors();

        $request = RealEstateOfferChoiceRequest::activeFor($this->process->fresh());

        $this->assertNotNull($request);
        $this->assertSame(64, strlen($request->token));
        $this->assertNotNull($request->sent_at);
        $this->assertCount(2, $request->offers_snapshot);
        $this->assertEquals(240000, (float) $request->asking_price_snapshot);

        Notification::assertSentOnDemand(RealEstateOfferChoiceRequestNotification::class);
    }

    /** Sem email do proprietário não há link que chegue a lado nenhum. */
    public function test_sending_without_a_valid_owner_email_says_so_instead_of_failing_silently(): void
    {
        $this->process->forceFill(['owner_email' => 'sem email'])->save();
        $offer = $this->makeRegisteredOffer($this->process);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.send-offer-choice', ['id' => $this->process->id]), [
                'offer_ids' => [$offer->id],
            ])
            ->assertSessionHasErrors('owner_email');

        $this->assertDatabaseCount('real_estate_offer_choice_requests', 0);
    }

    /** Uma lista nova substitui a anterior: o link velho deixa de abrir. */
    public function test_a_new_list_supersedes_the_previous_one(): void
    {
        $first = $this->sendChoice([$this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana'])]);
        $second = $this->sendChoice([$this->makeRegisteredOffer($this->process, ['buyer_name' => 'Bruno'])]);

        $this->assertNotNull($first->fresh()->superseded_at);
        $this->assertSame(
            'expired',
            $this->get(route('public.real-estate-offer-choice.show', ['token' => $first->token]))
                ->viewData('page')['props']['state']
        );
        $this->assertSame(
            'pending',
            $this->get(route('public.real-estate-offer-choice.show', ['token' => $second->token]))
                ->viewData('page')['props']['state']
        );
    }

    // -------------------------------- o que a página mostra (e o que compara)

    public function test_the_owner_sees_the_list_that_was_sent_and_not_the_live_one(): void
    {
        $sent = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana', 'amount' => 230000]);
        $request = $this->sendChoice([$sent]);

        // Chega outra DEPOIS do envio.
        $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Bruno', 'amount' => 239000]);

        $props = $this->get(route('public.real-estate-offer-choice.show', ['token' => $request->token]))
            ->viewData('page')['props'];

        $this->assertCount(1, $props['offers']);
        $this->assertSame('Ana', $props['offers'][0]['buyer_name']);
        // Mas não se esconde que existem: escolher às cegas seria pior.
        $this->assertSame(1, $props['newOffersSinceSent']);
    }

    /**
     * O defeito que esta fatia não pode repetir: uma proposta retirada não
     * pode continuar a parecer escolhível só porque estava na lista enviada.
     */
    public function test_an_offer_withdrawn_after_the_list_was_sent_is_marked_and_cannot_be_chosen(): void
    {
        $offer = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana']);
        $request = $this->sendChoice([$offer]);

        $offer->update(['withdrawn_at' => now()]);

        $props = $this->get(route('public.real-estate-offer-choice.show', ['token' => $request->token]))
            ->viewData('page')['props'];

        $this->assertFalse($props['offers'][0]['selectable']);
        $this->assertStringContainsString('já não está disponível', $props['offers'][0]['unavailable_reason']);

        $this->post(route('public.real-estate-offer-choice.choose', ['token' => $request->token]), ['offer_id' => $offer->id])
            ->assertSessionHasErrors('offer_id');

        $this->assertNull($request->fresh()->chosen_at);
    }

    public function test_the_page_says_when_the_asking_price_moved_since_the_list_was_sent(): void
    {
        $request = $this->sendChoice([$this->makeRegisteredOffer($this->process)]);
        $this->process->house->update(['price' => 210000]);

        $props = $this->get(route('public.real-estate-offer-choice.show', ['token' => $request->token]))
            ->viewData('page')['props'];

        $this->assertEquals(240000, $props['askingPrice']);
        $this->assertEquals(210000, $props['askingPriceNow']);
    }

    /** «0 = sem preço» (regra da F4): a página do proprietário não diz «Preço pedido: 0,00 €». */
    public function test_a_house_without_a_price_sends_no_asking_price_to_the_owner(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $this->process->house->update(['price' => 0]);
        // Enviada já sem preço: o snapshot fica null, e um 0 antigo lê-se como null.
        $request = $this->sendChoice([$offer]);
        $this->assertNull($request->fresh()->asking_price_snapshot);
        $request->forceFill(['asking_price_snapshot' => 0])->save();

        $props = $this->get(route('public.real-estate-offer-choice.show', ['token' => $request->token]))
            ->viewData('page')['props'];

        $this->assertCount(1, $props['offers']);
        $this->assertNull($props['askingPrice']);
        $this->assertNull($props['askingPriceNow']);
    }

    /** O proprietário não precisa dos dados pessoais de quem não ganhou. */
    public function test_the_owner_page_never_carries_buyer_contacts_or_internal_notes(): void
    {
        $offer = $this->makeRegisteredOffer($this->process, [
            'buyer_email' => 'ana@example.test',
            'buyer_phone' => '919999999',
            'buyer_nif' => '999888777',
            'consultant_notes' => 'Nota interna que o proprietário não vê.',
        ]);
        $request = $this->sendChoice([$offer]);

        $encoded = json_encode($this->get(route('public.real-estate-offer-choice.show', ['token' => $request->token]))
            ->viewData('page')['props']);

        $this->assertStringNotContainsString('ana@example.test', $encoded);
        $this->assertStringNotContainsString('919999999', $encoded);
        $this->assertStringNotContainsString('999888777', $encoded);
        $this->assertStringNotContainsString('Nota interna', $encoded);
    }

    // ------------------------------------------------------------- a escolha

    public function test_the_owner_chooses_and_the_choice_is_recorded_with_proof(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $request = $this->sendChoice([$offer]);

        $this->post(route('public.real-estate-offer-choice.choose', ['token' => $request->token]), ['offer_id' => $offer->id])
            ->assertRedirect();

        $request = $request->fresh();
        $this->assertSame($offer->id, (int) $request->chosen_offer_id);
        $this->assertNotNull($request->chosen_at);
        $this->assertNotNull($request->chosen_ip);
        // A prova fica na base, não sai para o browser.
        $this->assertArrayNotHasKey('chosen_ip', $request->toArray());
    }

    /** A regra desta fatia, do lado do proprietário. */
    public function test_the_owner_choice_does_not_move_the_process_nor_accept_the_offer(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $request = $this->sendChoice([$offer]);
        $before = $this->process->only(['stage', 'pending_side']);

        $this->post(route('public.real-estate-offer-choice.choose', ['token' => $request->token]), ['offer_id' => $offer->id]);

        $this->assertSame($before, $this->process->fresh()->only(['stage', 'pending_side']));
        // Escolhida não é aceite: quem aceita é o consultor.
        $this->assertNull($offer->fresh()->accepted_at);
        $this->assertSame('registada', $offer->fresh()->status());
        $this->assertTrue($request->fresh()->awaitsAcknowledgement());
    }

    public function test_choosing_an_offer_that_was_not_in_the_list_is_refused(): void
    {
        $sent = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana']);
        $other = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Bruno']);
        $request = $this->sendChoice([$sent]);

        $this->post(route('public.real-estate-offer-choice.choose', ['token' => $request->token]), ['offer_id' => $other->id])
            ->assertSessionHasErrors('offer_id');
    }

    public function test_choosing_twice_is_refused(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $request = $this->sendChoice([$offer]);

        $this->post(route('public.real-estate-offer-choice.choose', ['token' => $request->token]), ['offer_id' => $offer->id]);
        $this->post(route('public.real-estate-offer-choice.choose', ['token' => $request->token]), ['offer_id' => $offer->id])
            ->assertNotFound();
    }

    public function test_accepting_the_chosen_offer_also_acknowledges_the_choice(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $request = $this->sendChoice([$offer]);
        $this->post(route('public.real-estate-offer-choice.choose', ['token' => $request->token]), ['offer_id' => $offer->id]);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.accept-offer', ['id' => $this->process->id, 'offerId' => $offer->id]))
            ->assertSessionHasNoErrors();

        $this->assertNotNull($offer->fresh()->accepted_at);
        $this->assertNotNull($request->fresh()->acknowledged_at);
    }

    public function test_the_consultant_can_acknowledge_without_accepting(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $request = $this->sendChoice([$offer]);
        $this->post(route('public.real-estate-offer-choice.choose', ['token' => $request->token]), ['offer_id' => $offer->id]);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.acknowledge-offer-choice', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();

        $this->assertNotNull($request->fresh()->acknowledged_at);
        $this->assertNull($offer->fresh()->accepted_at);
    }

    /** O detalhe avisa quando a lista do proprietário já está velha. */
    public function test_the_detail_warns_that_registered_offers_were_not_in_the_list(): void
    {
        $this->sendChoice([$this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana'])]);
        $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Bruno']);

        $choice = $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->viewData('page')['props']['process']['offers']['choice'];

        $this->assertSame(1, $choice['not_sent_count']);
    }

    // -------------------------------------------------- registo descarregável

    public function test_the_owner_downloads_the_register_and_it_shows_the_current_state(): void
    {
        $offer = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana Silva']);
        $request = $this->sendChoice([$offer]);

        $csv = $this->get(route('public.real-estate-offer-choice.register', ['token' => $request->token]))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('Ana Silva', $csv);
        $this->assertStringContainsString('Registada', $csv);
        // Nada de contactos no registo do proprietário.
        $this->assertStringNotContainsString('comprador@example.test', $csv);

        $offer->update(['withdrawn_at' => now()]);
        $csv = $this->get(route('public.real-estate-offer-choice.register', ['token' => $request->token]))->streamedContent();
        $this->assertStringContainsString('Retirada', $csv);
    }

    public function test_the_register_of_a_superseded_request_is_not_downloadable(): void
    {
        $request = $this->sendChoice([$this->makeRegisteredOffer($this->process)]);
        $request->update(['superseded_at' => now()]);

        $this->get(route('public.real-estate-offer-choice.register', ['token' => $request->token]))->assertNotFound();
    }

    // ------------------------------------------- H3: uma autoridade para «viva»

    /**
     * O proprietário escolhe, o consultor recusa essa proposta — e o processo
     * deixa de a tratar como o negócio.
     *
     * Antes, o `ownerChosenOffer()` devolvia-a sem olhar ao estado: o cartão do
     * CPCV mostrava-a como o negócio e o `saveCpcvClauses` fixava-a e
     * fotografava-a. É a assinatura de defeito que esta fatia nomeia — uma
     * afirmação verdadeira sobre um estado que já não existe — dentro da fatia
     * que a nomeia.
     */
    public function test_an_offer_rejected_after_the_owner_chose_it_stops_being_the_deal(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $request = $this->sendChoice([$offer]);
        $this->post(route('public.real-estate-offer-choice.choose', ['token' => $request->token]), ['offer_id' => $offer->id]);

        $this->assertSame($offer->id, $this->process->fresh()->dealOffer()?->id);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.reject-offer', ['id' => $this->process->id, 'offerId' => $offer->id]), [
                'reason' => 'Valor irrealista.',
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull($this->process->fresh()->dealOffer());
        $this->assertNull($this->process->fresh()->ownerChosenOffer());

        // E o ecrã do CPCV deixa de a apresentar como o negócio.
        $cpcv = $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->viewData('page')['props']['process']['cpcv'];

        $this->assertNull($cpcv['deal']);
    }

    /** O mesmo pelo outro ramo: uma proposta aceite e depois retirada. */
    public function test_an_accepted_offer_that_is_withdrawn_stops_being_the_deal(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.accept-offer', ['id' => $this->process->id, 'offerId' => $offer->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame($offer->id, $this->process->fresh()->dealOffer()?->id);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.withdraw-offer', ['id' => $this->process->id, 'offerId' => $offer->id]), [
                'reason' => 'Desistiu.',
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull($this->process->fresh()->dealOffer());
    }

    // ------------------------------- M2: o link do proprietário fecha com o processo

    /**
     * Fechado o processo, o link deixa de abrir e o CSV deixa de sair.
     *
     * Sem isto, quem alguma vez recebeu (ou a quem reencaminharam) aquele email
     * ficava com uma janela permanente para o nome e o valor de TODOS os
     * compradores, muito depois da escritura.
     */
    public function test_the_owner_link_closes_when_the_process_closes(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $request = $this->sendChoice([$offer]);

        $this->assertSame('pending', $this->choiceState($request->token));

        foreach (['Escriturado', 'Recusado', 'Não Qualificado', 'Expirado'] as $stage) {
            $this->process->forceFill(['stage' => $stage])->save();

            $props = $this->get(route('public.real-estate-offer-choice.show', ['token' => $request->token]))
                ->assertOk()
                ->viewData('page')['props'];

            $this->assertSame('closed', $props['state'], $stage);
            // Nada de dados: nem os dele, nem os dos compradores.
            $this->assertArrayNotHasKey('offers', $props);
            $this->assertArrayNotHasKey('ownerName', $props);

            $this->get(route('public.real-estate-offer-choice.register', ['token' => $request->token]))
                ->assertNotFound();
            $this->post(route('public.real-estate-offer-choice.choose', ['token' => $request->token]), ['offer_id' => $offer->id])
                ->assertNotFound();
        }
    }

    /** E volta a abrir se o processo for reaberto — não é uma porta que se tranca. */
    public function test_reopening_the_process_reopens_the_owner_link(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $request = $this->sendChoice([$offer]);

        $this->process->forceFill(['stage' => 'Escriturado'])->save();
        $this->assertSame('closed', $this->choiceState($request->token));

        $this->process->forceFill(['stage' => 'Propostas Recebidas'])->save();
        $this->assertSame('pending', $this->choiceState($request->token));
    }

    private function choiceState(string $token): string
    {
        return $this->get(route('public.real-estate-offer-choice.show', ['token' => $token]))
            ->viewData('page')['props']['state'];
    }

    /**
     * LF-1841 — an email that does not leave changes nothing for the owner.
     * Before, the new list superseded his link first, so with the email type
     * off his link expired and the choice he had already made stopped counting.
     */
    public function test_a_send_whose_email_does_not_leave_keeps_the_owners_list_and_choice(): void
    {
        Notification::fake();
        $a = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana']);
        $b = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Bruno']);
        $first = $this->sendChoice([$a, $b]);
        $first->forceFill(['chosen_at' => now(), 'chosen_offer_id' => $b->id])->save();
        $this->assertSame($first->id, $this->process->fresh()->activeOfferChoiceRequest()?->id, 'control: the first list is active');

        $type = \App\Models\EmailNotificationType::where('key', 'real_estate_offer_choice_request')->firstOrFail();
        \App\Models\EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => false]);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.send-offer-choice', ['id' => $this->process->id]), ['offer_ids' => [$a->id]])
            ->assertSessionHas('error', fn ($m) => str_starts_with($m, 'O email não saiu, por isso nada mudou para o proprietário'));

        $this->assertNull($first->fresh()->superseded_at, 'the owner link still opens');
        $active = $this->process->fresh()->activeOfferChoiceRequest();
        $this->assertSame($first->id, $active?->id);
        $this->assertSame($b->id, (int) $active->chosen_offer_id, 'his choice still counts');
        $this->assertNotSame('expired', $this->choiceState($first->token));
        $unsent = RealEstateOfferChoiceRequest::whereKeyNot($first->id)->sole();
        $this->assertNull($unsent->sent_at);
        $this->assertNotNull($unsent->superseded_at, 'the unsent one never becomes the active list');
        $this->assertSame('expired', $this->choiceState($unsent->token));
    }

    // -------------------------------------------------------------- helpers

    /** @param array<int, \App\Models\RealEstateOffer> $offers */
    private function sendChoice(array $offers): RealEstateOfferChoiceRequest
    {
        return RealEstateOfferChoiceRequest::dispatchForProcess(
            $this->process->fresh(),
            collect($offers),
            $this->consultant->id
        );
    }
}
