<?php

namespace Tests\Feature\Mida;

use App\Models\EmailNotificationType;
use App\Models\GeneralSetting;
use App\Models\MidaMeeting;
use App\Models\MidaMeetingEvent;
use App\Models\User;
use App\Notifications\MidaMeetingMinutesNotification;
use App\Services\Mida\MidaNavigation;
use App\Services\MidaMeet\MeetingArtifacts;
use App\Support\MidaMeetingAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100512 (P1) — reuniões da Mida na plataforma: acesso (Definições Gerais,
 * só CEO por omissão), criação pelo worker, callbacks por token da reunião,
 * eventos, estados, ata por Email Settings, artefactos, duas reuniões em
 * simultâneo e a retenção.
 */
class MidaMeetingsTest extends TestCase
{
    use RefreshDatabase;

    private const WORKER = 'http://worker.test';

    private User $ceo;
    private User $consultant;
    private User $creditManager;
    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'SuperAdmin', 'Consultant', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        config([
            'services.mida_meet.worker_url' => self::WORKER,
            'services.mida_meet.worker_token' => 'worker-secret',
        ]);
        Storage::fake('local');

        $this->ceo = $this->person('CEO');
        $this->consultant = $this->person('Consultant');
        $this->creditManager = $this->person('CreditManager');
        $this->superAdmin = $this->person('SuperAdmin');
    }

    private function person(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * O worker falso, por método e caminho. `$artifacts` = kind => [corpo, tipo]
     * (o que não estiver aqui responde 404).
     */
    private function fakeWorker(array $artifacts = [], ?\Closure $create = null): void
    {
        $n = 0;
        $create ??= function () use (&$n) {
            $n++;

            return Http::response(['bot_id' => "bot-{$n}", 'avatar_url' => "https://worker.test/avatar/{$n}?t=x"], 201);
        };
        Http::fake(function (HttpRequest $r) use ($artifacts, $create) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if ($r->method() === 'POST' && $path === '/api/meetings') {
                return $create($r);
            }
            if ($r->method() === 'DELETE') {
                return Http::response(null, 204);
            }
            if (str_ends_with($path, '/actions')) {
                return Http::response(['ok' => true]);
            }
            if (preg_match('#/artifacts/(\w+)$#', $path, $m) && isset($artifacts[$m[1]])) {
                return Http::response($artifacts[$m[1]][0], 200, ['Content-Type' => $artifacts[$m[1]][1]]);
            }

            return Http::response('', 404);
        });
    }

    private function deletes(): \Illuminate\Support\Collection
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (HttpRequest $r) => $r->method() === 'DELETE')->values();
    }

    /** Cria a reunião pelo formulário e devolve [reunião, token que o worker recebeu]. */
    private function sendMida(User $user, string $title = 'Reunião de direção'): array
    {
        $this->actingAs($user)->post(route('mida-meetings.store'), [
            'title' => $title,
            'platform' => 'zoom',
            'join_url' => 'https://us02web.zoom.us/j/123456?pwd=segredo',
            'variant' => 'web_gpu',
            'suggestions_enabled' => true,
        ])->assertSessionHasNoErrors()->assertRedirect();

        // O POST ao worker corre depois da resposta (terminate): já correu aqui.
        $meeting = MidaMeeting::where('title', $title)->latest('id')->firstOrFail();
        $sent = collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->first(fn (HttpRequest $r) => $r->url() === self::WORKER . '/api/meetings' && $r['uuid'] === $meeting->uuid);
        $this->assertNotNull($sent, 'o worker não recebeu o pedido de criação');

        return [$meeting, $sent['callback_token']];
    }

    private function workerCalls(MidaMeeting $meeting, string $kind, array $body, ?string $token, ?string $delivery = null)
    {
        $headers = $token === null ? [] : ['Authorization' => 'Bearer ' . $token];
        if ($delivery !== null) {
            $headers['X-Mida-Meet-Delivery'] = "{$meeting->uuid}:{$delivery}";
        }

        // Cabeçalhos por pedido (não withHeaders, que ficaria para os seguintes).
        return $this->postJson("/api/mida-meet/{$meeting->uuid}/{$kind}", $body, $headers);
    }

    // ── acesso ──────────────────────────────────────────────────────────

    public function test_ceo_gets_in_by_default_and_sees_the_menu_item(): void
    {
        $this->assertSame(['CEO'], MidaMeetingAccess::roles());

        $this->actingAs($this->ceo)->get(route('mida-meetings.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Mida/Reunioes/Index')
                ->where('routeAccess.midaMeetings', true)
                ->where('workerConfigured', true));
    }

    public function test_consultant_and_superadmin_are_refused_and_get_no_menu_item(): void
    {
        foreach ([$this->consultant, $this->superAdmin] as $user) {
            $this->actingAs($user)->get(route('mida-meetings.index'))->assertForbidden();
            $this->actingAs($user)->get(route('homepage'))
                ->assertInertia(fn (Assert $page) => $page->where('routeAccess.midaMeetings', false));
        }
    }

    public function test_the_setting_adds_a_role_and_mida_navigation_follows_it(): void
    {
        $navigation = app(MidaNavigation::class);
        $this->assertFalse($navigation->resolve(['destination' => 'mida_meetings'], $this->creditManager)['ok']);
        $this->assertSame('/mida/reunioes', $navigation->resolve(['destination' => 'mida_meetings'], $this->ceo)['navigation']['url']);

        // Pelo ecrã de Definições Gerais, como o CEO o faz.
        $this->actingAs($this->ceo)->put(route('admin.general-settings.update'), [
            'cc_upload_mandatory' => true,
            'cc_upload_mandatory_funding' => false,
            'life_quote_itp60' => true,
            'life_quote_doencas_graves' => true,
            'life_quote_update_capital' => true,
            'mida_visible_roles' => ['CEO'],
            'mida_meetings_access_roles' => ['CEO', 'CreditManager', 'CargoInventado'],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['CEO', 'CreditManager'], MidaMeetingAccess::roles());
        $this->actingAs($this->creditManager)->get(route('mida-meetings.index'))->assertOk();
        $this->assertTrue($navigation->resolve(['destination' => 'mida_meetings'], $this->creditManager)['ok']);
        $this->actingAs($this->consultant)->get(route('mida-meetings.index'))->assertForbidden();
    }

    public function test_an_empty_list_closes_the_panel_to_everyone(): void
    {
        GeneralSetting::updateOrCreate(['key' => MidaMeetingAccess::SETTING_KEY], ['value' => '[]', 'type' => 'json']);

        $this->actingAs($this->ceo)->get(route('mida-meetings.index'))->assertForbidden();
    }

    public function test_an_allowed_role_sees_only_its_own_meetings_and_the_ceo_sees_all(): void
    {
        GeneralSetting::updateOrCreate(['key' => MidaMeetingAccess::SETTING_KEY], ['value' => json_encode(['CEO', 'CreditManager']), 'type' => 'json']);
        $this->fakeWorker();
        [$ceoMeeting] = $this->sendMida($this->ceo, 'Reunião da administração');
        [$own] = $this->sendMida($this->creditManager, 'Reunião da gestora');

        $this->actingAs($this->creditManager)->get(route('mida-meetings.show', $ceoMeeting->uuid))->assertForbidden();
        $this->actingAs($this->creditManager)->get(route('mida-meetings.state', $ceoMeeting->uuid))->assertForbidden();
        $this->actingAs($this->creditManager)->post(route('mida-meetings.action', $ceoMeeting->uuid), ['action' => 'leave'])->assertForbidden();
        $this->actingAs($this->creditManager)->get(route('mida-meetings.artifact', [$ceoMeeting->uuid, 'minutes']))->assertForbidden();
        $this->actingAs($this->creditManager)->get(route('mida-meetings.show', $own->uuid))->assertOk();
        $this->actingAs($this->creditManager)->get(route('mida-meetings.index'))
            ->assertInertia(fn (Assert $page) => $page->has('live', 1)->where('live.0.title', 'Reunião da gestora'));

        $this->actingAs($this->ceo)->get(route('mida-meetings.show', $own->uuid))->assertOk();
        $this->actingAs($this->ceo)->get(route('mida-meetings.index'))
            ->assertInertia(fn (Assert $page) => $page->has('live', 2));
    }

    // ── criação ─────────────────────────────────────────────────────────

    public function test_creating_a_meeting_calls_the_worker_and_stores_only_the_token_hash(): void
    {
        $this->fakeWorker();
        [$meeting, $token] = $this->sendMida($this->ceo);

        $this->assertSame(64, strlen($token), 'token = 32 bytes aleatórios em hex');
        $this->assertSame(hash('sha256', $token), $meeting->callback_token_hash);
        $this->assertSame('bot-1', $meeting->bot_id);
        $this->assertSame(MidaMeeting::STATUS_JOINING, $meeting->status);
        // Com o bot criado, a plataforma fica só com o hash.
        $this->assertNull($meeting->callback_token_pending);
        $this->assertNull(\DB::table('mida_meetings')->where('id', $meeting->id)->value('callback_token_pending'));
        $this->assertSame($this->ceo->id, $meeting->requested_by);

        // O link fica cifrado na base de dados.
        $raw = \DB::table('mida_meetings')->where('id', $meeting->id)->value('join_url');
        $this->assertStringNotContainsString('segredo', $raw);
        $this->assertSame('https://us02web.zoom.us/j/123456?pwd=segredo', $meeting->join_url);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::WORKER . '/api/meetings'
            && $r->hasHeader('Authorization', 'Bearer worker-secret')
            && $r['variant'] === 'web_gpu'
            && $r['language'] === 'pt-PT'
            && $r['callback_url'] === url("/api/mida-meet/{$meeting->uuid}")
            && $r['options'] === ['proactive_chat' => true, 'mute' => false]);
    }

    public function test_without_a_worker_url_creation_is_refused(): void
    {
        config(['services.mida_meet.worker_url' => '']);
        Http::fake();

        $this->actingAs($this->ceo)->get(route('mida-meetings.index'))
            ->assertInertia(fn (Assert $page) => $page->where('workerConfigured', false));
        $this->actingAs($this->ceo)->post(route('mida-meetings.store'), [
            'title' => 'X', 'platform' => 'zoom', 'join_url' => 'https://zoom.us/j/1', 'variant' => 'web_gpu',
        ])->assertSessionHasErrors('join_url');

        $this->assertSame(0, MidaMeeting::count());
        Http::assertNothingSent();
    }

    public function test_a_link_from_another_host_is_refused(): void
    {
        $this->fakeWorker();
        $this->actingAs($this->ceo)->post(route('mida-meetings.store'), [
            'title' => 'X', 'platform' => 'zoom', 'join_url' => 'https://zoom.us.evil.example/j/1', 'variant' => 'web_gpu',
        ])->assertSessionHasErrors('join_url');
        $this->actingAs($this->ceo)->post(route('mida-meetings.store'), [
            'title' => 'X', 'platform' => 'teams', 'join_url' => 'https://meet.google.com/abc-defg-hij', 'variant' => 'web_4_core',
        ])->assertSessionHasErrors('join_url');

        $this->assertSame(0, MidaMeeting::count());
    }

    public function test_a_recall_refusal_marks_the_meeting_failed_without_retrying(): void
    {
        $this->fakeWorker([], fn () => Http::response(['error' => 'recall down'], 502));

        $this->actingAs($this->ceo)->post(route('mida-meetings.store'), [
            'title' => 'Falha', 'platform' => 'meet', 'join_url' => 'https://meet.google.com/abc-defg-hij', 'variant' => 'web_4_core',
        ])->assertRedirect()->assertSessionHas('success');

        $meeting = MidaMeeting::firstOrFail();
        $this->assertSame(MidaMeeting::STATUS_FAILED, $meeting->status);
        $this->assertNotNull($meeting->ended_at);
        $this->assertNull($meeting->callback_token_pending);
        $this->assertSame('error', $meeting->events()->first()->kind);

        $this->travel(2)->minutes();
        $this->artisan('mida-meetings:sync --creates')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_a_202_or_an_unavailable_worker_is_asked_again_with_the_same_uuid_and_token(): void
    {
        $calls = 0;
        $this->fakeWorker([], function () use (&$calls) {
            $calls++;
            // 1.ª: a Recall ainda está a criar o bot; 2.ª: 503; 3.ª: o bot existe.
            return match ($calls) {
                1 => Http::response(['status' => 'joining', 'bot_id' => null], 202),
                2 => Http::response('', 503),
                default => Http::response(['bot_id' => 'bot-ok', 'avatar_url' => 'https://worker.test/a'], 200),
            };
        });

        [$meeting, $token] = $this->sendMida($this->ceo, 'Lenta');
        $meeting->refresh();
        $this->assertSame(1, $calls);
        $this->assertSame(MidaMeeting::STATUS_JOINING, $meeting->status);
        $this->assertNull($meeting->bot_id);
        $this->assertSame($token, $meeting->callback_token_pending, 'pendente: o token fica (cifrado) para o próximo pedido');

        // Acabado de pedir: o agendador ainda não repete.
        $this->artisan('mida-meetings:sync --creates')->assertSuccessful();
        $this->assertSame(1, $calls);

        $this->travel(1)->minutes();
        $this->artisan('mida-meetings:sync --creates')->assertSuccessful();
        $this->assertSame(2, $calls);
        $this->assertSame(MidaMeeting::STATUS_JOINING, $meeting->fresh()->status);

        $this->travel(1)->minutes();
        $this->artisan('mida-meetings:sync --creates')->assertSuccessful();
        $this->assertSame(3, $calls);
        $meeting->refresh();
        $this->assertSame('bot-ok', $meeting->bot_id);
        $this->assertNull($meeting->callback_token_pending);

        $bodies = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::WORKER . '/api/meetings');
        $this->assertCount(3, $bodies);
        $this->assertSame(["{$meeting->uuid}|{$token}"], $bodies->map(fn ($r) => $r['uuid'] . '|' . $r['callback_token'])->unique()->values()->all());

        // Com o bot criado, nada mais a repetir.
        $this->travel(1)->minutes();
        $this->artisan('mida-meetings:sync --creates')->assertSuccessful();
        $this->assertSame(3, $calls);
    }

    public function test_the_platform_gives_up_when_recall_never_creates_the_bot(): void
    {
        $this->fakeWorker([], fn () => Http::response(['status' => 'joining', 'bot_id' => null], 202));
        [$meeting] = $this->sendMida($this->ceo, 'Sem capacidade');

        $this->travel(16)->minutes();
        $this->artisan('mida-meetings:sync --creates')->assertSuccessful();

        $meeting->refresh();
        $this->assertSame(MidaMeeting::STATUS_FAILED, $meeting->status);
        $this->assertNull($meeting->callback_token_pending);
    }

    // ── callbacks ───────────────────────────────────────────────────────

    public function test_callbacks_reject_a_missing_or_wrong_token(): void
    {
        $this->fakeWorker();
        [$meeting] = $this->sendMida($this->ceo);
        $event = [['at' => now()->toIso8601String(), 'kind' => 'transcript', 'text' => 'olá']];

        $this->workerCalls($meeting, 'events', $event, null)->assertStatus(401);
        $this->workerCalls($meeting, 'events', $event, 'worker-secret')->assertStatus(401);
        $this->workerCalls($meeting, 'state', ['status' => 'live'], str_repeat('a', 64))->assertStatus(401);
        $this->workerCalls($meeting, 'minutes', ['minutes_text' => 'x'], 'errado')->assertStatus(401);
        // Uma reunião que não existe (apagada à mão): 410, e o worker descarta.
        $this->postJson('/api/mida-meet/' . Str::uuid() . '/events', $event, ['Authorization' => 'Bearer x'])->assertStatus(410);

        $this->assertSame(0, MidaMeetingEvent::count());
        $this->assertSame(MidaMeeting::STATUS_JOINING, $meeting->fresh()->status);
    }

    public function test_events_are_appended_in_batches(): void
    {
        $this->fakeWorker();
        [$meeting, $token] = $this->sendMida($this->ceo);

        // O formato do worker: {uuid, events: [...]}, com seq e campos a mais.
        $this->workerCalls($meeting, 'events', ['uuid' => $meeting->uuid, 'events' => [
            ['seq' => 1, 'at' => '2026-10-09T10:00:00.120Z', 'kind' => 'transcript', 'speaker' => 'André', 'text' => 'Mida, qual é o prazo?', 'confidence' => 0.91, 'rel' => 12.5],
            ['seq' => 2, 'at' => '2026-10-09T10:00:02.500Z', 'kind' => 'mida_said', 'channel' => 'voice', 'text' => 'Trinta dias.'],
        ]], $token, 'd-1')->assertOk()->assertJson(['stored' => 2]);
        $this->workerCalls($meeting, 'events', ['events' => [
            ['seq' => 3, 'at' => '2026-10-09T10:00:05Z', 'kind' => 'decision', 'decision' => 'answer', 'text' => 'responder', 'confidence' => 0.88],
        ]], $token, 'd-2')->assertOk();

        $this->assertSame(['transcript', 'mida_said', 'decision'], $meeting->events()->orderBy('id')->pluck('kind')->all());
        $this->assertSame('André', $meeting->events()->first()->speaker);
        // A hora do worker (UTC) lida de volta é a mesma hora.
        $this->assertSame('2026-10-09T10:00:00Z', $meeting->events()->where('seq', 1)->first()->at->utc()->format('Y-m-d\TH:i:s\Z'));
        $this->assertSame('[answer] responder', $meeting->events()->where('seq', 3)->value('text'));

        // O worker repete a entrega (mesmo X-Mida-Meet-Delivery): 200, nada novo.
        $this->workerCalls($meeting, 'events', ['events' => [
            ['seq' => 3, 'at' => '2026-10-09T10:00:05Z', 'kind' => 'decision', 'text' => 'responder'],
        ]], $token, 'd-2')->assertOk()->assertJson(['duplicate' => true]);
        // E, sem a marca da entrega, um seq repetido também não duplica; um
        // tipo novo é tolerado (um 4xx bloquearia a fila do worker).
        $this->workerCalls($meeting, 'events', ['events' => [
            ['seq' => 2, 'at' => '2026-10-09T10:00:02.500Z', 'kind' => 'mida_said', 'text' => 'Trinta dias.'],
            ['seq' => 4, 'at' => '2026-10-09T10:00:06Z', 'kind' => 'kind-novo', 'text' => 'tolerado'],
        ]], $token, 'd-3')->assertOk()->assertJson(['stored' => 1]);
        $this->assertSame([1, 2, 3, 4], $meeting->events()->orderBy('seq')->pluck('seq')->all());

        // Um corpo sem lista de eventos é inválido.
        $this->workerCalls($meeting, 'events', ['events' => 'x'], $token)->assertStatus(422);

        // O ecrã recebe só o que ainda não tem.
        $first = $meeting->events()->orderBy('id')->first();
        $this->actingAs($this->ceo)->getJson(route('mida-meetings.state', $meeting->uuid) . '?after=' . $first->id)
            ->assertOk()
            ->assertJsonCount(3, 'events')
            ->assertJsonPath('events.1.kind', 'decision');
    }

    public function test_state_transitions_move_forward_only(): void
    {
        $this->fakeWorker();
        [$meeting, $token] = $this->sendMida($this->ceo);

        $this->workerCalls($meeting, 'state', ['status' => 'joining', 'bot_id' => 'bot-1'], $token)->assertOk();
        $this->workerCalls($meeting, 'state', [
            'status' => 'live', 'started_at' => '2026-10-09T10:00:00Z', 'participants' => ['André', 'Francisco'],
            'usage' => ['recall_seconds' => 60, 'variant' => 'web_gpu', 'stt_seconds' => 55, 'tts_chars' => 120, 'llm_tokens' => 900, 'estimated' => ['recall_seconds']],
            'recall_status' => 'in_call_recording', 'error' => null,
        ], $token)->assertOk();

        $meeting->refresh();
        $this->assertSame('live', $meeting->status);
        $this->assertSame(['André', 'Francisco'], $meeting->participants);
        $this->assertSame(900, (int) $meeting->usage['llm_tokens']);
        $this->assertSame(['recall_seconds'], $meeting->usage['estimated']);
        $this->assertNotNull($meeting->started_at);

        $this->workerCalls($meeting, 'state', ['status' => 'ended', 'ended_at' => '2026-10-09T11:28:00Z'], $token)->assertOk();
        $meeting->refresh();
        $this->assertSame('ended', $meeting->status);
        $this->assertSame('2026-10-09 11:28:00', $meeting->ended_at->utc()->format('Y-m-d H:i:s'));

        // Um `live` atrasado não reabre a reunião.
        $this->workerCalls($meeting, 'state', ['status' => 'live'], $token)->assertStatus(409);
        $this->assertSame('ended', $meeting->fresh()->status);
        // E o painel deixa de aceitar comandos.
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'mute'])
            ->assertSessionHas('error');
    }

    public function test_ending_a_meeting_copies_the_artifacts_to_the_platform_disk(): void
    {
        Notification::fake();
        $this->fakeWorker([
            'recording' => ['MP4DATA', 'video/mp4'],
            'transcript' => ['{"words":[]}', 'application/json'],
        ]);
        [$meeting, $token] = $this->sendMida($this->ceo);

        $this->workerCalls($meeting, 'state', ['status' => 'ended'], $token)->assertOk();
        // Copiado, mas sem ata ainda: o worker NÃO é libertado.
        $this->assertCount(0, $this->deletes());

        $meeting->refresh();
        $this->assertSame("mida-meetings/{$meeting->uuid}/recording.mp4", $meeting->recording_path);
        $this->assertSame("mida-meetings/{$meeting->uuid}/transcript.json", $meeting->transcript_path);
        Storage::disk('local')->assertExists($meeting->recording_path);
        $this->assertSame('MP4DATA', Storage::disk('local')->get($meeting->recording_path));

        // O download vem da cópia da plataforma.
        $response = $this->actingAs($this->ceo)->get(route('mida-meetings.artifact', [$meeting->uuid, 'transcript']));
        $response->assertOk();
        $this->assertSame('{"words":[]}', $response->streamedContent());

        // A ata chega: tudo copiado → DELETE /api/meetings/{uuid}, uma vez.
        $this->workerCalls($meeting, 'minutes', ['minutes_text' => 'Ata.'], $token)->assertOk();
        $this->assertCount(1, $this->deletes());
        $this->assertSame(self::WORKER . "/api/meetings/{$meeting->uuid}", $this->deletes()->first()->url());
        $this->assertNotNull($meeting->fresh()->worker_released_at);

        $this->travel(20)->minutes();
        $this->artisan('mida-meetings:sync --copies')->assertSuccessful();
        $this->assertCount(1, $this->deletes());
    }

    public function test_a_missing_recording_keeps_the_worker_files_until_the_grace_period_ends(): void
    {
        Notification::fake();
        $this->fakeWorker(['transcript' => ['texto', 'text/plain']]);
        [$meeting, $token] = $this->sendMida($this->ceo);

        $this->workerCalls($meeting, 'state', ['status' => 'ended'], $token)->assertOk();
        $this->workerCalls($meeting, 'minutes', ['minutes_text' => 'Ata.'], $token)->assertOk();

        // A gravação ainda não existe no worker (404): pode estar a caminho.
        $this->assertNull($meeting->fresh()->recording_path);
        $this->assertNotNull($meeting->fresh()->transcript_path);
        $this->assertCount(0, $this->deletes());

        // Passado o prazo de graça, um 404 quer dizer «não há»: liberta.
        $this->travel(MeetingArtifacts::ARTIFACT_GRACE_HOURS + 1)->hours();
        $this->artisan('mida-meetings:sync --copies')->assertSuccessful();
        $this->assertCount(1, $this->deletes());
    }

    public function test_a_recreated_session_adds_its_usage_and_replaces_the_minutes(): void
    {
        Notification::fake();
        $this->fakeWorker();
        [$meeting, $token] = $this->sendMida($this->ceo);
        $usage = fn (array $u) => $u + ['variant' => 'web_gpu', 'estimated' => ['recall_seconds']];

        // Sessão 1: cresce e falha.
        $this->workerCalls($meeting, 'state', ['status' => 'live', 'usage' => $usage(['recall_seconds' => 60, 'stt_seconds' => 50, 'tts_chars' => 100, 'llm_tokens' => 1000])], $token)->assertOk();
        $this->workerCalls($meeting, 'state', ['status' => 'failed', 'error' => 'Recall fatal', 'usage' => $usage(['recall_seconds' => 120, 'stt_seconds' => 110, 'tts_chars' => 300, 'llm_tokens' => 2500])], $token)->assertOk();
        $this->assertSame('failed', $meeting->fresh()->status);
        $this->assertSame('Recall fatal', $meeting->events()->where('kind', 'error')->value('text'));

        // Sessão 2 (mesmo uuid): o worker recomeça a contar do zero, sem `session`.
        $this->workerCalls($meeting, 'state', ['status' => 'joining', 'usage' => $usage(['recall_seconds' => 0, 'stt_seconds' => 0, 'tts_chars' => 0, 'llm_tokens' => 0])], $token)->assertOk();
        $meeting->refresh();
        $this->assertSame('joining', $meeting->status);
        $this->assertNull($meeting->ended_at);
        $this->workerCalls($meeting, 'state', ['status' => 'live', 'usage' => $usage(['recall_seconds' => 30, 'stt_seconds' => 20, 'tts_chars' => 40, 'llm_tokens' => 500])], $token)->assertOk();
        $this->workerCalls($meeting, 'state', ['status' => 'ended', 'usage' => $usage(['recall_seconds' => 90, 'stt_seconds' => 80, 'tts_chars' => 60, 'llm_tokens' => 700])], $token)->assertOk();

        $u = $meeting->fresh()->usage;
        $this->assertSame([210, 190, 360, 3200], [$u['recall_seconds'], $u['stt_seconds'], $u['tts_chars'], $u['llm_tokens']]);
        $this->assertCount(2, $u['sessions']);

        // Com `session` explícita, a mudança de sessão conta mesmo sem descer.
        $merged = MidaMeeting::mergeUsage(
            ['sessions' => [['session' => 'a', 'llm_tokens' => 10]]],
            ['session' => 'b', 'llm_tokens' => 50, 'estimated' => []]
        );
        $this->assertSame(60, $merged['llm_tokens']);
        $merged = MidaMeeting::mergeUsage($merged, ['session' => 'b', 'llm_tokens' => 70, 'estimated' => []]);
        $this->assertSame(80, $merged['llm_tokens']);

        // A ata é a da última sessão.
        $this->workerCalls($meeting, 'minutes', ['minutes_text' => 'Ata da sessão 2'], $token)->assertOk()->assertJson(['emailed' => true]);
        $this->assertSame('Ata da sessão 2', $meeting->fresh()->minutes);
    }

    // ── ata ─────────────────────────────────────────────────────────────

    public function test_minutes_send_exactly_one_email_through_email_settings(): void
    {
        Notification::fake();
        $this->fakeWorker();
        [$meeting, $token] = $this->sendMida($this->ceo);

        $body = ['uuid' => $meeting->uuid, 'transcript_ready' => true, 'source' => 'recall', 'minutes_text' => "# Ata da reunião\nPonto 1.",
            'summary' => 'Resumo', 'decisions' => ['Aprovar X'], 'tasks' => [['text' => 'enviar Y', 'owner' => 'André', 'due' => '2026-10-15']],
            'open_questions' => [], 'blocks' => 6, 'generated_at' => '2026-10-09T12:00:00Z'];
        $this->workerCalls($meeting, 'minutes', $body, $token, 'm-1')->assertOk()->assertJson(['emailed' => true]);
        // O worker repete a entrega (timeout): 200 e nenhum segundo email.
        $this->workerCalls($meeting, 'minutes', $body, $token, 'm-1')->assertOk()->assertJson(['duplicate' => true]);
        // Nem com outra marca de entrega.
        $this->workerCalls($meeting, 'minutes', $body, $token, 'm-2')->assertOk()->assertJson(['emailed' => false]);

        Notification::assertSentToTimes($this->ceo, MidaMeetingMinutesNotification::class, 1);
        Notification::assertSentTo($this->ceo, MidaMeetingMinutesNotification::class,
            fn ($n, $channels) => $channels === ['mail'] && str_contains($n->logData()['minutes'], 'Aprovar X'));
        Notification::assertNotSentTo($this->consultant, MidaMeetingMinutesNotification::class);

        $meeting->refresh();
        $this->assertStringContainsString("Decisões\n- Aprovar X", $meeting->minutes);
        $this->assertStringContainsString("Tarefas\n- enviar Y — responsável: André — prazo: 2026-10-15", $meeting->minutes);
    }

    public function test_no_email_when_the_type_is_disabled_in_email_settings(): void
    {
        Notification::fake();
        $type = EmailNotificationType::where('key', 'mida_meeting_minutes')->firstOrFail();
        $this->assertTrue((bool) $type->setting->is_enabled, 'nasce ligado (decisão do card)');
        $this->assertSame('requested_by', $type->setting->user_related_field);
        $type->setting->update(['is_enabled' => false]);

        $this->fakeWorker();
        [$meeting, $token] = $this->sendMida($this->ceo);
        $this->workerCalls($meeting, 'minutes', ['minutes_text' => 'Ata.'], $token)->assertOk();

        Notification::assertNothingSent();
        $this->assertSame('Ata.', $meeting->fresh()->minutes);
    }

    // ── duas Midas em simultâneo ────────────────────────────────────────

    public function test_two_simultaneous_meetings_keep_events_state_and_minutes_apart(): void
    {
        Notification::fake();
        $this->fakeWorker();
        [$a, $tokenA] = $this->sendMida($this->ceo, 'Reunião A');
        [$b, $tokenB] = $this->sendMida($this->ceo, 'Reunião B');
        $this->assertNotSame($tokenA, $tokenB);

        // Replay intercalado, como dois workers a falar ao mesmo tempo.
        foreach (range(1, 5) as $i) {
            $this->workerCalls($a, 'events', [['at' => now()->toIso8601String(), 'kind' => 'transcript', 'text' => "A{$i}"]], $tokenA)->assertOk();
            $this->workerCalls($b, 'events', [['at' => now()->toIso8601String(), 'kind' => 'transcript', 'text' => "B{$i}"]], $tokenB)->assertOk();
        }
        // O token de A não escreve em B.
        $this->workerCalls($b, 'events', [['at' => now()->toIso8601String(), 'kind' => 'transcript', 'text' => 'intruso']], $tokenA)->assertStatus(401);
        $this->workerCalls($b, 'state', ['status' => 'ended'], $tokenA)->assertStatus(401);

        $this->workerCalls($a, 'state', ['status' => 'live'], $tokenA)->assertOk();
        $this->workerCalls($b, 'state', ['status' => 'live'], $tokenB)->assertOk();

        // Silenciar A não silencia B.
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $a->uuid), ['action' => 'mute'])->assertSessionHas('success');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::WORKER . "/api/meetings/{$a->uuid}/actions" && $r['action'] === 'mute');
        Http::assertNotSent(fn (HttpRequest $r) => $r->url() === self::WORKER . "/api/meetings/{$b->uuid}/actions");

        $this->workerCalls($a, 'minutes', ['minutes_text' => 'Ata de A'], $tokenA)->assertOk();

        $this->assertSame(['A1', 'A2', 'A3', 'A4', 'A5'], $a->events()->orderBy('id')->pluck('text')->all());
        $this->assertSame(['B1', 'B2', 'B3', 'B4', 'B5'], $b->events()->orderBy('id')->pluck('text')->all());
        $this->assertTrue($a->fresh()->muted);
        $this->assertFalse($b->fresh()->muted);
        $this->assertSame('Ata de A', $a->fresh()->minutes);
        $this->assertNull($b->fresh()->minutes);

        $this->actingAs($this->ceo)->getJson(route('mida-meetings.state', $b->uuid))
            ->assertJsonCount(5, 'events')
            ->assertJsonPath('meeting.muted', false);
    }

    // ── comandos ────────────────────────────────────────────────────────

    public function test_say_and_simulate_need_text_and_reach_the_worker(): void
    {
        $this->fakeWorker();
        [$meeting] = $this->sendMida($this->ceo);

        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'say'])
            ->assertSessionHasErrors('text');
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'simulate', 'text' => 'Mida, qual é a taxa?'])
            ->assertSessionHas('success');
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'suggestions_off'])
            ->assertSessionHas('success');

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), "/api/meetings/{$meeting->uuid}/actions")
            && $r['action'] === 'simulate' && $r['text'] === 'Mida, qual é a taxa?');
        $this->assertFalse($meeting->fresh()->suggestions_enabled);
    }

    // ── retenção ────────────────────────────────────────────────────────

    private function endedMeeting(int $daysAgo, array $extra = []): MidaMeeting
    {
        $uuid = (string) Str::uuid();
        Storage::disk('local')->put("mida-meetings/{$uuid}/recording.mp4", 'mp4');
        Storage::disk('local')->put("mida-meetings/{$uuid}/transcript.txt", 'texto');

        $meeting = new MidaMeeting(array_merge([
            'uuid' => $uuid,
            'title' => "Fim há {$daysAgo} dias",
            'platform' => 'zoom',
            'join_url' => 'https://zoom.us/j/1?pwd=x',
            'variant' => 'web_gpu',
            'requested_by' => $this->ceo->id,
            'status' => MidaMeeting::STATUS_ENDED,
            'ended_at' => now()->subDays($daysAgo),
            'minutes' => 'Ata',
            'recording_path' => "mida-meetings/{$uuid}/recording.mp4",
            'transcript_path' => "mida-meetings/{$uuid}/transcript.txt",
        ], $extra));
        $meeting->issueCallbackToken();
        $meeting->save();
        MidaMeetingEvent::create(['meeting_id' => $meeting->id, 'at' => now()->subDays($daysAgo), 'kind' => 'transcript', 'text' => 'olá']);

        return $meeting;
    }

    public function test_the_purge_command_respects_each_retention(): void
    {
        $fresh = $this->endedMeeting(5);
        $month = $this->endedMeeting(31);
        $quarter = $this->endedMeeting(91);
        $expired = $this->endedMeeting(800);
        $live = $this->endedMeeting(400, ['status' => MidaMeeting::STATUS_LIVE, 'ended_at' => null]);

        $this->artisan('mida-meetings:purge')->assertSuccessful();

        // 5 dias: tudo fica.
        $fresh->refresh();
        $this->assertNotNull($fresh->recording_path);
        Storage::disk('local')->assertExists($fresh->recording_path);
        $this->assertSame(1, $fresh->events()->count());

        // 31 dias: a gravação sai, a transcrição e os eventos ficam.
        $month->refresh();
        $this->assertNull($month->recording_path);
        Storage::disk('local')->assertMissing("mida-meetings/{$month->uuid}/recording.mp4");
        Storage::disk('local')->assertExists($month->transcript_path);
        $this->assertSame(1, $month->events()->count());
        $this->assertNotNull($month->join_url);

        // 91 dias: transcrição, eventos e o link saem; a ata fica.
        $quarter->refresh();
        $this->assertNull($quarter->transcript_path);
        $this->assertNull($quarter->join_url);
        Storage::disk('local')->assertMissing("mida-meetings/{$quarter->uuid}/transcript.txt");
        $this->assertSame(0, $quarter->events()->count());
        $this->assertSame('Ata', $quarter->minutes);

        // A ata não tem prazo (André, 09/10): passados mais de 2 anos, a
        // reunião e a ata continuam lá; só os ficheiros e os eventos saíram.
        $expired->refresh();
        $this->assertSame('Ata', $expired->minutes);
        $this->assertNull($expired->recording_path);
        $this->assertNull($expired->transcript_path);
        $this->assertSame(0, $expired->events()->count());

        // Uma reunião que não terminou nunca perde nada.
        $live->refresh();
        $this->assertNotNull($live->recording_path);
        $this->assertSame(1, $live->events()->count());
    }

    public function test_the_purge_and_the_sync_are_scheduled(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $find = fn (string $cmd) => $events->filter(fn ($e) => str_contains((string) $e->command, $cmd))->values();

        $this->assertCount(1, $find('mida-meetings:purge'));
        $this->assertSame('40 6 * * *', $find('mida-meetings:purge')->first()->expression);
        $this->assertSame('* * * * *', $find('mida-meetings:sync --creates')->first()->expression);
        $this->assertSame('*/15 * * * *', $find('mida-meetings:sync --copies')->first()->expression);
    }
}
