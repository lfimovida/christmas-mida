<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The WhatsApp channel belongs to the 1st titular (LF-152).
 *
 * Found by walking a two-holder process end to end: the 2nd titular was
 * offered the consent box on his signing page, ticked it, and then received
 * nothing — because of the eight client-facing templates only the RGPD request
 * and its reminder are addressed per titular, and both go out BEFORE any
 * consent exists. The document request is deliberately a single one covering
 * both holders, which the 2nd titular's own card says on screen.
 *
 * A consent with no purpose is not a harmless extra checkbox: it also told
 * everyone reading the process that this titular was reachable on WhatsApp.
 */
class WhatsAppSecondHolderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'services.whatsapp.token'           => 'test-token',
            'services.whatsapp.phone_number_id' => '111222333',
        ]);
        GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );

        // The detail page resolves the whole role tree, not just the three this
        // file acts as.
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.X']]], 200)]);
    }

    /** @return array{0: Proposal, 1: AccountHolder, 2: AccountHolder} */
    private function makeProcessWithTwoHolders(): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $user = User::factory()->create();
        $user->assignRole('Consultant');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $user->id,
            'stage'              => 'RGPD enviado',
            'priority'           => 'media',
        ]);
        $funding = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'requested_capital' => 150000.00,
            'financing_type'    => 'Nova Aquisição',
        ]);

        $make = function (string $name, string $phone, bool $first) use ($funding) {
            $h = new AccountHolder();
            $h->name = $name;
            $h->email = strtolower(str_replace(' ', '.', $name)) . '@test.local';
            $h->phone_number = $phone;
            $h->funding_proposal_id = $funding->id;
            $h->first_holder = $first;
            $h->save();

            return $h;
        };

        return [
            $proposal,
            $make('Titular A', '912 345 678', true),
            $make('Titular B', '913 456 789', false),
        ];
    }

    private function consentFor(Proposal $proposal, AccountHolder $holder): ProposalRgpdConsent
    {
        return ProposalRgpdConsent::create([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'token'             => bin2hex(random_bytes(16)),
            'client_name'       => $holder->name,
            'client_email'      => $holder->email,
            'client_phone'      => $holder->phone_number,
            'sent_at'           => now(),
        ]);
    }

    // ---- The rule itself, where every caller meets it --------------------

    /**
     * On the model, not in the three callers. The signing page, the
     * WhatsApp-only toggle on the confirmation page and the staff card all
     * record this consent; a rule written out three times comes back through
     * the fourth caller nobody remembered.
     */
    public function test_a_second_holder_cannot_hold_a_whatsapp_consent(): void
    {
        [, , $second] = $this->makeProcessWithTwoHolders();

        $second->recordWhatsAppOptIn(
            true,
            AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE,
            'Autorizo…',
            null,
            '203.0.113.7'
        );
        $second->save();

        $this->assertFalse((bool) $second->fresh()->whatsapp_opt_in);
        $this->assertNull($second->fresh()->whatsapp_opt_in_at, 'ficou prova de um consentimento que não existe');
        $this->assertNull($second->fresh()->whatsapp_opt_in_source);
    }

    public function test_the_first_holder_still_can(): void
    {
        [, $first] = $this->makeProcessWithTwoHolders();

        $first->recordWhatsAppOptIn(true, AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE, 'Autorizo…');
        $first->save();

        $this->assertTrue((bool) $first->fresh()->whatsapp_opt_in);
        $this->assertNotNull($first->fresh()->whatsapp_opt_in_at);
    }

    /** Withdrawal must keep working on a row that somehow holds one. */
    public function test_withdrawal_is_never_refused(): void
    {
        [, , $second] = $this->makeProcessWithTwoHolders();
        $second->forceFill(['whatsapp_opt_in' => true, 'whatsapp_opt_in_at' => now()])->save();

        $second->recordWhatsAppOptIn(false, AccountHolder::WHATSAPP_SOURCE_STAFF, 'retirado');
        $second->save();

        $this->assertFalse((bool) $second->fresh()->whatsapp_opt_in);
        $this->assertNull($second->fresh()->whatsapp_opt_in_at);
    }

    // ---- The signing page ------------------------------------------------

    public function test_the_signing_page_offers_the_box_only_to_the_first_holder(): void
    {
        [$proposal, $first, $second] = $this->makeProcessWithTwoHolders();

        $this->get(route('public.rgpd.show', ['token' => $this->consentFor($proposal, $first)->token]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('whatsappOptIn.offered', true));

        $this->get(route('public.rgpd.show', ['token' => $this->consentFor($proposal, $second)->token]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('whatsappOptIn.offered', false));
    }

    /**
     * The box is gone from his page, so a post that carries it anyway is either
     * a stale tab or somebody hand-rolling the request. Signing must still work
     * — refusing the signature over an ignored field would block the process —
     * but the consent must not be recorded.
     */
    public function test_signing_with_the_field_forced_does_not_record_a_consent(): void
    {
        [$proposal, , $second] = $this->makeProcessWithTwoHolders();
        $consent = $this->consentFor($proposal, $second);

        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), [
            'name'            => $second->name,
            'email'           => $second->email,
            'nif'             => '218765432',
            'phone'           => $second->phone_number,
            'terms_accepted'  => true,
            'whatsapp_opt_in' => true,
        ])->assertRedirect();

        $this->assertNotNull($consent->fresh()->signed_at, 'a assinatura tinha de passar à mesma');
        $this->assertFalse((bool) $second->fresh()->whatsapp_opt_in);
    }

    // ---- The conversation ------------------------------------------------

    private function inbound(Proposal $proposal, AccountHolder $holder, \DateTimeInterface $when): WhatsAppMessage
    {
        return WhatsAppMessage::create([
            'direction'         => 'inbound',
            'wa_message_id'     => 'wamid.' . uniqid(),
            'phone'             => \App\Support\PhoneNumber::toE164($holder->phone_number),
            'body'              => 'Olá.',
            'status'            => 'received',
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'created_at'        => $when,
            'updated_at'        => $when,
        ]);
    }

    /**
     * The bug this file's second half exists for: Meta's 24h window belongs to
     * a conversation, and ours is with the 1st titular. Reading only the newest
     * inbound row meant one message from the 2nd titular closed the reply box
     * on a conversation that was still open — for up to 24 hours.
     */
    public function test_a_message_from_the_second_holder_does_not_close_the_first_holders_window(): void
    {
        [$proposal, $first, $second] = $this->makeProcessWithTwoHolders();
        $first->forceFill(['whatsapp_opt_in' => true])->save();

        $this->inbound($proposal, $first, now()->subHours(2));
        $this->inbound($proposal, $second, now()->subMinutes(5));

        $this->assertSame('ok', WhatsAppService::replyStateFor($proposal->fresh())['state']);
    }

    /** And when only the 2nd titular ever wrote, the screen says exactly that. */
    public function test_only_the_second_holder_wrote_and_the_reason_says_so(): void
    {
        [$proposal, , $second] = $this->makeProcessWithTwoHolders();
        $this->inbound($proposal, $second, now()->subMinutes(5));

        $this->assertSame('second_holder_only', WhatsAppService::replyStateFor($proposal->fresh())['state']);
    }

    /** No inbound at all is still its own, different, answer. */
    public function test_nobody_wrote_is_not_the_same_state(): void
    {
        [$proposal] = $this->makeProcessWithTwoHolders();

        $this->assertSame('no_conversation', WhatsAppService::replyStateFor($proposal->fresh())['state']);
    }

    /**
     * The 2nd titular's note carries the process's STATE, not only the rule.
     *
     * "é a ele que o canal escreve" stops being true the moment the 1st
     * titular withdraws — and his own box, right above, is then visibly
     * unticked. The page would be contradicting itself, and the reading that
     * wins is the sentence: somebody is being messaged. Nobody is.
     */
    public function test_the_note_on_the_second_card_follows_the_first_holders_consent(): void
    {
        [$proposal, $first] = $this->makeProcessWithTwoHolders();

        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        // The note is rendered from the 1st titular's consent as the page
        // receives it, so that flag is what the assertion has to follow.
        $firstHolderFlag = function () use ($ceo, $proposal, $first) {
            $holders = $this->actingAs($ceo)
                ->get(route('process.detail', ['processId' => $proposal->id]))
                ->assertOk()
                ->viewData('page')['props']['proposal']['fundingProposal']['accountHolders'];

            $row = collect($holders)->firstWhere('id', $first->id);
            $this->assertNotNull($row, 'o 1.º titular não veio no payload');

            return (bool) ($row['whatsapp_opt_in'] ?? false);
        };

        // Without a consent on the 1st titular, the process uses no WhatsApp
        // at all — and the page has to have that fact to say so.
        $this->assertFalse($firstHolderFlag());

        $first->recordWhatsAppOptIn(true, AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE, 'Autorizo…');
        $first->save();

        $this->assertTrue($firstHolderFlag());
    }

    /**
     * "Cliente" is not an answer on a two-holder process: both can write to the
     * same number, and the team reads the thread to decide what to do next.
     */
    public function test_the_panel_says_which_titular_wrote(): void
    {
        [$proposal, $first, $second] = $this->makeProcessWithTwoHolders();
        $this->inbound($proposal, $first, now()->subHours(3));
        $this->inbound($proposal, $second, now()->subHours(1));

        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $response = $this->actingAs($ceo)
            ->get(route('process.detail', ['processId' => $proposal->id]))
            ->assertOk();

        $logs = $response->viewData('page')['props']['proposal']['whatsappLogs'];

        $this->assertSame('1.º titular', $logs[0]['holder_label']);
        $this->assertSame('Titular A', $logs[0]['holder_name']);
        $this->assertSame('2.º titular', $logs[1]['holder_label']);
        $this->assertSame('Titular B', $logs[1]['holder_name']);
    }
}
