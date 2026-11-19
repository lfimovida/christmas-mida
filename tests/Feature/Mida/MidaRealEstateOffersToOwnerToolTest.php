<?php

namespace Tests\Feature\Mida;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\MidaConversation;
use App\Models\RealEstateOfferChoiceRequest;
use App\Models\RealEstateProcess;
use App\Models\User;
use App\Notifications\RealEstateOfferChoiceRequestNotification;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaToolRegistry;
use App\Services\Mida\MidaWriteGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * LF-1840 (LF-1825, imobiliário) — send_real_estate_offers_to_owner: «Enviar
 * ao proprietário» no separador Propostas. A Mida nunca escolhe as propostas;
 * as regras do ecrã (canEdit 'offers', bloqueio, email, só propostas em vigor)
 * e o tipo de email ativo vêm antes da pré-visualização; a escrita é a ação real.
 */
class MidaRealEstateOffersToOwnerToolTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake('private');
        Storage::fake('public');
        Notification::fake();
        $this->consultant = $this->userWithRole('RealEstateAgent');
        $this->process = $this->makeAdvertisedProcess($this->consultant);
    }

    /** @return array{0: bool, 1: array} */
    private function tool(User $user, array $args): array
    {
        $this->actingAs($user);
        $result = app(MidaToolRegistry::class)->execute('send_real_estate_offers_to_owner', $args + ['process' => (string) ($this->process->number ?? $this->process->id)], $user);

        return [$result['ok'], json_decode($result['content'], true) ?? []];
    }

    private function offered(User $user): bool
    {
        $names = array_map(fn ($d) => $d['function']['name'] ?? $d['name'] ?? null, app(MidaToolRegistry::class)->definitionsForUser($user));

        return in_array('send_real_estate_offers_to_owner', $names, true);
    }

    public function test_offered_only_to_whoever_opens_the_real_estate_processes(): void
    {
        $this->assertTrue($this->offered($this->consultant));
        $this->assertTrue($this->offered($this->userWithRole('RealEstateManager')));
        $this->assertFalse($this->offered($this->userWithRole('CreditManager')));
        $this->assertTrue(app(MidaToolRegistry::class)->isWriteTool('send_real_estate_offers_to_owner'));
    }

    public function test_without_ids_mida_lists_the_live_offers_and_asks_even_when_there_is_one(): void
    {
        $live = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana', 'amount' => 230000]);
        $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Rui', 'withdrawn_at' => now()]);

        [$ok, $data] = $this->tool($this->consultant, ['dry_run' => true]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('choose_offers', $data['status']);
        $this->assertSame([$live->id], array_column($data['offers'], 'id'), 'only the live one');
        $this->assertDatabaseCount('real_estate_offer_choice_requests', 0);

        [$ok, $data] = $this->tool($this->consultant, ['dry_run' => false]);
        $this->assertFalse($ok);
        $this->assertStringStartsWith('Para enviar, indique os ids', $data['error'] ?? '');
        Notification::assertNothingSent();
    }

    public function test_preview_sends_nothing_then_the_write_sends_like_the_screen_and_advances_the_stage(): void
    {
        $a = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana', 'amount' => 230000]);
        $b = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Bruno', 'amount' => 238000]);

        [$ok, $data] = $this->tool($this->consultant, ['offer_ids' => [$a->id, $b->id], 'dry_run' => true]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('maria.proprietaria@example.test', $data['preview']['email']);
        $this->assertStringContainsString('#'.$a->id.' Ana', $data['preview']['propostas']);
        $this->assertStringContainsString('238 000,00 €', $data['preview']['propostas']);
        $this->assertArrayNotHasKey('substitui', $data['preview']);
        $this->assertDatabaseCount('real_estate_offer_choice_requests', 0);
        Notification::assertNothingSent();

        [$ok, $data] = $this->tool($this->consultant, ['offer_ids' => [$a->id, $b->id], 'dry_run' => false]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertStringStartsWith('Propostas enviadas ao proprietário (2).', $data['message'] ?? '');
        $request = RealEstateOfferChoiceRequest::activeFor($this->process->fresh());
        $this->assertNotNull($request->sent_at);
        $this->assertCount(2, $request->offers_snapshot);
        Notification::assertSentOnDemand(RealEstateOfferChoiceRequestNotification::class);
        $this->assertSame('Propostas Recebidas', $this->process->fresh()->stage);
    }

    public function test_the_preview_says_what_a_new_list_supersedes_including_a_choice_already_made(): void
    {
        $a = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana']);
        $this->tool($this->consultant, ['offer_ids' => [$a->id], 'dry_run' => false]);
        $first = RealEstateOfferChoiceRequest::sole();
        $first->forceFill(['chosen_at' => now(), 'chosen_offer_id' => $a->id])->save();
        $b = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Bruno']);

        [$ok, $data] = $this->tool($this->consultant, ['offer_ids' => [$a->id, $b->id], 'dry_run' => true]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertStringContainsString('o link antigo deixa de abrir', $data['preview']['substitui']);
        $this->assertStringContainsString('a escolha que o proprietário já fez deixa de valer', $data['preview']['substitui']);
        $this->assertNull($first->fresh()->superseded_at, 'the preview supersedes nothing');
    }

    public function test_an_offer_that_is_not_live_or_not_of_this_process_is_refused(): void
    {
        $live = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana']);
        $withdrawn = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Rui', 'withdrawn_at' => now()]);
        $other = $this->makeRegisteredOffer($this->makeAdvertisedProcess($this->consultant, ['owner_email' => 'outro@example.test']));

        foreach ([[$live->id, $withdrawn->id], [$live->id, $other->id]] as $ids) {
            [$ok, $data] = $this->tool($this->consultant, ['offer_ids' => $ids, 'dry_run' => true]);
            $this->assertFalse($ok);
            $this->assertStringStartsWith('Só se enviam propostas registadas e em vigor deste processo.', $data['error'] ?? '');
        }
        Notification::assertNothingSent();
    }

    public function test_a_process_the_person_does_not_see_is_not_found_and_not_named(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);

        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($this->userWithRole('RealEstateAgent'), ['offer_ids' => [$offer->id], 'dry_run' => $dry]);
            $this->assertFalse($ok);
            $this->assertSame('Processo de Imobiliário não encontrado ou sem acesso.', $data['error'] ?? null);
        }
        Notification::assertNothingSent();
    }

    public function test_a_role_that_sees_but_may_not_manage_offers_is_refused_like_the_screen(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $director = $this->userWithRole('FinancialDirector');

        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($director, ['offer_ids' => [$offer->id], 'dry_run' => $dry]);
            $this->assertFalse($ok);
            $this->assertSame('Não tem permissão para gerir propostas de compra neste processo de Imobiliário.', $data['error'] ?? null);
        }
        $this->actingAs($director)->post(route('real-estate.process.send-offer-choice', ['id' => $this->process->id]), ['offer_ids' => [$offer->id]])->assertForbidden();
        Notification::assertNothingSent();
    }

    public function test_locked_offers_are_refused_with_the_screens_reason(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $this->process->forceFill(['stage' => 'Novo'])->save();
        $reason = $this->process->fresh()->offersBlockReason();
        $this->assertNotNull($reason, 'precondition: offers are locked before the advert');

        [$ok, $data] = $this->tool($this->consultant, ['offer_ids' => [$offer->id], 'dry_run' => true]);

        $this->assertFalse($ok);
        $this->assertSame($reason, $data['error'] ?? null);
    }

    public function test_without_a_valid_owner_email_the_screens_sentence_refuses_before_the_preview(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $this->process->forceFill(['owner_email' => 'sem email'])->save();

        [$ok, $data] = $this->tool($this->consultant, ['offer_ids' => [$offer->id], 'dry_run' => true]);

        $this->assertFalse($ok);
        $this->assertStringStartsWith('O proprietário não tem um email válido', $data['error'] ?? '');
    }

    public function test_with_the_email_type_off_nothing_is_previewed_and_the_previous_list_stays(): void
    {
        $a = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana']);
        $this->tool($this->consultant, ['offer_ids' => [$a->id], 'dry_run' => false]);
        $first = RealEstateOfferChoiceRequest::sole();
        $type = EmailNotificationType::where('key', 'real_estate_offer_choice_request')->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => false]);

        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($this->consultant, ['offer_ids' => [$a->id], 'dry_run' => $dry]);
            $this->assertFalse($ok);
            $this->assertSame('O email das propostas ao proprietário está desligado em Definições de Email; nada foi enviado.', $data['error'] ?? null);
        }
        $this->assertNull($first->fresh()->superseded_at, 'the list the owner has still opens');
        $this->assertSame(1, RealEstateOfferChoiceRequest::count());
    }

    /**
     * Flashes left by the user's previous request (an «error» and a «success»)
     * are still in the session: the send clears them first, so only its own
     * «error» fails it, else the gate rolls back a list whose email already left.
     */
    public function test_a_stale_session_error_does_not_turn_a_successful_send_into_a_failure(): void
    {
        $a = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana']);
        $this->actingAs($this->consultant);
        session()->put(['error' => 'Erro de um pedido anterior.', 'success' => 'Sucesso de um pedido anterior.']);

        [$ok, $data] = $this->tool($this->consultant, ['offer_ids' => [$a->id], 'dry_run' => false]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertStringStartsWith('Propostas enviadas ao proprietário (1).', $data['message'] ?? '');
        $this->assertNotNull(RealEstateOfferChoiceRequest::sole()->sent_at);
        Notification::assertSentOnDemand(RealEstateOfferChoiceRequestNotification::class);
    }

    /**
     * Like send_real_estate_rgpd (#1454): the email the person saw is in the
     * preview, so the gate's replay at «confirmo» refuses when owner_email
     * changed since, and nothing is sent.
     */
    public function test_an_owner_email_changed_after_the_preview_is_not_sent_on_confirm(): void
    {
        $a = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Ana']);
        $args = ['process' => (string) ($this->process->number ?? $this->process->id), 'offer_ids' => [$a->id]];
        config(['services.mida.enabled' => true]);
        $provider = (new MidaFakeProvider)
            ->willCallTool('send_real_estate_offers_to_owner', $args + ['dry_run' => true])
            ->willAnswer('PREVIEW')
            ->willCallTool('send_real_estate_offers_to_owner', $args + ['dry_run' => false], 'call_2')
            ->willAnswer('AFTER_CONFIRM');
        $this->app->instance(MidaProvider::class, $provider);
        $this->actingAs($this->consultant);
        $chat = MidaConversation::create(['user_id' => $this->consultant->id, 'title' => 'Propostas']);
        app(MidaChatService::class)->send($chat, $this->consultant, 'Envia as propostas ao proprietário.');
        $reference = (string) DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference');
        $this->assertNotSame('', $reference, 'a preview was issued');

        $this->process->forceFill(['owner_email' => 'outra.pessoa@example.test'])->save();
        app(MidaChatService::class)->send($chat->fresh(), $this->consultant, 'confirmo '.$reference);

        $this->assertSame(0, RealEstateOfferChoiceRequest::count());
        Notification::assertNothingSent();
        $messages = $provider->requests[3]['messages'] ?? [];
        $last = end($messages);
        $this->assertSame('tool', $last['role'] ?? null);
        $this->assertSame(MidaWriteGate::SOURCE_CHANGED, json_decode($last['content'], true)['error'] ?? null);
    }
}
