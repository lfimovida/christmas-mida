<?php

namespace Tests\Feature;

use App\Models\RealEstateOfferChoiceRequest;
use App\Models\RealEstateProcess;
use App\Models\RealEstateProcessStageHistory;
use App\Models\User;
use App\Services\RealEstateStageAutoAdvance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * The automatism past «Marketing do Imóvel» — LF-100385 (Ricardo, 28/09/2026).
 *
 * Two events of the F5 now move the stage on their own:
 *
 *  - offers sent to the owner: «Anúncio do Imóvel» → «Propostas Recebidas».
 *    Not the first registered offer: that stage puts the ball on the owner's
 *    side and his reminders must not start before he has the offers;
 *  - credit opened with us: «CPCV» → «Processo em Análise de Crédito». Only
 *    from «CPCV»: an earlier credit waits for the manual move to «CPCV», so the
 *    automatism never skips the CPCV nor takes the property off the site.
 *
 * Everything in between stays manual, and the card says so at every stage.
 */
class RealEstateStageAutoAdvanceF5Test extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        $this->pinBusinessSectorIds();
        $this->seed(\Database\Seeders\ProposalStatusSeeder::class);
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');

        $this->consultant = $this->userWithRole('RealEstateAgent');
        $this->process = $this->makeAdvertisedProcess($this->consultant);
    }

    // ------------------------------------------ Anúncio → Propostas Recebidas

    public function test_a_registered_offer_alone_does_not_move_the_process(): void
    {
        $this->makeRegisteredOffer($this->process);

        $this->assertSame([], RealEstateStageAutoAdvance::evaluate($this->process->fresh()));
        $this->assertSame('Anúncio do Imóvel', $this->process->fresh()->stage);
    }

    public function test_sending_offers_to_the_owner_moves_it_to_propostas_recebidas(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);

        $this->sendToOwner([$offer->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Propostas enviadas ao proprietário (1). O processo avançou para «Propostas Recebidas».');

        $process = $this->process->fresh();
        $this->assertSame('Propostas Recebidas', $process->stage);
        // Still on the market: the listing and the offer link stay open.
        $this->assertTrue($process->advertises());
        // The ball is now the owner's, which is what his reminders read.
        $this->assertSame('Proprietário', $process->effectivePendingSide());

        $row = RealEstateProcessStageHistory::where('real_estate_process_id', $process->id)->latest('id')->first();
        $this->assertSame('Anúncio do Imóvel', $row->from_stage);
        $this->assertSame('Propostas Recebidas', $row->to_stage);
        $this->assertSame(RealEstateStageAutoAdvance::TRIGGER_AUTO, $row->trigger_type);
        $this->assertNull($row->user_id);
    }

    public function test_a_request_whose_email_did_not_leave_does_not_count(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        RealEstateOfferChoiceRequest::create([
            'real_estate_process_id' => $this->process->id,
            'consultant_id' => $this->consultant->id,
            'offers_snapshot' => [['id' => $offer->id]],
            'sent_at' => null,
        ]);

        $this->assertFalse($this->process->fresh()->offersSentToOwner());
        $this->assertSame([], RealEstateStageAutoAdvance::evaluate($this->process->fresh()));
    }

    public function test_propostas_recebidas_never_moves_on_its_own(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $this->sendToOwner([$offer->id]);
        $this->openCredit($offer);

        // An accepted offer and a credit handed off, and still no CPCV by itself.
        $this->assertSame([], RealEstateStageAutoAdvance::evaluate($this->process->fresh()));
        $this->assertSame('Propostas Recebidas', $this->process->fresh()->stage);
    }

    public function test_with_the_automatism_off_sending_does_not_move_it(): void
    {
        $this->process->forceFill(['auto_advance_enabled' => false])->save();
        $offer = $this->makeRegisteredOffer($this->process);

        $this->sendToOwner([$offer->id])->assertSessionHas('success', 'Propostas enviadas ao proprietário (1).');
        $this->assertSame('Anúncio do Imóvel', $this->process->fresh()->stage);
    }

    // --------------------------------- CPCV → Processo em Análise de Crédito

    public function test_opening_the_credit_in_cpcv_moves_it_to_credit_analysis(): void
    {
        $offer = $this->acceptedOffer();
        $this->process->forceFill(['stage' => 'CPCV'])->save();

        $this->openCredit($offer)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_ends_with($m, 'O processo avançou para «Processo em Análise de Crédito».'));

        $this->assertSame('Processo em Análise de Crédito', $this->process->fresh()->stage);
        $this->assertSame(
            RealEstateStageAutoAdvance::TRIGGER_AUTO,
            RealEstateProcessStageHistory::where('real_estate_process_id', $this->process->id)->latest('id')->value('trigger_type')
        );
    }

    public function test_a_credit_opened_before_cpcv_waits_for_the_manual_move_to_cpcv(): void
    {
        $offer = $this->acceptedOffer();

        // Opened in «Anúncio»: never skips the CPCV, the property stays listed.
        $this->openCredit($offer)->assertSessionHasNoErrors();
        $this->assertSame('Anúncio do Imóvel', $this->process->fresh()->stage);
        $this->assertTrue($this->process->fresh()->advertises());

        // The consultant moves to «CPCV»; the credit already there carries it on.
        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-stage', ['id' => $this->process->id]), ['stage' => 'CPCV'])
            ->assertSessionHasNoErrors()
            ->assertJson(['auto_advanced_to' => 'Processo em Análise de Crédito']);

        $this->assertSame('Processo em Análise de Crédito', $this->process->fresh()->stage);
    }

    public function test_credit_handled_elsewhere_stays_manual(): void
    {
        $this->acceptedOffer();
        $this->process->forceFill(['stage' => 'CPCV', 'credit_mode' => RealEstateProcess::CREDIT_MODE_EXTERNAL])->save();

        $this->assertFalse($this->process->fresh()->creditHandedOffInternally());
        $this->assertSame([], RealEstateStageAutoAdvance::evaluate($this->process->fresh()));
        $this->assertSame('CPCV', $this->process->fresh()->stage);
    }

    public function test_credit_analysis_is_where_the_automatism_ends(): void
    {
        $offer = $this->acceptedOffer();
        $this->process->forceFill(['stage' => 'CPCV'])->save();
        $this->openCredit($offer);

        $this->assertSame([], RealEstateStageAutoAdvance::evaluate($this->process->fresh()));
        $this->assertSame('Processo em Análise de Crédito', $this->process->fresh()->stage);
    }

    public function test_moving_back_by_hand_still_switches_the_automatism_off(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $this->sendToOwner([$offer->id]);
        $this->assertSame('Propostas Recebidas', $this->process->fresh()->stage);

        $manager = $this->userWithRole('RealEstateManager');
        $this->actingAs($manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $this->process->id]), ['stage' => 'Anúncio do Imóvel'])
            ->assertSessionHasNoErrors();

        $process = $this->process->fresh();
        $this->assertSame('Anúncio do Imóvel', $process->stage);
        $this->assertFalse((bool) $process->auto_advance_enabled);
        $this->assertSame([], RealEstateStageAutoAdvance::evaluate($process));
    }

    public function test_offers_sent_before_a_move_back_to_anuncio_do_not_push_it_forward_again(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $this->sendToOwner([$offer->id]);
        $this->assertSame('Propostas Recebidas', $this->process->fresh()->stage);

        // The owner turned them all down; back to «Anúncio» to collect new ones.
        $this->travel(5)->minutes();
        $manager = $this->userWithRole('RealEstateManager');
        $this->actingAs($manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $this->process->id]), ['stage' => 'Anúncio do Imóvel'])
            ->assertSessionHasNoErrors();

        // Switching the automatism back on must not replay the old sending.
        $this->travel(5)->minutes();
        $this->actingAs($manager)
            ->patch(route('real-estate.process.update-auto-advance', ['id' => $this->process->id]), ['auto_advance_enabled' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame('Anúncio do Imóvel', $this->process->fresh()->stage);
        $this->assertFalse($this->process->fresh()->offersSentToOwner());

        // A new sending does.
        $this->travel(5)->minutes();
        $this->sendToOwner([$offer->id])->assertSessionHasNoErrors();
        $this->assertSame('Propostas Recebidas', $this->process->fresh()->stage);
    }

    public function test_moving_forward_into_anuncio_does_not_count_offers_sent_in_an_earlier_round(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $this->sendToOwner([$offer->id]);
        $this->assertSame('Propostas Recebidas', $this->process->fresh()->stage);

        // Back to «Marketing» to redo the listing, then forward into «Anúncio»
        // again: the earlier round of offers must not skip the new one.
        $manager = $this->userWithRole('RealEstateManager');
        $this->travel(5)->minutes();
        $this->actingAs($manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $this->process->id]), ['stage' => 'Marketing do Imóvel'])
            ->assertSessionHasNoErrors();
        $this->travel(5)->minutes();
        $this->actingAs($manager)
            ->patch(route('real-estate.process.update-auto-advance', ['id' => $this->process->id]), ['auto_advance_enabled' => true])
            ->assertSessionHasNoErrors();
        $this->travel(5)->minutes();
        $this->actingAs($manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $this->process->id]), ['stage' => 'Anúncio do Imóvel'])
            ->assertSessionHasNoErrors();

        $process = $this->process->fresh();
        $this->assertSame('Anúncio do Imóvel', $process->stage);
        $this->assertTrue((bool) $process->auto_advance_enabled);
        $this->assertFalse($process->offersSentToOwner());
    }

    // ---------------------------------------------------- what the card says

    public function test_the_card_says_what_is_automatic_and_what_is_manual_at_every_stage(): void
    {
        $say = function (string $stage, array $attrs = []) {
            // Fresh each time: routes move the stage in the DB behind this model.
            $this->process->fresh()->forceFill(['stage' => $stage] + $attrs)->save();

            return RealEstateStageAutoAdvance::pendingReason($this->process->fresh());
        };

        $this->assertSame('Passar a «Anúncio do Imóvel» é contigo, quando o anúncio estiver pronto. Depois disso, enviar as propostas ao proprietário leva o processo sozinho para «Propostas Recebidas».', $say('Marketing do Imóvel'));
        $this->assertSame('Assim que enviares propostas ao proprietário («Enviar a proprietário»), o processo avança sozinho para «Propostas Recebidas».', $say('Anúncio do Imóvel'));
        $this->assertSame('Passar a «CPCV» é contigo, quando o CPCV avançar. Depois disso, abrir o processo de crédito connosco leva o processo sozinho para «Processo em Análise de Crédito».', $say('Propostas Recebidas'));
        $this->assertSame('Assim que abrires o processo de crédito connosco («Abrir processo de crédito»), o processo avança sozinho para «Processo em Análise de Crédito». Com o crédito tratado fora, és tu que mudas a etapa.', $say('CPCV'));
        $this->assertSame('O avanço automático termina aqui: passar a «Escriturado» é contigo.', $say('Processo em Análise de Crédito'));

        // A credit already open is announced before the move to «CPCV».
        $offer = $this->acceptedOffer();
        $this->openCredit($offer);
        $this->assertSame('Passar a «CPCV» é contigo, quando o CPCV avançar. Como o processo de crédito já está aberto connosco, a seguir avança sozinho para «Processo em Análise de Crédito».', $say('Propostas Recebidas'));

        // Already met but still there (e.g. it happened with the automatism
        // off): the card says what to do, not that it will move by itself.
        $this->assertSame('O processo de crédito já está aberto connosco — muda a etapa para «Processo em Análise de Crédito».', $say('CPCV'));
        $this->process->fresh()->forceFill(['stage' => 'Anúncio do Imóvel', 'auto_advance_enabled' => false])->save();
        $this->sendToOwner([$offer->id]);
        $this->process->fresh()->forceFill(['auto_advance_enabled' => true])->save();
        $this->assertSame('Anúncio do Imóvel', $this->process->fresh()->stage);
        $this->assertSame('As propostas já foram enviadas ao proprietário — muda a etapa para «Propostas Recebidas».', RealEstateStageAutoAdvance::pendingReason($this->process->fresh()));

        // Switched off, the card has no reason to give.
        $this->assertNull($say('CPCV', ['auto_advance_enabled' => false]));
    }

    public function test_the_offers_card_knows_while_the_property_is_still_listed(): void
    {
        $this->acceptedOffer();

        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page->where('process.offers.still_advertised', true));

        $this->process->forceFill(['stage' => 'CPCV'])->save();

        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page->where('process.offers.still_advertised', false));
    }

    public function test_the_detail_knows_when_cpcv_will_carry_on_to_credit_analysis(): void
    {
        $offer = $this->acceptedOffer();
        $prop = fn () => $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]));

        $prop()->assertInertia(fn ($page) => $page->where('process.auto_advance.credit_handed_off', false));

        $this->openCredit($offer)->assertSessionHasNoErrors();

        $prop()->assertInertia(fn ($page) => $page->where('process.auto_advance.credit_handed_off', true));
    }

    // ------------------------------------------------------------- helpers

    private function sendToOwner(array $offerIds)
    {
        return $this->actingAs($this->consultant)
            ->post(route('real-estate.process.send-offer-choice', ['id' => $this->process->id]), ['offer_ids' => $offerIds]);
    }

    private function openCredit(\App\Models\RealEstateOffer $offer)
    {
        if ($offer->accepted_at === null) {
            $offer->update(['accepted_at' => now(), 'accepted_by' => $this->consultant->id]);
        }

        return $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]));
    }

    private function acceptedOffer(): \App\Models\RealEstateOffer
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $offer->update(['accepted_at' => now(), 'accepted_by' => $this->consultant->id]);

        return $offer->fresh();
    }

    /** Same reason as RealEstateCreditLinkTest: the credit handoff looks sectors up by id. */
    private function pinBusinessSectorIds(): void
    {
        \App\Models\BusinessSector::query()->delete();

        foreach ([
            1 => ['name' => 'Seguros', 'slug' => 'insurances'],
            2 => ['name' => 'Financiamentos', 'slug' => 'fundings'],
            3 => ['name' => 'Imobiliário', 'slug' => 'real-estate'],
        ] as $id => $row) {
            \App\Models\BusinessSector::create($row + ['id' => $id]);
        }
    }
}
