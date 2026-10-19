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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100467: o destinatário de uma nota por WhatsApp é explícito (holder_id),
 * por omissão o 1.º titular — nunca «quem escreveu por último».
 */
class ProcessNoteWhatsAppRecipientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['services.whatsapp.token' => 't', 'services.whatsapp.phone_number_id' => '111']);
        GeneralSetting::updateOrCreate(['key' => 'whatsapp_enabled'], ['value' => 'true', 'type' => 'boolean']);
        foreach (['CEO', 'CreditManager', 'Consultant'] as $r) {
            Role::findOrCreate($r, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $n = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$n) {
            $n++;

            return Http::response(['messages' => [['id' => 'wamid.R' . $n]]], 200);
        }]);
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->assignRole($role);

        return $u;
    }

    /** @return array{0: Proposal, 1: AccountHolder, 2: AccountHolder} casal com o MESMO telefone */
    private function couple(string $phone2 = '912 345 678'): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        }
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $this->user('Consultant')->id, 'stage' => 'Em Análise', 'priority' => 'media',
        ]);
        $funding = FundingProposal::create(['proposal_id' => $proposal->id, 'requested_capital' => 1000, 'financing_type' => 'Nova Aquisição']);
        $mk = function (string $name, string $phone, bool $first) use ($funding) {
            $h = new AccountHolder();
            $h->name = $name;
            $h->email = strtolower(str_replace(' ', '.', $name)) . '@test.local';
            $h->phone_number = $phone;
            $h->whatsapp_opt_in = $first;
            $h->funding_proposal_id = $funding->id;
            $h->first_holder = $first;
            $h->save();

            return $h;
        };

        return [$proposal, $mk('Titular Um', '912 345 678', true), $mk('Titular Dois', $phone2, false)];
    }

    private function inbound(Proposal $p, AccountHolder $h, $when): void
    {
        WhatsAppMessage::create([
            'direction' => 'inbound', 'wa_message_id' => 'wamid.IN' . uniqid(), 'phone' => '+351912345678',
            'body' => 'Olá', 'status' => 'received', 'proposal_id' => $p->id, 'account_holder_id' => $h->id,
            'created_at' => $when, 'updated_at' => $when,
        ]);
    }

    private function note(Proposal $p, array $extra = [])
    {
        return $this->actingAs($this->user('CreditManager'))
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => \Inertia\Inertia::getVersion()])
            ->post(route('process.add-note', ['id' => $p->id]), array_merge([
                'note' => 'Bom dia!', 'assigned_to' => 'cliente', 'delivery_channels' => ['whatsapp'],
            ], $extra));
    }

    private function outboundTo(AccountHolder $h): int
    {
        return WhatsAppMessage::where('direction', 'outbound')->where('account_holder_id', $h->id)->count();
    }

    public function test_shared_phone_holder_two_wrote_last_default_goes_to_holder_one(): void
    {
        [$p, $one, $two] = $this->couple();
        $this->inbound($p, $one, now()->subHours(2));
        $this->inbound($p, $two, now()->subMinutes(5));

        $this->note($p)->assertSessionHasNoErrors();

        $this->assertSame(1, $this->outboundTo($one));
        $this->assertSame(0, $this->outboundTo($two));
    }

    public function test_explicit_holder_one_and_holder_two_each_receive_their_own(): void
    {
        [$p, $one, $two] = $this->couple();
        $this->inbound($p, $two, now()->subMinutes(5));

        $this->note($p, ['holder_id' => $one->id, 'note' => 'Para o um'])->assertSessionHasNoErrors();
        $this->note($p, ['holder_id' => $two->id, 'note' => 'Para o dois'])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('whatsapp_messages', ['direction' => 'outbound', 'body' => 'Para o um', 'account_holder_id' => $one->id]);
        $this->assertDatabaseHas('whatsapp_messages', ['direction' => 'outbound', 'body' => 'Para o dois', 'account_holder_id' => $two->id]);
        $this->assertSame(1, $this->outboundTo($one));
        $this->assertSame(1, $this->outboundTo($two));
        // A nota guarda o destinatário, para a lista o mostrar.
        $this->assertDatabaseHas('process_notes', ['note' => 'Para o dois', 'recipient_holder_id' => $two->id]);
    }

    public function test_absent_holder_id_goes_to_the_first_holder(): void
    {
        [$p, $one, $two] = $this->couple();
        $this->inbound($p, $two, now()->subMinutes(5));

        $this->note($p)->assertSessionHasNoErrors();

        $this->assertSame(1, $this->outboundTo($one));
        $this->assertSame(0, $this->outboundTo($two));
        $this->assertDatabaseHas('process_notes', ['proposal_id' => $p->id, 'recipient_holder_id' => $one->id]);
    }

    public function test_a_holder_of_another_process_is_a_422_and_nothing_is_saved_or_sent(): void
    {
        [$p] = $this->couple();
        [, $foreign] = $this->couple();

        $this->actingAs($this->user('CreditManager'))
            ->postJson(route('process.add-note', ['id' => $p->id]), [
                'note' => 'x', 'assigned_to' => 'cliente', 'delivery_channels' => ['whatsapp'], 'holder_id' => $foreign->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('holder_id');

        $this->assertDatabaseMissing('process_notes', ['proposal_id' => $p->id]);
        $this->assertSame(0, WhatsAppMessage::where('direction', 'outbound')->count());
        Http::assertNothingSent();
    }

    public function test_second_holder_on_another_number_has_no_consent_so_nothing_goes_out(): void
    {
        [$p, $one, $two] = $this->couple('913 456 789');
        $this->inbound($p, $one, now()->subMinutes(5));

        $r = $this->note($p, ['holder_id' => $two->id]);

        $r->assertSessionHas('warning', fn ($w) => str_contains((string) $w, 'WhatsApp'));
        $this->assertSame(0, WhatsAppMessage::where('direction', 'outbound')->count());
        Http::assertNothingSent();
    }

    public function test_second_holder_on_his_own_number_who_wrote_in_is_still_refused_without_consent(): void
    {
        // Chega ao portão do consentimento (escreveu do seu número), que só o
        // 1.º titular tem: optInFor não pode dá-lo ao 2.º noutro número.
        [$p, $one, $two] = $this->couple('913 456 789');
        WhatsAppMessage::create([
            'direction' => 'inbound', 'wa_message_id' => 'wamid.X' . uniqid(), 'phone' => '+351913456789',
            'body' => 'Olá', 'status' => 'received', 'proposal_id' => $p->id, 'account_holder_id' => $two->id,
            'created_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(5),
        ]);

        $this->assertSame('no_opt_in', \App\Services\WhatsAppService::replyStateFor($p, $two)['state']);
        $this->note($p, ['holder_id' => $two->id])->assertSessionHas('warning');

        $this->assertSame(0, WhatsAppMessage::where('direction', 'outbound')->count());
        Http::assertNothingSent();
    }

    /** LF-1473: a linha «não enviado (testes)» não conta como envio para o dedupe da nota. */
    public function test_a_note_resubmitted_after_a_test_environment_block_is_still_not_labelled_whatsapp(): void
    {
        config(['services.whatsapp.dev_guard' => true, 'services.whatsapp.dev_allowed_recipients' => null]);
        [$p, $one, $two] = $this->couple();
        $this->inbound($p, $one, now()->subMinutes(5));

        $this->note($p, ['note' => 'Igual'])->assertSessionHas('warning');
        $this->note($p, ['note' => 'Igual'])->assertSessionHas('warning');

        $this->assertSame(2, WhatsAppMessage::where('direction', 'outbound')->where('status', 'not_sent_test')->count());
        foreach (\App\Models\ProcessNote::where('note', 'Igual')->get() as $note) {
            $this->assertNotContains('whatsapp', $note->delivery_channels ?? []);
        }
        Http::assertNothingSent();
    }

    public function test_a_refused_whatsapp_copy_is_not_labelled_as_sent_by_whatsapp(): void
    {
        [$p, $one, $two] = $this->couple('913 456 789');
        $this->inbound($p, $one, now()->subMinutes(5));

        $this->note($p, ['holder_id' => $two->id, 'note' => 'Recusada'])->assertSessionHas('warning');

        $note = \App\Models\ProcessNote::where('note', 'Recusada')->first();
        $this->assertNotContains('whatsapp', $note->delivery_channels ?? []);
        $this->assertNull($note->recipient_holder_id);
    }

    public function test_email_copy_follows_the_explicit_holder_too(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();
        [$p, $one, $two] = $this->couple();

        $this->note($p, ['holder_id' => $two->id, 'delivery_channels' => ['email']])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('process_notes', ['proposal_id' => $p->id, 'recipient_holder_id' => $two->id]);
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\ProcessNoteAlertMail::class, fn ($mail) => $mail->hasTo($two->email));
        \Illuminate\Support\Facades\Mail::assertNotSent(\App\Mail\ProcessNoteAlertMail::class, fn ($mail) => $mail->hasTo($one->email));
    }

    public function test_a_coordinator_sees_the_holder_label_without_the_name(): void
    {
        [$p, $one, $two] = $this->couple();
        $this->note($p, ['holder_id' => $two->id, 'note' => 'Olá dois', 'delivery_channels' => ['email']]);

        $this->seed(\Database\Seeders\RolesSeeder::class);
        $this->flushHeaders();
        $coord = User::factory()->create(['is_interno' => true]);
        $coord->assignRole('NationalCoordinator');
        // Na hierarquia do coordenador: é o criador do processo.
        $p->forceFill(['creator_id' => $coord->id])->save();

        $props = $this->actingAs($coord)
            ->get(route('process.detail', ['processId' => $p->id]))
            ->assertOk()
            ->viewData('page')['props']['proposal'];

        $note = collect($props['process_notes'])->firstWhere('note', 'Olá dois');
        $this->assertSame('2.º titular', $note['recipient_label']);
        $this->assertNull($props['whatsappMeta']['recipients'][1]['name']);
    }

    public function test_the_panel_reply_state_agrees_with_the_composer_on_a_shared_number(): void
    {
        [$p, $one, $two] = $this->couple();
        // O inbound do número partilhado ficou no 2.º titular.
        $this->inbound($p, $two, now()->subMinutes(5));

        $this->seed(\Database\Seeders\RolesSeeder::class);
        $this->flushHeaders();
        $meta = $this->actingAs($this->user('CEO'))
            ->get(route('process.detail', ['processId' => $p->id]))
            ->assertOk()
            ->viewData('page')['props']['proposal']['whatsappMeta'];

        $this->assertSame('ok', $meta['reply_state']);
        $this->assertSame('ok', $meta['recipients'][0]['reply_state']);
    }

    public function test_a_company_process_labels_the_shared_number_as_managing_partners(): void
    {
        [$p, $one, $two] = $this->couple();
        // LF-1494: the same couple, as the managing partners of a company.
        \App\Models\FundingProposal::where('proposal_id', $p->id)->update(['financing_type' => 'Crédito Empresarial']);
        $this->inbound($p, $two, now()->subMinutes(5));

        $this->seed(\Database\Seeders\RolesSeeder::class);
        $this->flushHeaders();
        $props = $this->actingAs($this->user('CEO'))
            ->get(route('process.detail', ['processId' => $p->id]))
            ->assertOk()
            ->viewData('page')['props']['proposal'];

        $inbound = collect($props['whatsappLogs'])->firstWhere('direction', 'inbound');
        $this->assertSame('Sócios-gerentes (número partilhado)', $inbound['holder_label']);
    }

    public function test_the_detail_page_offers_both_holders_and_labels_the_shared_number(): void
    {
        [$p, $one, $two] = $this->couple();
        $this->inbound($p, $two, now()->subMinutes(5));
        $this->note($p, ['holder_id' => $two->id, 'note' => 'Olá dois']);

        $this->seed(\Database\Seeders\RolesSeeder::class);
        $this->flushHeaders();
        $props = $this->actingAs($this->user('CEO'))
            ->get(route('process.detail', ['processId' => $p->id]))
            ->assertOk()
            ->viewData('page')['props']['proposal'];

        $meta = $props['whatsappMeta'];
        $this->assertSame($one->id, $meta['default_recipient_id']);
        $this->assertSame(['1.º titular', '2.º titular'], array_column($meta['recipients'], 'label'));
        $this->assertSame('ok', $meta['recipients'][1]['reply_state']);
        $inbound = collect($props['whatsappLogs'])->firstWhere('direction', 'inbound');
        $this->assertSame('Titular 1/2 (número partilhado)', $inbound['holder_label']);
        $outbound = collect($props['whatsappLogs'])->firstWhere('direction', 'outbound');
        $this->assertSame('2.º titular', $outbound['holder_label']);
        $note = collect($props['process_notes'])->firstWhere('note', 'Olá dois');
        $this->assertSame('2.º titular Titular Dois', $note['recipient_label']);
    }
}
