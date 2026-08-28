<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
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
            'services.whatsapp.enabled'         => true,
            'services.whatsapp.token'           => 'test-token',
            'services.whatsapp.phone_number_id' => '111222333',
        ]);

        foreach (['CEO', 'CreditManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid.REPLY1']],
            ], 200),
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

    private function reply(User $actor, Proposal $proposal, string $message = 'Bom dia! Claro, diga.')
    {
        return $this->actingAs($actor)->post(
            route('process.whatsapp.reply', ['proposalId' => $proposal->id]),
            ['message' => $message]
        );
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

        $response->assertSessionHasErrors('whatsapp_reply');
        $this->assertSame(0, WhatsAppMessage::where('direction', 'outbound')->count());
        Http::assertNothingSent();
    }

    public function test_reply_without_any_inbound_message_is_refused(): void
    {
        [$proposal] = $this->makeProcessWithHolder();

        $response = $this->reply($this->makeUser('CreditManager'), $proposal);

        $response->assertSessionHasErrors('whatsapp_reply');
        Http::assertNothingSent();
    }

    public function test_reply_without_the_holders_rgpd_opt_in_is_refused(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder(optIn: false);
        $this->addInbound($proposal, $holder, now()->subHour());

        $response = $this->reply($this->makeUser('CreditManager'), $proposal);

        $response->assertSessionHasErrors('whatsapp_reply');
        $this->assertSame(0, WhatsAppMessage::where('direction', 'outbound')->count());
        Http::assertNothingSent();
    }

    public function test_reply_with_the_feature_flag_off_is_refused(): void
    {
        config(['services.whatsapp.enabled' => false]);
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());

        $response = $this->reply($this->makeUser('CreditManager'), $proposal);

        $response->assertSessionHasErrors('whatsapp_reply');
        Http::assertNothingSent();
    }

    public function test_reply_without_meta_credentials_is_refused(): void
    {
        config(['services.whatsapp.token' => null]);
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());

        $response = $this->reply($this->makeUser('CreditManager'), $proposal);

        $response->assertSessionHasErrors('whatsapp_reply');
        Http::assertNothingSent();
    }

    public function test_a_role_without_process_access_cannot_reply(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->addInbound($proposal, $holder, now()->subHour());

        $outsider = User::factory()->create(); // no role at all

        // The 404 page renders through the app layout; skip the Vite manifest.
        $this->withoutVite();

        $this->actingAs($outsider)
            ->post(route('process.whatsapp.reply', ['proposalId' => $proposal->id]), ['message' => 'x'])
            ->assertNotFound();
        Http::assertNothingSent();
    }
}
