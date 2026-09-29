<?php

namespace Tests\Feature;

use App\Models\RealEstateOffer;
use App\Models\RealEstateOfferLink;
use App\Models\RealEstateProcess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Notifications\RealEstateOfferReceivedNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * O link público por onde o COMPRADOR envia uma proposta — LF-100244.
 *
 * A via principal das duas (Margarida, 09/09, Q5) e a porta mais aberta da
 * fatia: escrita anónima, num link feito para circular com o anúncio. O que
 * estes testes protegem:
 *
 *  1. **O que entra por aqui NÃO move nada.** Entra como «recebida».
 *  2. **A página não expõe o processo.** Nem proprietário, nem número, nem
 *     nada que não esteja já público em /imobiliario.
 *  3. **A porta fecha**: link revogado, ou imóvel fora do mercado, e a página
 *     deixa de aceitar propostas — sem revelar o que estava por trás.
 */
class RealEstateOfferPublicLinkTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    private User $consultant;

    private RealEstateProcess $process;

    private RealEstateOfferLink $link;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake('private');
        Storage::fake('public');

        $this->consultant = $this->userWithRole('RealEstateAgent');
        $this->process = $this->makeAdvertisedProcess($this->consultant);
        $this->link = RealEstateOfferLink::create([
            'real_estate_process_id' => $this->process->id,
            'created_by' => $this->consultant->id,
        ]);
    }

    public function test_the_consultant_opens_and_revokes_the_public_link(): void
    {
        $process = $this->makeAdvertisedProcess($this->userWithRole('RealEstateAgent'));

        $this->actingAs($process->assignee)
            ->post(route('real-estate.process.create-offer-link', ['id' => $process->id]))
            ->assertSessionHasNoErrors();

        $link = RealEstateOfferLink::activeFor($process->fresh());
        $this->assertNotNull($link);
        $this->assertSame(64, strlen($link->token));

        $this->actingAs($process->assignee)
            ->delete(route('real-estate.process.revoke-offer-link', ['id' => $process->id, 'linkId' => $link->id]))
            ->assertSessionHasNoErrors();

        $this->assertNull(RealEstateOfferLink::activeFor($process->fresh()));
    }

    public function test_an_anonymous_buyer_opens_the_page_and_sees_only_public_facts(): void
    {
        $props = $this->get(route('public.real-estate-offer.show', ['token' => $this->link->token]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame('open', $props['state']);
        $this->assertEquals(240000, $props['property']['asking_price']);

        // Nada do processo sai por aqui.
        $encoded = json_encode($props);
        $this->assertStringNotContainsString($this->process->owner_name, $encoded);
        $this->assertStringNotContainsString($this->process->owner_email, $encoded);
        $this->assertStringNotContainsString((string) $this->process->number, $encoded);
    }

    /**
     * «0 = sem preço» (regra da F4): o site mostra «Sob consulta» para uma casa
     * com preço 0, e a página da proposta dizia «Preço pedido: 0,00 €». Agora
     * o preço sai null (a página esconde a linha) e o snapshot da proposta
     * também — não se guarda um «era 0» contra o qual comparar depois.
     */
    public function test_a_house_without_a_price_sends_no_asking_price_to_the_buyer(): void
    {
        $url = route('public.real-estate-offer.show', ['token' => $this->link->token]);

        // Controlo: com preço, o valor chega.
        $this->assertEquals(240000, $this->get($url)->viewData('page')['props']['property']['asking_price']);

        $this->process->house->update(['price' => 0]);

        $property = $this->get($url)->viewData('page')['props']['property'];
        $this->assertSame('Vila Real', $property['city'], 'a ficha continua a sair');
        $this->assertArrayHasKey('asking_price', $property);
        $this->assertNull($property['asking_price']);

        $this->post(route('public.real-estate-offer.store', ['token' => $this->link->token]), [
            'buyer_name' => 'Ana Compradora',
            'buyer_email' => 'ana@example.test',
            'amount' => 228000,
            'wants_our_credit' => true,
        ])->assertRedirect();

        $this->assertNull(RealEstateOffer::firstOrFail()->asking_price_snapshot);
    }

    /** A regra desta fatia, no seu ponto mais exposto. */
    public function test_an_offer_sent_by_the_public_link_arrives_received_and_not_registered(): void
    {
        $this->post(route('public.real-estate-offer.store', ['token' => $this->link->token]), [
            'buyer_name' => 'Ana Compradora',
            'buyer_email' => 'ana@example.test',
            'amount' => 228000,
            'wants_our_credit' => true,
        ])->assertRedirect();

        $offer = RealEstateOffer::firstOrFail();

        $this->assertSame(RealEstateOffer::SOURCE_PUBLIC_LINK, $offer->source);
        $this->assertNull($offer->registered_at);
        $this->assertSame('recebida', $offer->status());
        $this->assertSame($this->link->id, (int) $offer->real_estate_offer_link_id);
        // Prova: data, hora e endereço.
        $this->assertNotNull($offer->received_at);
        $this->assertNotNull($offer->received_ip);
    }

    /** E o processo não se mexe, em nenhuma direção. */
    public function test_an_offer_from_outside_never_moves_the_process(): void
    {
        $before = $this->process->only(['stage', 'pending_side', 'priority']);

        $this->post(route('public.real-estate-offer.store', ['token' => $this->link->token]), [
            'buyer_name' => 'Ana', 'buyer_phone' => '911222333', 'amount' => 228000, 'wants_our_credit' => false,
        ])->assertRedirect();

        $this->assertSame($before, $this->process->fresh()->only(['stage', 'pending_side', 'priority']));
        $this->assertDatabaseCount('real_estate_process_stage_histories', 0);
    }

    /** A prova de auditoria fica na base de dados e não sai para o browser. */
    public function test_the_proof_never_reaches_the_screen(): void
    {
        $offer = $this->process->offers()->create([
            'source' => RealEstateOffer::SOURCE_PUBLIC_LINK,
            'buyer_name' => 'Ana', 'amount' => 1000,
            'received_at' => now(), 'received_ip' => '203.0.113.9', 'received_user_agent' => 'curl/8',
        ]);

        $this->assertArrayNotHasKey('received_ip', $offer->fresh()->toArray());
        $this->assertArrayNotHasKey('received_user_agent', $offer->fresh()->toArray());
    }

    public function test_the_consultant_is_told_about_the_offer(): void
    {
        Notification::fake();

        $this->post(route('public.real-estate-offer.store', ['token' => $this->link->token]), [
            'buyer_name' => 'Ana', 'buyer_email' => 'ana@example.test', 'amount' => 228000, 'wants_our_credit' => true,
        ])->assertRedirect();

        Notification::assertSentTo($this->consultant, RealEstateOfferReceivedNotification::class);
    }

    /** LF-100387 — the bell entry names the process and points at it, so a click can open it. */
    public function test_the_bell_entry_names_the_process_and_points_at_it(): void
    {
        $this->post(route('public.real-estate-offer.store', ['token' => $this->link->token]), [
            'buyer_name' => 'Ana', 'buyer_email' => 'ana@example.test', 'amount' => 228000, 'wants_our_credit' => true,
        ])->assertRedirect();

        $entry = $this->consultant->notifications()->latest()->first();
        $this->assertNotNull($entry, 'the consultant got no bell entry');
        $this->assertSame('real_estate_offer_received', $entry->data['type']);
        $this->assertSame('Imobiliário: proposta de compra recebida — Processo ' . $this->process->number, $entry->data['title']);
        $this->assertSame($this->process->id, (int) $entry->data['related_model_id']);
        $this->assertSame('Ana', $entry->data['data']['buyer_name']);
        $this->assertSame('228 000,00 €', $entry->data['data']['amount_formatted']);
    }

    /** O email tem de existir como tipo em Admin → Definições de Email. */
    public function test_the_offer_email_goes_through_the_settings_page(): void
    {
        $this->assertDatabaseHas('email_notification_types', ['key' => 'real_estate_offer_received']);
        $this->assertTrue(class_exists(RealEstateOfferReceivedNotification::class));
    }

    public function test_a_buyer_must_leave_at_least_one_contact(): void
    {
        $this->post(route('public.real-estate-offer.store', ['token' => $this->link->token]), [
            'buyer_name' => 'Ana', 'amount' => 1000, 'wants_our_credit' => true,
        ])->assertSessionHasErrors(['buyer_email', 'buyer_phone']);

        $this->assertDatabaseCount('real_estate_offers', 0);
    }

    public function test_the_credit_question_is_mandatory(): void
    {
        $this->post(route('public.real-estate-offer.store', ['token' => $this->link->token]), [
            'buyer_name' => 'Ana', 'buyer_email' => 'ana@example.test', 'amount' => 1000,
        ])->assertSessionHasErrors('wants_our_credit');
    }

    // ------------------------------------------------------- a porta fecha

    public function test_a_revoked_link_stops_accepting_offers_and_shows_nothing(): void
    {
        $this->link->update(['revoked_at' => now()]);

        $props = $this->get(route('public.real-estate-offer.show', ['token' => $this->link->token]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame('closed', $props['state']);
        $this->assertNull($props['property']);

        $this->post(route('public.real-estate-offer.store', ['token' => $this->link->token]), [
            'buyer_name' => 'Ana', 'buyer_email' => 'ana@example.test', 'amount' => 1000, 'wants_our_credit' => true,
        ])->assertNotFound();
    }

    /**
     * A publicação é derivada da etapa, e esta página segue a MESMA regra:
     * quando o imóvel sai do mercado (reservado, vendido, cancelado), o link
     * de propostas fecha-se sozinho. Sem flag nova e sem sincronização.
     */
    public function test_the_link_closes_by_itself_when_the_property_leaves_the_market(): void
    {
        foreach (['CPCV', 'Processo em Análise de Crédito', 'Escriturado', 'Recusado'] as $stage) {
            $this->process->forceFill(['stage' => $stage])->save();

            $this->assertSame(
                'closed',
                $this->get(route('public.real-estate-offer.show', ['token' => $this->link->token]))
                    ->viewData('page')['props']['state'],
                "O link devia estar fechado em «{$stage}»."
            );

            $this->post(route('public.real-estate-offer.store', ['token' => $this->link->token]), [
                'buyer_name' => 'Ana', 'buyer_email' => 'ana@example.test', 'amount' => 1000, 'wants_our_credit' => true,
            ])->assertNotFound();
        }

        $this->assertDatabaseCount('real_estate_offers', 0);
    }

    public function test_receiving_offers_keeps_the_link_open(): void
    {
        $this->process->forceFill(['stage' => 'Propostas Recebidas'])->save();

        $this->assertSame(
            'open',
            $this->get(route('public.real-estate-offer.show', ['token' => $this->link->token]))
                ->viewData('page')['props']['state']
        );
    }

    /**
     * A etapa é uma só decisão com três consequências, e elas não podem
     * divergir: o imóvel sai do site, as fotografias deixam de ser servidas a
     * quem não tem o processo, e o link de propostas fecha. Tudo derivado da
     * MESMA função (House::isPubliclyAdvertised), sem flag nenhuma.
     */
    public function test_moving_to_cpcv_unpublishes_the_property_its_photos_and_the_offer_link_together(): void
    {
        $manager = $this->userWithRole('RealEstateManager');
        $image = \App\Models\HouseImage::storeFor(
            $this->process->house,
            \Illuminate\Http\UploadedFile::fake()->image('casa.jpg'),
            0
        );

        $this->assertTrue($this->process->house->fresh()->isPubliclyAdvertised());
        $this->get(route('house-images.show', ['id' => $image->id]))->assertOk();
        $this->assertSame('open', $this->offerPageState());

        $this->actingAs($manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $this->process->id]), ['stage' => 'CPCV'])
            ->assertSessionHasNoErrors();

        $this->asAnonymous();

        $this->assertFalse($this->process->house->fresh()->isPubliclyAdvertised());
        $this->get('/imobiliario/' . $this->process->house_id)->assertNotFound();
        $this->get(route('house-images.show', ['id' => $image->id]))->assertNotFound();
        $this->assertSame('closed', $this->offerPageState());
    }

    private function offerPageState(): string
    {
        return $this->get(route('public.real-estate-offer.show', ['token' => $this->link->token]))
            ->viewData('page')['props']['state'];
    }

    /**
     * Volta a ser um visitante anónimo — sem isto o pedido seguinte ia ainda
     * com a sessão do gestor (a armadilha que a F4 documentou).
     */
    private function asAnonymous(): void
    {
        $this->app['auth']->guard()->logout();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    public function test_an_unknown_token_is_a_404(): void
    {
        $this->get(route('public.real-estate-offer.show', ['token' => str_repeat('x', 64)]))->assertNotFound();
    }

    /** A porta mais aberta da fatia tem de ter um teto próprio. */
    public function test_the_public_submission_route_is_rate_limited(): void
    {
        $route = collect(app('router')->getRoutes())
            ->first(fn ($r) => $r->getName() === 'public.real-estate-offer.store');

        $this->assertContains('throttle:public-real-estate-offer', $route->gatherMiddleware());
    }
}
