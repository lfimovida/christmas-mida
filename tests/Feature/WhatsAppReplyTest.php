<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The staff free-text reply in a process's WhatsApp conversation (LF-152
 * Phase 2): allowed only inside Meta's 24h customer-service window (anchored
 * on the client's last inbound message) and gated by the same feature-flag /
 * RGPD-opt-in / credentials rules as the Phase-1 template sends.
 */
class WhatsAppReplyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.token'           => 'test-token',
            'services.whatsapp.phone_number_id' => '111222333',
        ]);

        // The channel ships OFF (2026_09_24_120000): a test that exercises a
        // send has to turn it on, exactly as an admin does.
        GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );

        foreach (['CEO', 'CreditManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        // A fresh wamid per call: the ledger's idempotency index is UNIQUE, so
        // a stub that always answered the same id would make any test with two
        // real sends fail on the constraint instead of on its own subject.
        $sent = 0;
        Http::fake([
            'graph.facebook.com/*' => function () use (&$sent) {
                $sent++;

                return Http::response([
                    'messages' => [['id' => 'wamid.REPLY' . $sent]],
                ], 200);
            },
        ]);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** @return array{0: Proposal, 1: AccountHolder} */
    private function makeProcessWithHolder(bool $optIn = true): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->makeUser('Consultant')->id,
            'stage'              => 'Em Análise',
            'priority'           => 'media',
        ]);

        $funding = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'requested_capital' => 150000.00,
            'financing_type'    => 'Nova Aquisição',
        ]);

        $holder = new AccountHolder();
        $holder->name = 'Titular de Teste';
        $holder->email = 'titular@test.local';
        $holder->phone_number = '912 345 678';
        $holder->whatsapp_opt_in = $optIn;
        $holder->funding_proposal_id = $funding->id;
        $holder->first_holder = true;
        $holder->save();

        return [$proposal, $holder];
    }

    private function addInbound(Proposal $proposal, AccountHolder $holder, \DateTimeInterface $when): WhatsAppMessage
    {
        return WhatsAppMessage::create([
            'direction'         => 'inbound',
            'wa_message_id'     => 'wamid.IN-' . uniqid(),
            'phone'             => '+351912345678',
            'body'              => 'Olá, tenho uma dúvida.',
            'status'            => 'received',
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'created_at'        => $when,
            'updated_at'        => $when,
        ]);
    }

    /**
     * Writing to the client is a process NOTE addressed to him with the WhatsApp
     * channel ticked (LF-152) — there is no separate reply endpoint any more.
     * The Inertia headers matter: that is the branch that flashes the warning,
     * which is what the page can actually show.
     */
    private function reply(User $actor, Proposal $proposal, string $message = 'Bom dia! Claro, diga.')
    {
        return $this->actingAs($actor)
            ->withHeaders([
                'X-Inertia'         => 'true',
                'X-Inertia-Version' => \Inertia\Inertia::getVersion(),
            ])
            ->post(route('process.add-note', ['id' => $proposal->id]), [
                'note'              => $message,
                'assigned_to'       => 'cliente',
                'delivery_channels' => ['whatsapp'],
            ]);
    }

    /**
     * A refusal is no longer an error: the NOTE is always saved — losing what
     * someone wrote because a Meta window closed would be the worse bug — and
     * the reason travels in the flash warning, which is where the composer
     * already reports an email that did not go out (LF-100230).
     */
    private function assertWhatsAppRefused($response): void
    {
        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('warning', fn ($w) => str_contains((string) $w, 'WhatsApp'));
    }

    public function test_reply_inside_the_24h_window_is_sent_and_logged(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());

        $response = $this->reply($this->makeUser('CreditManager'), $proposal);

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('whatsapp_messages', [
            'direction'         => 'outbound',
            'type_key'          => WhatsAppService::MANUAL_REPLY_TYPE,
            'phone'             => '+351912345678',
            'body'              => 'Bom dia! Claro, diga.',
            'status'            => 'sent',
            'wa_message_id'     => 'wamid.REPLY1',
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
        ]);
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/111222333/messages')
                && $request['type'] === 'text'
                && $request['text']['body'] === 'Bom dia! Claro, diga.'
                && $request['to'] === '+351912345678';
        });
    }

    public function test_reply_outside_the_24h_window_is_refused_with_a_template_hint(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHours(25));

        $response = $this->reply($this->makeUser('CreditManager'), $proposal);

        $this->assertWhatsAppRefused($response);
        $this->assertSame(0, WhatsAppMessage::where('direction', 'outbound')->count());
        // The note is the record of what the team wanted to say; it stays.
        $this->assertDatabaseHas('process_notes', ['proposal_id' => $proposal->id]);
        Http::assertNothingSent();
    }

    public function test_reply_without_any_inbound_message_is_refused(): void
    {
        [$proposal] = $this->makeProcessWithHolder();

        $response = $this->reply($this->makeUser('CreditManager'), $proposal);

        $this->assertWhatsAppRefused($response);
        Http::assertNothingSent();
    }

    public function test_reply_without_the_holders_rgpd_opt_in_is_refused(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder(optIn: false);
        $this->addInbound($proposal, $holder, now()->subHour());

        $response = $this->reply($this->makeUser('CreditManager'), $proposal);

        $this->assertWhatsAppRefused($response);
        $this->assertSame(0, WhatsAppMessage::where('direction', 'outbound')->count());
        Http::assertNothingSent();
    }

    public function test_reply_with_the_feature_flag_off_is_refused(): void
    {
        GeneralSetting::setValue('whatsapp_enabled', false);
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());

        $response = $this->reply($this->makeUser('CreditManager'), $proposal);

        $this->assertWhatsAppRefused($response);
        Http::assertNothingSent();
    }

    public function test_reply_without_meta_credentials_is_refused(): void
    {
        config(['services.whatsapp.token' => null]);
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());

        $response = $this->reply($this->makeUser('CreditManager'), $proposal);

        $this->assertWhatsAppRefused($response);
        Http::assertNothingSent();
    }

    // ---- M-3b: the reply is addressed to the holder, not to the sender ----

    /**
     * The number on the process record is the authority, always.
     *
     * The inbound row's own phone is where the message CAME FROM; that is not
     * the same question as where an answer should GO. Reading the destination
     * off the inbound row meant a reply about a real credit process — amounts,
     * documents, names — went back down whatever number wrote in.
     */
    public function test_the_reply_is_addressed_to_the_holders_number_on_file(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());

        // The stored contact is free text; the send must still be E.164.
        $holder->phone_number = '  912 345 678 ';
        $holder->save();

        $this->reply($this->makeUser('CreditManager'), $proposal)->assertSessionHasNoErrors();

        Http::assertSent(fn ($request) => $request['to'] === '+351912345678');
    }

    /**
     * The staff corrected the titular's phone after the client wrote in (or the
     * inbound was never the client at all). Replying is refused outright rather
     * than quietly redirected: Meta's 24h window belongs to the OLD number, so
     * there is no lawful free-text channel to the new one either — a template
     * send is the way back in.
     */
    public function test_a_reply_is_refused_when_the_inbound_number_is_no_longer_the_holders(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour()); // from +351912345678

        // Contact corrected on the process — a different handset entirely.
        $holder->phone_number = '963 111 222';
        $holder->save();

        $response = $this->reply($this->makeUser('CreditManager'), $proposal);

        $this->assertWhatsAppRefused($response);
        $this->assertSame(0, WhatsAppMessage::where('direction', 'outbound')->count());
        Http::assertNothingSent();
        $this->assertSame('phone_mismatch', WhatsAppService::replyStateFor($proposal->fresh())['state']);
    }

    /**
     * A titular whose phone we cannot normalise (a foreign number typed without
     * its country code, say) has no reachable WhatsApp address — the opt-in
     * gate must not be satisfiable by the number the message arrived from.
     */
    public function test_a_reply_is_refused_when_the_holders_phone_is_unusable(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());

        $holder->phone_number = '612345678'; // ES mobile, no country code
        $holder->save();

        $this->assertWhatsAppRefused($this->reply($this->makeUser('CreditManager'), $proposal));
        Http::assertNothingSent();
    }

    // ---- L-12: a double-clicked reply is one WhatsApp ---------------------

    /**
     * Sending is a real-world side effect on the client's phone, so the guard
     * belongs on the server rather than on the button's disabled state: the
     * same text, to the same process, inside the dedupe window is ONE send.
     */
    public function test_the_same_reply_posted_twice_is_sent_once(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());
        $actor = $this->makeUser('CreditManager');

        $this->reply($actor, $proposal, 'Enviado, obrigado!')->assertSessionHasNoErrors();
        $this->reply($actor, $proposal, 'Enviado, obrigado!')->assertSessionHasNoErrors();

        $this->assertSame(1, WhatsAppMessage::where('direction', 'outbound')->count());
        Http::assertSentCount(1);
    }

    /** A genuinely different message is never swallowed by the dedupe. */
    public function test_a_different_reply_still_goes_out(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());
        $actor = $this->makeUser('CreditManager');

        $this->reply($actor, $proposal, 'Primeira.')->assertSessionHasNoErrors();
        $this->reply($actor, $proposal, 'Segunda.')->assertSessionHasNoErrors();

        $this->assertSame(2, WhatsAppMessage::where('direction', 'outbound')->count());
    }

    public function test_a_role_without_process_access_cannot_reply(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());

        $outsider = User::factory()->create(); // no role at all

        // The 404 page renders through the app layout; skip the Vite manifest.
        $this->withoutVite();

        $this->actingAs($outsider)
            ->post(route('process.add-note', ['id' => $proposal->id]), [
                'note'              => 'x',
                'assigned_to'       => 'cliente',
                'delivery_channels' => ['whatsapp'],
            ])
            ->assertNotFound();
        Http::assertNothingSent();
    }

    // ---- LF-152: the channel lives in the notes composer ------------------

    /**
     * The WhatsApp copy follows the RECIPIENT, not the tick. A note can be
     * addressed to the internal counterpart and to the partner at the same
     * time, and neither of them has a WhatsApp channel — only the client does.
     * Without this the tick alone would message whoever the conversation
     * happened to belong to.
     */
    public function test_a_note_not_addressed_to_the_client_sends_nothing(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());

        $this->actingAs($this->makeUser('CreditManager'))
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => \Inertia\Inertia::getVersion()])
            ->post(route('process.add-note', ['id' => $proposal->id]), [
                'note'              => 'Nota interna, não é para o cliente.',
                'assigned_to'       => 'consultor',
                'delivery_channels' => ['whatsapp'],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, WhatsAppMessage::where('direction', 'outbound')->count());
        Http::assertNothingSent();
    }

    /** A note with no WhatsApp channel never messages the client, window or not. */
    public function test_a_note_without_the_whatsapp_channel_sends_nothing(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.add-note', ['id' => $proposal->id]), [
                'note'              => 'Só para registo.',
                'assigned_to'       => 'cliente',
                'delivery_channels' => [],
            ])
            ->assertSessionHasNoErrors();

        Http::assertNothingSent();
    }

    /**
     * The note text is what reaches the client, verbatim. The composer is shared
     * with internal observations, so anything that rewrote or decorated it here
     * would put words in the team's mouth.
     */
    public function test_the_client_receives_the_note_text_exactly(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());

        $text = "Falta o IRS de 2025.\nEnvie por aqui, se preferir.";
        $this->reply($this->makeUser('CreditManager'), $proposal, $text)
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('whatsapp_messages', [
            'direction' => 'outbound',
            'type_key'  => WhatsAppService::MANUAL_REPLY_TYPE,
            'body'      => $text,
        ]);
        $this->assertDatabaseHas('process_notes', ['proposal_id' => $proposal->id, 'note' => $text]);
    }

    /** An unknown channel is refused outright — the whitelist had no coverage. */
    public function test_an_unknown_delivery_channel_is_refused(): void
    {
        [$proposal] = $this->makeProcessWithHolder();

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.add-note', ['id' => $proposal->id]), [
                'note'              => 'x',
                'assigned_to'       => 'cliente',
                'delivery_channels' => ['pombo-correio'],
            ])
            ->assertSessionHasErrors('delivery_channels.0');

        $this->assertDatabaseMissing('process_notes', ['proposal_id' => $proposal->id]);
    }
}
