<?php

namespace Tests\Feature\Mida;

use App\Http\Controllers\MidaChannelInboundController as Doorway;
use App\Models\MidaChannelIdentity;
use App\Models\MidaConversation;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * LF-1843 — a porta de canais da Mida: POST /mida/channel/inbound, assinado com
 * X-Mida-Channel-Signature (como os callbacks do worker das reuniões), a Mida a
 * responder como o utilizador LIGADO a essa conta externa, só a consultar.
 */
final class MidaChannelDoorwayTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const KEY = 'doorway-secret-key-for-channel-tests';

    private const SIG = 'X-Mida-Channel-Signature';

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false, 'services.mida.enabled' => true,
            'services.mida.channel_doorway.enabled' => true, 'services.mida.channel_doorway.key' => self::KEY]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
        Storage::fake('local');
        Cache::flush();
        $this->ceo = $this->staff('CEO', 'channel-user@synthetic.test');
        $this->link($this->ceo, '1001');
    }

    private function link(User $user, string $account, string $channel = 'discord', array $state = []): MidaChannelIdentity
    {
        return MidaChannelIdentity::create(['user_id' => $user->id, 'channel' => $channel, 'external_id' => $account,
            'verified_at' => now(), ...$state]);
    }

    private function provider(): MidaFakeProvider
    {
        $provider = new MidaFakeProvider;
        $this->app->instance(MidaProvider::class, $provider);

        return $provider;
    }

    /** @return array{0: TestResponse, 1: string, 2: string} response, nonce, raw body sent */
    private function inbound(string $text = 'olá', array $body = [], ?string $key = self::KEY, ?string $raw = null): array
    {
        $body = array_merge(['channel' => 'discord', 'account' => '1001', 'message_id' => 'm-'.Str::random(6),
            'text' => $text, 'direct' => true, 'nonce' => 'nonce-'.Str::random(24), 'sent_at' => now()->utc()->toIso8601String()], $body);
        $raw ??= json_encode($body, JSON_UNESCAPED_UNICODE);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($key !== null) {
            $server['HTTP_X_MIDA_CHANNEL_SIGNATURE'] = hash_hmac('sha256', $raw, $key);
        }

        return [$this->call('POST', '/mida/channel/inbound', [], [], [], $server, $raw), $body['nonce'], $raw];
    }

    private function assertSigned(TestResponse $response, string $nonce): void
    {
        $this->assertSame(hash_hmac('sha256', $nonce.'.'.$response->getContent(), self::KEY), $response->headers->get(self::SIG),
            'the answer is signed over <nonce>.<body>');
    }

    // ── autenticação ───────────────────────────────────────────────────────

    public function test_a_good_signature_gets_an_answer_signed_over_nonce_and_body(): void
    {
        $this->provider()->willAnswer('Olá, Francisco.');

        [$response, $nonce] = $this->inbound('olá');

        $response->assertOk()->assertJson(['reply' => 'Olá, Francisco.']);
        $this->assertSigned($response, $nonce);
    }

    public function test_a_bad_or_missing_signature_is_401_and_reaches_no_provider(): void
    {
        $provider = $this->provider()->alwaysAnswers('NUNCA');

        $this->inbound('olá', [], null)[0]->assertStatus(401);
        $this->inbound('olá', [], 'another-key-entirely')[0]->assertStatus(401);
        // Signed, then tampered with (built here, never sent untampered: that would be a real turn).
        $raw = json_encode(['channel' => 'discord', 'account' => '1001', 'message_id' => 'm-tamper',
            'text' => 'olá', 'direct' => true, 'nonce' => 'nonce-'.Str::random(24),
            'sent_at' => now()->utc()->toIso8601String()], JSON_UNESCAPED_UNICODE);
        $this->call('POST', '/mida/channel/inbound', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_MIDA_CHANNEL_SIGNATURE' => hash_hmac('sha256', $raw, self::KEY)], str_replace('olá', 'adeus', $raw))->assertStatus(401);

        $this->assertSame(0, $provider->turns());
        $this->assertSame(0, MidaConversation::count());
    }

    public function test_a_replayed_nonce_is_409(): void
    {
        $this->provider()->alwaysAnswers('Ok.');

        [$first, $nonce] = $this->inbound('olá', ['nonce' => 'replay-nonce-0123456789ab']);
        $first->assertOk();
        $this->inbound('olá', ['nonce' => $nonce])[0]->assertStatus(409);
    }

    public function test_a_message_not_signed_as_direct_gets_no_turn(): void
    {
        $provider = $this->provider()->willAnswer('nunca');

        foreach ([['direct' => false], ['direct' => null], ['direct' => 'true'], ['direct' => 1]] as $body) {
            [$response, $nonce] = $this->inbound('olá', $body);
            $response->assertStatus(422)->assertJson(['error' => 'not_direct']);
            $this->assertSigned($response, $nonce);
        }
        $this->assertSame(0, MidaConversation::count(), 'a group message never reaches Mida');
    }

    public function test_a_stale_or_future_sent_at_is_refused_even_with_a_fresh_nonce(): void
    {
        $provider = $this->provider()->willAnswer('nunca');

        foreach ([now()->subMinutes(16), now()->addMinutes(10), 'não é data'] as $sentAt) {
            [$response, $nonce] = $this->inbound('olá', ['sent_at' => is_string($sentAt) ? $sentAt : $sentAt->utc()->toIso8601String()]);
            $response->assertStatus(422)->assertJson(['error' => 'stale']);
            $this->assertSigned($response, $nonce);
        }
        [$missing] = $this->inbound('olá', ['sent_at' => null]);
        $missing->assertStatus(422);
        $this->assertSame(0, MidaConversation::count(), 'no turn for a stale request');

        [$fresh] = $this->inbound('olá', ['sent_at' => now()->subMinutes(4)->utc()->toIso8601String()]);
        $fresh->assertOk();
    }

    public function test_it_is_503_when_disabled_or_the_key_is_empty(): void
    {
        $provider = $this->provider()->alwaysAnswers('NUNCA');

        config(['services.mida.channel_doorway.enabled' => false]);
        $this->inbound()[0]->assertStatus(503);

        config(['services.mida.channel_doorway.enabled' => true, 'services.mida.channel_doorway.key' => '']);
        $this->inbound('olá', [], '')[0]->assertStatus(503);

        $this->assertSame(0, $provider->turns());
    }

    public function test_the_doorway_ships_off(): void
    {
        $services = require base_path('config/services.php');
        $this->assertFalse(filter_var($services['mida']['channel_doorway']['enabled'], FILTER_VALIDATE_BOOL));
    }

    public function test_an_oversize_body_is_413(): void
    {
        $this->provider()->alwaysAnswers('NUNCA');

        $this->inbound(str_repeat('a', 9000))[0]->assertStatus(413);
    }

    public function test_a_text_over_4000_chars_or_a_bad_channel_is_422_and_signed(): void
    {
        $provider = $this->provider()->alwaysAnswers('NUNCA');

        [$long, $n1] = $this->inbound(str_repeat('a', 4001));
        $long->assertStatus(422);
        $this->assertSigned($long, $n1);
        [$bad, $n2] = $this->inbound('olá', ['channel' => 'sms']);
        $bad->assertStatus(422);
        $this->assertSigned($bad, $n2);
        $this->inbound('   ')[0]->assertStatus(422);

        $this->assertSame(0, $provider->turns());
        // 4000 exactly is fine.
        $this->provider()->alwaysAnswers('Ok.');
        $this->inbound(str_repeat('a', 4000))[0]->assertOk();
    }

    // ── identidade ─────────────────────────────────────────────────────────

    public function test_an_unknown_account_gets_the_fixed_reply_and_no_mida_turn(): void
    {
        $provider = $this->provider()->alwaysAnswers('NUNCA');

        [$response, $nonce] = $this->inbound('o que sabes?', ['account' => 'desconhecido-9']);

        $response->assertOk()->assertExactJson(['reply' => 'Esta conta não está ligada a nenhum utilizador da plataforma.']);
        $this->assertSigned($response, $nonce);
        $this->assertSame(0, $provider->turns());
        $this->assertSame(0, MidaConversation::count());
        $this->assertSame(0, DB::table('mida_messages')->count());
    }

    public function test_an_unverified_revoked_or_other_channel_account_is_not_linked(): void
    {
        $provider = $this->provider()->alwaysAnswers('NUNCA');
        $this->link($this->ceo, '2002', 'discord', ['verified_at' => null]);
        $this->link($this->ceo, '3003', 'discord', ['revoked_at' => now()]);

        foreach ([['account' => '2002'], ['account' => '3003'], ['account' => '1001', 'channel' => 'telegram']] as $override) {
            $this->inbound('olá', $override)[0]->assertOk()->assertJson(['reply' => Doorway::UNLINKED]);
        }

        $this->assertSame(0, $provider->turns());
        $this->assertSame(0, MidaConversation::count());
    }

    public function test_revoking_a_link_stops_it_at_once(): void
    {
        $provider = $this->provider()->willAnswer('Olá.')->alwaysAnswers('NUNCA');
        $this->inbound('olá')[0]->assertJson(['reply' => 'Olá.']);

        $this->artisan('mida:channel-link', ['email' => $this->ceo->email, 'channel' => 'discord', 'external_id' => '1001', '--revoke' => true])->assertSuccessful();

        $this->inbound('olá outra vez')[0]->assertJson(['reply' => Doorway::UNLINKED]);
        $this->assertSame(1, $provider->turns());
    }

    public function test_an_unlinked_attempt_logs_no_message_text(): void
    {
        $logged = [];
        \Illuminate\Support\Facades\Log::listen(function ($event) use (&$logged) {
            $logged[] = $event->message.json_encode($event->context);
        });
        $this->provider()->alwaysAnswers('NUNCA');

        $this->inbound('SEGREDO_NO_TEXTO', ['account' => 'estranho-1'])[0]->assertOk();

        $this->assertStringNotContainsString('SEGREDO_NO_TEXTO', implode("\n", $logged));
        $this->assertStringNotContainsString('estranho-1', implode("\n", $logged), 'the account id is hashed');
    }

    public function test_the_link_command_links_and_revokes_and_refuses_another_users_account(): void
    {
        $other = $this->staff('CEO', 'channel-other@synthetic.test');

        $this->artisan('mida:channel-link', ['email' => $other->email, 'channel' => 'discord', 'external_id' => '555'])->assertSuccessful();
        $row = MidaChannelIdentity::where('channel', 'discord')->where('external_id', '555')->first();
        $this->assertSame($other->id, $row->user_id);
        $this->assertNotNull($row->verified_at);

        // Already linked to someone else: refused until revoked.
        $this->artisan('mida:channel-link', ['email' => $this->ceo->email, 'channel' => 'discord', 'external_id' => '555'])->assertFailed();
        $this->artisan('mida:channel-link', ['email' => $other->email, 'channel' => 'discord', 'external_id' => '555', '--revoke' => true])->assertSuccessful();
        $this->assertNotNull($row->fresh()->revoked_at);
        $this->artisan('mida:channel-link', ['email' => $this->ceo->email, 'channel' => 'discord', 'external_id' => '555'])->assertSuccessful();
        $this->assertSame($this->ceo->id, $row->fresh()->user_id);
        $this->assertNull($row->fresh()->revoked_at);

        $this->artisan('mida:channel-link', ['email' => 'nobody@synthetic.test', 'channel' => 'discord', 'external_id' => '1'])->assertFailed();
        $this->artisan('mida:channel-link', ['email' => $this->ceo->email, 'channel' => 'sms', 'external_id' => '1'])->assertFailed();
    }

    // ── o turno ────────────────────────────────────────────────────────────

    public function test_a_linked_account_is_answered_as_its_user_in_one_conversation_per_channel(): void
    {
        $provider = $this->provider()->willAnswer('Primeira.')->willAnswer('Segunda.');

        $this->inbound('olá')[0]->assertOk()->assertJson(['reply' => 'Primeira.']);
        $this->inbound('e agora?')[0]->assertOk()->assertJson(['reply' => 'Segunda.']);

        $conversations = MidaConversation::all();
        $this->assertCount(1, $conversations);
        $this->assertSame($this->ceo->id, $conversations[0]->user_id);
        $this->assertSame('discord', $conversations[0]->channel);
        $this->assertSame(4, DB::table('mida_messages')->where('conversation_id', $conversations[0]->id)->count());
        $this->assertSame(2, $provider->turns());
        // The web guard is left as it was (no session user leaks out of the request).
        $this->assertGuest('web');
    }

    public function test_the_same_account_on_another_channel_has_its_own_conversation(): void
    {
        $this->link($this->ceo, '1001', 'telegram');
        $this->provider()->alwaysAnswers('Ok.');

        $this->inbound('olá')[0]->assertOk();
        $this->inbound('olá', ['channel' => 'telegram'])[0]->assertOk();

        $this->assertSame(['discord', 'telegram'], MidaConversation::orderBy('channel')->pluck('channel')->all());
    }

    // ── LF-100390: telefone (tools/mida-calls) ──────────────────────────────

    public function test_a_phone_turn_is_answered_read_only_with_the_spoken_note_in_a_telefone_conversation(): void
    {
        $this->link($this->ceo, '+351912345678', 'phone');
        $provider = $this->provider()->alwaysAnswers('Tem dois processos.');

        // The body exactly as the calls worker builds it (lib/platform.js): ISO time with ms, base64url nonce.
        [$response, $nonce] = $this->inbound('Quantos processos tenho?', ['channel' => 'phone', 'account' => '+351912345678',
            'message_id' => 'call-AbCdEfGhIjKl-0a1b2c3d', 'nonce' => 'Zm9vYmFyYmF6cXV4LTEyMzQ1', 'sent_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')]);
        $response->assertOk()->assertJson(['reply' => 'Tem dois processos.']);
        $this->assertSigned($response, $nonce);

        $notes = array_column($provider->messagesWithRole('system', 0), 'content');
        $this->assertContains(MidaChatService::PHONE_CHANNEL_NOTE, $notes, 'the answer will be spoken');
        $this->assertStringContainsString('DITA em voz alta', MidaChatService::PHONE_CHANNEL_NOTE);
        $offered = $provider->offeredTools(0);
        $registry = app(\App\Services\Mida\MidaToolRegistry::class);
        $this->assertSame([], array_values(array_filter($offered, fn ($name) => $registry->isWriteTool($name))), 'still read-only');

        $conversation = MidaConversation::where('channel', 'phone')->sole();
        $this->assertSame($this->ceo->id, $conversation->user_id);
        $this->assertSame('Telefone', $conversation->title);
    }

    public function test_a_chat_channel_turn_gets_no_phone_note(): void
    {
        $provider = $this->provider()->alwaysAnswers('Ok.');
        $this->inbound('olá')[0]->assertOk();

        $this->assertNotContains(MidaChatService::PHONE_CHANNEL_NOTE, array_column($provider->messagesWithRole('system', 0), 'content'));
    }

    public function test_a_phone_number_not_linked_is_not_answered_as_anyone(): void
    {
        // Linked on discord with the same string: another channel is another identity.
        $this->link($this->ceo, '+351966000111', 'discord');
        $provider = $this->provider()->alwaysAnswers('Ok.');

        $this->inbound('olá', ['channel' => 'phone', 'account' => '+351966000111'])[0]->assertOk()
            ->assertJson(['reply' => Doorway::UNLINKED]);
        $this->assertSame(0, $provider->turns());
    }

    public function test_the_link_command_accepts_a_phone_number(): void
    {
        $this->artisan('mida:channel-link', ['email' => $this->ceo->email, 'channel' => 'phone', 'external_id' => '+351912345678'])->assertSuccessful();
        $this->assertSame($this->ceo->id, MidaChannelIdentity::userFor('phone', '+351912345678')?->id);
    }

    public function test_the_link_command_stores_a_phone_number_in_the_e164_form_the_worker_sends(): void
    {
        $other = $this->staff('CEO', 'channel-phone-2@synthetic.test');
        $third = $this->staff('CEO', 'channel-phone-3@synthetic.test');
        $this->artisan('mida:channel-link', ['email' => $this->ceo->email, 'channel' => 'phone', 'external_id' => '912 345 678'])->assertSuccessful();
        $this->artisan('mida:channel-link', ['email' => $other->email, 'channel' => 'phone', 'external_id' => '00351 966-000-111'])->assertSuccessful();
        $this->artisan('mida:channel-link', ['email' => $third->email, 'channel' => 'phone', 'external_id' => '(+351) 21 000 0000'])->assertSuccessful();
        $this->assertSame($this->ceo->id, MidaChannelIdentity::userFor('phone', '+351912345678')?->id);
        $this->assertSame($other->id, MidaChannelIdentity::userFor('phone', '+351966000111')?->id);
        $this->assertSame($third->id, MidaChannelIdentity::userFor('phone', '+351210000000')?->id);
        $this->assertSame(0, MidaChannelIdentity::where('channel', 'phone')->where('external_id', 'not like', '+%')->count());

        foreach (['12345', 'abc', '+35191234567890123'] as $bad) {
            $this->artisan('mida:channel-link', ['email' => $this->ceo->email, 'channel' => 'phone', 'external_id' => $bad])->assertFailed();
        }
        // Discord ids are left exactly as typed.
        $this->artisan('mida:channel-link', ['email' => $this->ceo->email, 'channel' => 'discord', 'external_id' => '912345678'])->assertSuccessful();
        $this->assertSame($this->ceo->id, MidaChannelIdentity::userFor('discord', '912345678')?->id);
    }

    public function test_a_channel_turn_offers_no_write_navigation_or_browser_tool(): void
    {
        $provider = $this->provider()->alwaysAnswers('Ok.');
        $this->inbound('o que podes fazer?')[0]->assertOk();

        $offered = $provider->offeredTools(0);
        $registry = app(\App\Services\Mida\MidaToolRegistry::class);
        $this->assertNotSame([], $offered, 'reads are still offered');
        $this->assertSame([], array_values(array_filter($offered, fn ($name) => $registry->isWriteTool($name))));
        foreach (['navigate_platform', 'open_page', 'remember', 'forget', 'add_process_note'] as $tool) {
            $this->assertNotContains($tool, $offered);
        }
        $this->assertStringNotContainsString('add_process_note', $provider->systemPrompt(0) ?? '');
    }

    public function test_a_forced_write_call_is_refused_with_the_channel_message_and_writes_nothing(): void
    {
        [$proposal] = $this->creditProcess($this->ceo, 'LF-CHAN-RO', 'Synthetic Channel Holder');
        $provider = $this->provider()
            ->willCallTool('add_process_note', ['process_id' => $proposal->id, 'note' => 'NOTA_DO_CANAL', 'dry_run' => true])
            ->willCallTool('add_process_note', ['process_id' => $proposal->id, 'note' => 'NOTA_DO_CANAL', 'dry_run' => false], 'call_2')
            ->willAnswer('Não posso por aqui.');

        $this->inbound('adiciona uma nota ao processo e confirmo')[0]->assertOk();

        $this->assertSame([['error' => MidaChatService::CHANNEL_READ_ONLY]], $provider->toolResults(1));
        $this->assertSame('Por este canal a Mida só consulta; faça a ação na plataforma.', MidaChatService::CHANNEL_READ_ONLY);
        $this->assertSame(0, DB::table('mida_write_actions')->count(), 'no preview, no write');
        $this->assertSame(0, DB::table('process_notes')->where('note', 'NOTA_DO_CANAL')->count());
    }

    public function test_navigation_and_memory_calls_are_refused_and_an_open_command_does_not_navigate(): void
    {
        $this->ceo->refresh();
        $memories = app(\App\Services\Mida\MidaMemoryService::class);
        $memories->remember($this->ceo, 'response_style', 'Prefere respostas curtas.');
        $provider = $this->provider()
            ->willCallTool('navigate_platform', ['destination' => 'calendar'])
            ->willCallTool('forget', ['key' => 'response_style'], 'call_2')
            ->willAnswer('Ok.');

        $this->inbound('abre o calendário')[0]->assertOk()->assertJson(['reply' => 'Ok.']);

        $this->assertSame([['error' => MidaChatService::CHANNEL_READ_ONLY]], $provider->toolResults(1));
        $this->assertSame(['response_style'], DB::table('mida_memories')->where('user_id', $this->ceo->id)->pluck('key')->all());
        $this->assertGreaterThan(0, $provider->turns(), 'the explicit «abre …» command went through the model, not the navigator');
    }

    public function test_a_user_over_the_daily_limit_gets_the_limit_message_and_no_provider_call(): void
    {
        $provider = $this->provider()->alwaysAnswers('NUNCA');
        \App\Models\GeneralSetting::updateOrCreate(['key' => \App\Support\MidaDailyLimit::SETTING_KEY], ['value' => '1', 'type' => 'integer']);
        $this->assertTrue(\App\Support\MidaDailyLimit::consume($this->ceo));

        $this->inbound('olá')[0]->assertOk()->assertJson(['reply' => \App\Support\MidaDailyLimit::MESSAGE]);
        $this->assertSame(0, $provider->turns());
    }

    public function test_a_user_without_mida_access_gets_no_turn(): void
    {
        $provider = $this->provider()->alwaysAnswers('NUNCA');
        $inactive = $this->staff('CEO', 'channel-inactive@synthetic.test');
        $inactive->assignRole('Inactive');
        $this->link($inactive, '7007');

        $this->inbound('olá', ['account' => '7007'])[0]->assertOk()->assertJson(['reply' => 'A Mida não está disponível para esta conta.']);
        $this->assertSame(0, $provider->turns());
    }

    public function test_a_provider_failure_is_503_and_signed(): void
    {
        $this->provider(); // nothing scripted: the fake throws

        [$response, $nonce] = $this->inbound('olá');

        $response->assertStatus(503)->assertJson(['error' => 'assistant_failed']);
        $this->assertSigned($response, $nonce);
    }

    // ── limitador ──────────────────────────────────────────────────────────

    public function test_the_21st_turn_in_ten_minutes_from_one_account_is_429(): void
    {
        $this->provider()->alwaysAnswers('Ok.');

        for ($i = 0; $i < 20; $i++) {
            $this->inbound('olá '.$i)[0]->assertOk();
        }
        $this->inbound('olá 21')[0]->assertStatus(429);
        // Another linked account is not affected.
        $other = $this->staff('CEO', 'channel-second@synthetic.test');
        $this->link($other, '9009');
        $this->inbound('olá', ['account' => '9009'])[0]->assertOk();
    }

    public function test_unsigned_requests_never_spend_an_accounts_bucket(): void
    {
        $this->provider()->alwaysAnswers('Ok.');

        for ($i = 0; $i < 25; $i++) {
            $this->inbound('olá', [], 'wrong-key')[0]->assertStatus(401);
        }
        $this->inbound('olá')[0]->assertOk();
    }

    public function test_the_per_user_daily_cap_is_200_across_accounts(): void
    {
        $this->provider()->alwaysAnswers('Ok.');
        $this->link($this->ceo, '1002', 'telegram');
        $limits = RateLimiter::limiter('mida-channel-inbound');
        $request = fn (string $channel, string $account) => (function () use ($channel, $account) {
            $raw = json_encode(['channel' => $channel, 'account' => $account, 'text' => 'x', 'nonce' => Str::random(24)]);

            return Request::create('/mida/channel/inbound', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json',
                'HTTP_X_MIDA_CHANNEL_SIGNATURE' => hash_hmac('sha256', $raw, self::KEY)], $raw);
        })();

        $a = collect($limits($request('discord', '1001')));
        $b = collect($limits($request('telegram', '1002')));

        $day = fn ($set) => $set->first(fn ($l) => $l->decaySeconds === 86400);
        $this->assertSame(200, $day($a)->maxAttempts);
        $this->assertSame($day($a)->key, $day($b)->key, 'one daily bucket per user, whatever the channel');
        $this->assertNotSame($a->first(fn ($l) => $l->decaySeconds === 600)->key, $b->first(fn ($l) => $l->decaySeconds === 600)->key);
        $this->assertSame(20, $a->first(fn ($l) => $l->decaySeconds === 600)->maxAttempts);
    }

    // ── RGPD ───────────────────────────────────────────────────────────────

    public function test_the_identities_go_with_the_user(): void
    {
        $this->assertSame(1, MidaChannelIdentity::where('user_id', $this->ceo->id)->count());

        $this->ceo->delete();

        $this->assertSame(0, MidaChannelIdentity::where('user_id', $this->ceo->id)->count());
    }
}
