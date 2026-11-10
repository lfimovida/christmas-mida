<?php

namespace Tests\Feature\Mida;

use App\Models\MidaMeeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100683 — guarda: as recusas do callback do worker
 * (abort(response()->json(...)), um HttpResponseException) saem com o código
 * real com APP_DEBUG=false, como em produção. O worker conta com o 410 «a
 * reunião já não existe» para deixar de repetir o envio.
 *
 * Medido: já era assim antes da saída do HttpResponseException em
 * bootstrap/app.php, porque o Route::run do Laravel apanha o que o
 * controlador lança antes de chegar ao handler. Essa saída só muda o que é
 * lançado por middleware (o ThrottleRequests com ->response()). Este teste
 * fixa que a mudança não estraga estes códigos.
 */
final class MidaMeetCallbackRefusalStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
    }

    public function test_a_callback_for_a_meeting_that_no_longer_exists_gets_410(): void
    {
        $this->postJson(route('mida-meet.callback.state', (string) Str::uuid()), ['status' => 'live'], ['Authorization' => 'Bearer x'])
            ->assertStatus(410)
            ->assertExactJson(['error' => 'gone']);
    }

    public function test_a_callback_with_a_wrong_token_gets_401(): void
    {
        $owner = User::factory()->create();
        $meeting = MidaMeeting::create(['uuid' => (string) Str::uuid(), 'generation' => (string) Str::uuid(), 'title' => 'Teste', 'platform' => 'zoom', 'join_url' => 'https://zoom.us/j/1', 'variant' => 'web_gpu', 'requested_by' => $owner->id, 'status' => 'live', 'muted' => false, 'suggestions_enabled' => true, 'callback_token_hash' => hash('sha256', 'callback')]);

        $this->postJson(route('mida-meet.callback.state', $meeting->uuid), ['status' => 'live'], ['Authorization' => 'Bearer wrong'])
            ->assertStatus(401)
            ->assertExactJson(['error' => 'unauthorized']);
    }
}
