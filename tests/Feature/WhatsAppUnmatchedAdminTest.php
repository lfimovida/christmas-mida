<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppUnmatchedMessage;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * LF-1132 — «WhatsApp por associar»: gate de audiência (gestão de crédito, não
 * a rede comercial), associação a um titular (a mensagem passa para a conversa
 * do processo), descarte, o contador do menu e o âmbito de quem associa (uma
 * gestora não escreve na conversa de um processo que não vê).
 */
class WhatsAppUnmatchedAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->assignRole($role);

        return $u->fresh();
    }

    /** @return array{0: Proposal, 1: AccountHolder} */
    private function process(array $proposalAttrs = [], string $phone = '912 345 678'): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        }
        $creator = $this->user('Consultant');
        $proposal = Proposal::create(array_merge([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $creator->id,
            'stage' => 'Em Análise',
            'priority' => 'media',
        ], $proposalAttrs));
        $funding = FundingProposal::create(['proposal_id' => $proposal->id, 'requested_capital' => 100000, 'financing_type' => 'Nova Aquisição']);
        $holder = new AccountHolder();
        $holder->name = 'Maria Titular';
        $holder->email = 'maria@test.local';
        $holder->phone_number = $phone;
        $holder->funding_proposal_id = $funding->id;
        $holder->first_holder = true;
        $holder->save();

        return [$proposal, $holder];
    }

    private function held(array $attrs = []): WhatsAppUnmatchedMessage
    {
        static $n = 0;
        $n++;

        return WhatsAppUnmatchedMessage::create(array_merge([
            'wa_message_id' => 'wamid.HELD'.$n,
            'phone' => '+351931112233',
            'message_type' => 'text',
            'body' => 'Olá, sou a Maria, escrevo do telemóvel do trabalho',
            'reason' => 'unmatched_phone',
        ], $attrs));
    }

    private function sharedCount(?User $user): ?int
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession(app('session.store'));

        return app(HandleInertiaRequests::class)->share($request)['whatsappUnmatchedCount'];
    }

    private function assertRefused($response): void
    {
        $this->assertTrue(
            in_array($response->status(), [403, 404], true) || ($response->isRedirect() && ! str_contains((string) $response->headers->get('Location'), 'por-associar')),
            'Esperava uma recusa, veio '.$response->status()
        );
    }

    // ---------------------------------------------------------------- gate

    public function test_credit_management_sees_the_list_with_the_bodies(): void
    {
        $this->held();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager'] as $role) {
            $this->actingAs($this->user($role))
                ->get(route('whatsapp-unmatched.index'))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $p) => $p
                    ->component('WhatsApp/Unmatched')
                    ->has('messages.data', 1)
                    ->where('messages.data.0.body', 'Olá, sou a Maria, escrevo do telemóvel do trabalho')
                    ->where('messages.data.0.phone_usable', true));
        }
    }

    public function test_the_commercial_network_and_admins_outside_credit_cannot_open_search_associate_or_discard(): void
    {
        [, $holder] = $this->process();
        $row = $this->held();

        foreach (['Consultant', 'TeamDirector', 'Coordinator', 'FinancialDirector', 'SuperAdmin', 'MarketingDirector'] as $role) {
            $u = $this->user($role);
            $this->assertRefused($this->actingAs($u)->get(route('whatsapp-unmatched.index')));
            $this->assertRefused($this->actingAs($u)->getJson(route('whatsapp-unmatched.search', ['q' => 'Maria'])));
            $this->assertRefused($this->actingAs($u)->post(route('whatsapp-unmatched.associate', $row->id), ['account_holder_id' => $holder->id]));
            $this->assertRefused($this->actingAs($u)->delete(route('whatsapp-unmatched.destroy', $row->id)));
        }

        $this->assertDatabaseHas('whatsapp_unmatched_messages', ['id' => $row->id]);
        $this->assertSame(0, WhatsAppMessage::count());
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('whatsapp-unmatched.index'))->assertRedirect();
    }

    // ------------------------------------------------------------- contador

    public function test_the_menu_counter_is_the_number_waiting_for_credit_management_and_null_for_everyone_else(): void
    {
        $this->held();
        $this->held();

        $this->assertSame(2, $this->sharedCount($this->user('CreditManager')));
        $this->assertSame(2, $this->sharedCount($this->user('CEO')));
        $this->assertNull($this->sharedCount($this->user('Consultant')));
        $this->assertNull($this->sharedCount($this->user('SuperAdmin')));
        $this->assertNull($this->sharedCount(null));
    }

    // ------------------------------------------------------------ associar

    public function test_associating_writes_the_message_into_the_process_conversation_and_frees_the_row(): void
    {
        [$proposal, $holder] = $this->process();
        $row = $this->held();
        $row->forceFill(['created_at' => now()->subDays(3)])->save();
        $gc = $this->user('CreditManager');

        $this->actingAs($gc)
            ->post(route('whatsapp-unmatched.associate', $row->id), ['account_holder_id' => $holder->id])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('whatsapp_unmatched_messages', ['id' => $row->id]);
        $msg = WhatsAppMessage::sole();
        $this->assertSame('inbound', $msg->direction);
        $this->assertSame($proposal->id, (int) $msg->proposal_id);
        $this->assertSame($holder->id, (int) $msg->account_holder_id);
        $this->assertSame($row->wa_message_id, $msg->wa_message_id);
        $this->assertSame('Olá, sou a Maria, escrevo do telemóvel do trabalho', $msg->body);
        $this->assertSame('received', $msg->status);
        $this->assertSame($gc->id, (int) $msg->user_id);
        // A hora em que o cliente escreveu — não abre a janela de 24 h hoje.
        $this->assertTrue($msg->created_at->lt(now()->subDays(2)));
        // O telefone do titular não muda sem o pedir.
        $this->assertSame('912 345 678', $holder->fresh()->phone_number);
    }

    public function test_associating_can_correct_the_holder_phone_so_the_next_message_matches_by_itself(): void
    {
        [, $holder] = $this->process();
        $row = $this->held();

        $this->actingAs($this->user('CEO'))
            ->post(route('whatsapp-unmatched.associate', $row->id), ['account_holder_id' => $holder->id, 'update_phone' => true])
            ->assertSessionHas('success');

        $this->assertSame('+351931112233', $holder->fresh()->phone_number);
    }

    public function test_an_unreadable_sender_cannot_become_the_holder_phone_and_nothing_is_written(): void
    {
        [, $holder] = $this->process();
        $row = $this->held(['phone' => '12', 'reason' => 'unreadable_phone']);

        $this->actingAs($this->user('CreditManager'))
            ->post(route('whatsapp-unmatched.associate', $row->id), ['account_holder_id' => $holder->id, 'update_phone' => true])
            ->assertSessionHasErrors('update_phone');

        $this->assertDatabaseHas('whatsapp_unmatched_messages', ['id' => $row->id]);
        $this->assertSame(0, WhatsAppMessage::count());
        $this->assertSame('912 345 678', $holder->fresh()->phone_number);
    }

    public function test_a_held_attachment_lands_with_the_placeholder_the_webhook_uses(): void
    {
        [, $holder] = $this->process();
        $row = $this->held(['message_type' => 'image', 'body' => null, 'reason' => 'unsupported_type']);

        $this->actingAs($this->user('CreditManager'))
            ->post(route('whatsapp-unmatched.associate', $row->id), ['account_holder_id' => $holder->id]);

        $this->assertStringContainsString('O cliente enviou', (string) WhatsAppMessage::sole()->body);
    }

    /** IDOR: a gestora só associa a processos que lhe estão atribuídos. */
    public function test_a_credit_team_manager_cannot_associate_to_a_process_outside_her_scope(): void
    {
        $gc = $this->user('CreditTeamManager');
        [, $foreign] = $this->process();
        [$mine, $own] = $this->process(['credit_manager_id' => $gc->id], '913 000 000');
        $row = $this->held();

        $this->actingAs($gc)
            ->post(route('whatsapp-unmatched.associate', $row->id), ['account_holder_id' => $foreign->id])
            ->assertNotFound();
        $this->assertDatabaseHas('whatsapp_unmatched_messages', ['id' => $row->id]);
        $this->assertSame(0, WhatsAppMessage::count());

        $this->actingAs($gc)
            ->post(route('whatsapp-unmatched.associate', $row->id), ['account_holder_id' => $own->id])
            ->assertSessionHas('success');
        $this->assertSame($mine->id, (int) WhatsAppMessage::sole()->proposal_id);
    }

    public function test_search_only_returns_holders_of_processes_the_searcher_sees(): void
    {
        $gc = $this->user('CreditTeamManager');
        $this->process();
        [$mine] = $this->process(['credit_manager_id' => $gc->id], '913 000 000');

        $results = $this->actingAs($gc)
            ->getJson(route('whatsapp-unmatched.search', ['q' => 'Maria']))
            ->assertOk()
            ->json('results');
        $this->assertCount(1, $results);
        $this->assertSame($mine->id, $results[0]['proposal_id']);

        // Pelo número do processo também.
        $this->assertCount(1, $this->actingAs($gc)->getJson(route('whatsapp-unmatched.search', ['q' => (string) $mine->number]))->json('results'));

        // A Super Gestora vê os dois.
        $this->assertCount(2, $this->actingAs($this->user('CreditManager'))->getJson(route('whatsapp-unmatched.search', ['q' => 'Maria']))->json('results'));
    }

    public function test_a_row_already_handled_is_not_written_twice(): void
    {
        [, $holder] = $this->process();
        $row = $this->held();
        $gc = $this->user('CreditManager');

        $this->actingAs($gc)->post(route('whatsapp-unmatched.associate', $row->id), ['account_holder_id' => $holder->id]);
        $this->actingAs($gc)->post(route('whatsapp-unmatched.associate', $row->id), ['account_holder_id' => $holder->id])->assertNotFound();

        $this->assertSame(1, WhatsAppMessage::count());
    }

    // ------------------------------------------------------------ descartar

    public function test_discarding_deletes_the_row(): void
    {
        $row = $this->held();
        $other = $this->held();

        $this->actingAs($this->user('CreditTeamManager'))
            ->delete(route('whatsapp-unmatched.destroy', $row->id))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('whatsapp_unmatched_messages', ['id' => $row->id]);
        $this->assertDatabaseHas('whatsapp_unmatched_messages', ['id' => $other->id]);
        $this->assertSame(0, WhatsAppMessage::count());
    }

    /** A vista não substitui a retenção: o purge continua a apagar o que ninguém tratou. */
    public function test_the_retention_purge_still_runs_underneath(): void
    {
        $old = $this->held();
        $old->forceFill(['created_at' => now()->subDays(91)])->save();
        $fresh = $this->held();

        $this->artisan('whatsapp:purge-unmatched')->assertSuccessful();

        $this->assertDatabaseMissing('whatsapp_unmatched_messages', ['id' => $old->id]);
        $this->assertDatabaseHas('whatsapp_unmatched_messages', ['id' => $fresh->id]);
    }
}
