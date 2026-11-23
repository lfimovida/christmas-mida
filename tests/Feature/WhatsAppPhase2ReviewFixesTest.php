<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppUnmatchedMessage;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The review fixes for PR #239 (LF-100045 phase 2).
 *
 * Each test fails with its own fix reverted, checked one at a time.
 */
class WhatsAppPhase2ReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'segredo-de-app';

    protected function setUp(): void
    {
        parent::setUp();

        // The channel ships OFF (2026_09_24_120000): every test that exercises a
        // send has to turn it on, exactly as an admin does.
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );

        $this->seed(RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'Coordinator', 'Consultant'] as $r) {
            Role::findOrCreate($r, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        config(['services.whatsapp.app_secret' => self::SECRET]);
    }

    private function makeStatus(): ProposalStatus
    {
        $s = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $s) {
            $s = new ProposalStatus();
            $s->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        }

        return $s;
    }

    /** @return array{0: Proposal, 1: AccountHolder, 2: User} */
    private function makeProcess(?User $creator = null, string $phone = '912345678'): array
    {
        $creator ??= tap(User::factory()->create(), fn ($u) => $u->assignRole('CreditManager'));

        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $this->makeStatus()->id,
            'creator_id' => $creator->id, 'stage' => 'RGPD enviado',
            'priority' => 'media', 'number' => '9001',
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Joana Martins',
            'email' => 'joana@teste.pt', 'phone_number' => $phone,
            'nif' => '245678913', 'whatsapp_opt_in' => true, 'first_holder' => true,
        ]);
        $holder->save();

        return [$proposal->fresh(), $holder, $creator];
    }

    private function deliverInbound(string $wamid, string $from, string $type = 'text', ?string $text = null): void
    {
        $message = ['id' => $wamid, 'from' => $from, 'type' => $type];
        if ($type === 'text') {
            $message['text'] = ['body' => $text ?? 'Boa tarde'];
        }

        $payload = json_encode(['entry' => [['changes' => [['value' => ['messages' => [$message]]]]]]]);

        $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'HTTP_X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $payload, self::SECRET),
            'CONTENT_TYPE'             => 'application/json',
        ], $payload)->assertOk();
    }

    // -----------------------------------------------------------------
    // 1. The signing link never reaches the screen
    // -----------------------------------------------------------------

    public function test_the_conversation_never_hands_staff_the_rgpd_signing_link(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'client_name' => $holder->name, 'client_email' => $holder->email,
            'token' => bin2hex(random_bytes(16)), 'sent_at' => now(),
        ])->save();
        $consent = $consent->fresh();

        $url = route('public.rgpd.show', ['token' => $consent->token]);
        WhatsAppMessage::create([
            'direction' => 'outbound', 'wa_message_id' => 'wamid.OUT',
            'phone' => '+351912345678', 'type_key' => 'rgpd_consent_request',
            'body' => "Olá Joana Martins, Mara GC (Grupo L&F) precisa do seu consentimento RGPD. Assine aqui: {$url}",
            'status' => 'sent', 'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
        ]);

        $log = $this->actingAs($creator)
            ->get(route('process.detail', $proposal->id))
            ->assertOk()
            ->viewData('page')['props']['proposal']['whatsappLogs'][0];

        $this->assertStringNotContainsString($consent->token, $log['body'], 'o token não pode viajar para o ecrã');
        $this->assertStringNotContainsString('http', $log['body']);
        // A frase continua legível — é para isso que o corpo é mostrado.
        $this->assertStringContainsString('precisa do seu consentimento RGPD', $log['body']);
        $this->assertStringContainsString('[ligação]', $log['body']);
    }

    /** What the client typed is the record of the conversation and is not edited. */
    public function test_an_inbound_message_is_shown_exactly_as_the_client_wrote_it(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();

        WhatsAppMessage::create([
            'direction' => 'inbound', 'wa_message_id' => 'wamid.IN',
            'phone' => '+351912345678', 'type_key' => null,
            'body' => 'Já assinei em https://exemplo.pt/o-meu-link, confirmam?',
            'status' => 'received', 'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
        ]);

        $log = $this->actingAs($creator)
            ->get(route('process.detail', $proposal->id))
            ->assertOk()
            ->viewData('page')['props']['proposal']['whatsappLogs'][0];

        $this->assertSame('Já assinei em https://exemplo.pt/o-meu-link, confirmam?', $log['body']);
    }

    // -----------------------------------------------------------------
    // 2. A file the client sends reaches his process
    // -----------------------------------------------------------------

    public function test_an_image_from_a_known_titular_lands_in_the_conversation(): void
    {
        [$proposal, $holder] = $this->makeProcess();

        $this->deliverInbound('wamid.IMG', '351912345678', 'image');

        $row = WhatsAppMessage::where('direction', 'inbound')->first();
        $this->assertNotNull($row, 'a mensagem tem de chegar ao processo, não à tabela de espera');
        $this->assertSame($proposal->id, $row->proposal_id);
        $this->assertSame($holder->id, $row->account_holder_id);
        $this->assertStringContainsString('enviou uma imagem', $row->body);
        $this->assertSame(0, WhatsAppUnmatchedMessage::count());
    }

    public function test_a_document_from_an_unknown_number_is_still_held(): void
    {
        $this->makeProcess();

        $this->deliverInbound('wamid.DOC', '351919999999', 'document');

        $this->assertSame(0, WhatsAppMessage::count());
        $held = WhatsAppUnmatchedMessage::first();
        $this->assertNotNull($held);
        $this->assertSame('unsupported_type', $held->reason);
    }

    public function test_text_from_a_known_titular_still_works(): void
    {
        [$proposal] = $this->makeProcess();

        $this->deliverInbound('wamid.TXT', '351912345678', 'text', 'Boa tarde, já enviei');

        $row = WhatsAppMessage::where('direction', 'inbound')->first();
        $this->assertSame('Boa tarde, já enviei', $row->body);
        $this->assertSame($proposal->id, $row->proposal_id);
    }

    // -----------------------------------------------------------------
    // 4. An ambiguous number is recorded, not silently resolved
    // -----------------------------------------------------------------

    public function test_the_same_number_on_two_processes_is_held_for_the_credit_team_and_logged(): void
    {
        // LF-100656: o titular mais recente já não ganha — o telefone é
        // declarado, não verificado. Sem envio recente que diga a qual dos dois
        // o cliente responde, a mensagem vai para «WhatsApp por associar».
        $this->makeProcess(phone: '912345678');
        $this->makeProcess(phone: '912345678');

        \Illuminate\Support\Facades\Log::spy();

        $this->deliverInbound('wamid.DOIS', '351912345678', 'text', 'Qual dos dois?');

        $this->assertSame(0, WhatsAppMessage::where('direction', 'inbound')->count());
        $this->assertSame('ambiguous_phone', WhatsAppUnmatchedMessage::where('wa_message_id', 'wamid.DOIS')->value('reason'));

        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')
            ->withArgs(fn ($msg, $ctx = []) => str_contains($msg, 'more than one open process'))
            ->once();
    }

    // -----------------------------------------------------------------
    // 5. Writing to the client (a note with the WhatsApp channel, LF-152)
    // -----------------------------------------------------------------

    public function test_the_route_that_writes_to_the_client_is_throttled(): void
    {
        // The send moved into the notes composer, and the rate limit moved with
        // it: free text to a client's handset is the one action here that no
        // other guard bounds — the 60s dedupe only catches the SAME text twice.
        $middleware = collect(app('router')->getRoutes()->getByName('process.add-note')->gatherMiddleware());

        $this->assertTrue(
            $middleware->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')),
            'a única acção que põe uma mensagem no telemóvel do cliente não pode ficar sem limite'
        );
    }

    public function test_a_process_from_another_business_sector_is_not_found(): void
    {
        [$proposal, , $creator] = $this->makeProcess();
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        $proposal->business_sector_id = 1;
        $proposal->save();

        $this->actingAs($creator)
            ->post(route('process.add-note', ['id' => $proposal->id]), [
                'note'              => 'Olá',
                'assigned_to'       => 'cliente',
                'delivery_channels' => ['whatsapp'],
            ])
            ->assertNotFound();
    }

    /**
     * The dedupe window is for a double-clicked reply, not for a reply that
     * happens to repeat the text of an automatic message.
     *
     * The window has to be genuinely OPEN for this to mean anything: with no
     * inbound message the flow is refused by the 24h rule long before the
     * dedupe runs, and a test written that way passes on both sides while
     * proving nothing.
     */
    public function test_a_reply_is_not_swallowed_by_a_recent_automatic_message_with_the_same_text(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake([
            'graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.R']]], 200),
        ]);
        config([
            'services.whatsapp.phone_number_id' => '109876543210987',
            'services.whatsapp.token'           => 'EAAtest',
        ]);

        [$proposal, $holder, $creator] = $this->makeProcess();

        $text = 'Faltam documentos no seu processo de Nova Aquisição no Grupo L&F.';

        // Uma mensagem AUTOMÁTICA recente com exatamente o mesmo texto.
        WhatsAppMessage::create([
            'direction' => 'outbound', 'wa_message_id' => 'wamid.AUTO',
            'phone' => '+351912345678', 'type_key' => 'funding_documents_request',
            'body' => $text, 'status' => 'sent',
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
        ]);

        // E uma mensagem do cliente, para a janela das 24h estar aberta.
        WhatsAppMessage::create([
            'direction' => 'inbound', 'wa_message_id' => 'wamid.CLIENTE',
            'phone' => '+351912345678', 'type_key' => null,
            'body' => 'Boa tarde', 'status' => 'received',
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
        ]);

        $this->actingAs($creator)
            ->post(route('process.add-note', ['id' => $proposal->id]), [
                'note'              => $text,
                'assigned_to'       => 'cliente',
                'delivery_channels' => ['whatsapp'],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(
            1,
            WhatsAppMessage::where('type_key', \App\Services\WhatsAppService::MANUAL_REPLY_TYPE)->count(),
            'a resposta manual tem de sair, mesmo repetindo o texto de uma automática recente'
        );
    }

    /** E o anti-duplicado continua a fazer o que existe para fazer. */
    public function test_the_same_reply_clicked_twice_still_goes_out_once(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake([
            'graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.R']]], 200),
        ]);
        config([
            'services.whatsapp.phone_number_id' => '109876543210987',
            'services.whatsapp.token'           => 'EAAtest',
        ]);

        [$proposal, $holder, $creator] = $this->makeProcess();
        WhatsAppMessage::create([
            'direction' => 'inbound', 'wa_message_id' => 'wamid.CLIENTE2',
            'phone' => '+351912345678', 'type_key' => null,
            'body' => 'Boa tarde', 'status' => 'received',
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
        ]);

        $url = route('process.add-note', ['id' => $proposal->id]);
        $payload = [
            'note'              => 'Já tratamos disso hoje.',
            'assigned_to'       => 'cliente',
            'delivery_channels' => ['whatsapp'],
        ];
        $this->actingAs($creator)->post($url, $payload);
        $this->actingAs($creator)->post($url, $payload);

        $this->assertSame(
            1,
            WhatsAppMessage::where('type_key', \App\Services\WhatsAppService::MANUAL_REPLY_TYPE)->count()
        );
    }
}
