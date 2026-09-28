<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaConversation;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\Contracts\MidaStreamingProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A costura que entrega a navegação ao browser — nos DOIS transportes.
 *
 * Achado MEDIUM 4 da revisão da PR #347: apagar as duas linhas
 * `'navigation' => $assistant->navigation` do MidaController cortava o último
 * elo entre a ação validada no servidor e o `router.visit()` do widget — a
 * feature inteira passava a não fazer nada — e mesmo assim 121 testes ficavam
 * verdes. Toda a cobertura afirmava sobre `$reply->navigation` ao nível do
 * serviço; nenhuma sobre a carga que sai pelo HTTP.
 *
 * Estes dois testes são essa asserção. Usam o caminho do comando explícito
 * (MidaNavigation::explicitCommand), que resolve a navegação sem chamar o
 * modelo: o provider fica ligado só porque o MidaChatService o recebe no
 * construtor, e nunca é usado.
 *
 * NOTA: precisa de MySQL (as migrações são MySQL-only), como o MidaStreamTest.
 */
class MidaNavigationDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MidaConversation $conversation;

    private object $provider;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');

        config()->set('services.mida.enabled', true);

        $this->user = User::factory()->create(['email_verified_at' => now()]);
        $this->user->assignRole('Consultant');

        // O controlador está atrás do gate de visibilidade, cuja audiência por
        // omissão não inclui um Consultant.
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], [
            'value' => json_encode(['Consultant']),
            'type' => 'json',
        ]);

        $this->conversation = MidaConversation::create([
            'user_id' => $this->user->id,
            'title' => 'Nova conversa',
        ]);

        $provider = new class implements MidaStreamingProvider
        {
            public int $calls = 0;

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;

                return $this->stop();
            }

            public function chatStream(array $messages, array $tools, callable $onDelta): array
            {
                $this->calls++;
                $onDelta('Não conheço essa página.');

                return $this->stop();
            }

            private function stop(): array
            {
                return [
                    'content' => 'Não conheço essa página.', 'tool_calls' => [], 'finish_reason' => 'stop',
                    'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0,
                ];
            }
        };
        $this->provider = $provider;
        $this->app->instance(MidaStreamingProvider::class, $provider);
        $this->app->instance(MidaProvider::class, $provider);
    }

    public function test_the_json_endpoint_hands_the_browser_the_navigation_action(): void
    {
        $response = $this->actingAs($this->user)
            ->postJson("/web-api/mida/conversations/{$this->conversation->id}/messages", [
                'message' => 'abre o calendário',
            ]);

        $response->assertOk();
        $this->assertSame('/calendario', $response->json('message.navigation.url'));
        $this->assertSame('o calendário', $response->json('message.navigation.label'));
        $this->assertSame('A abrir o calendário…', $response->json('message.content'));
        $this->assertSame(0, $this->provider->calls, 'O comando explícito não passa pelo modelo.');
    }

    public function test_the_sse_done_event_hands_the_browser_the_navigation_action(): void
    {
        $response = $this->actingAs($this->user)
            ->post("/web-api/mida/conversations/{$this->conversation->id}/messages/stream", [
                'message' => 'abre o calendário',
            ]);

        $response->assertOk();

        $done = null;
        foreach (preg_split("/\n\n+/", trim($response->streamedContent())) as $frame) {
            if (str_contains($frame, 'event: done')) {
                foreach (explode("\n", $frame) as $line) {
                    if (str_starts_with($line, 'data: ')) {
                        $done = json_decode(substr($line, 6), true);
                    }
                }
            }
        }

        $this->assertIsArray($done, 'A stream tem de terminar num evento done.');
        $this->assertSame('/calendario', $done['navigation']['url'] ?? null);
        $this->assertSame('o calendário', $done['navigation']['label'] ?? null);
    }

    /**
     * Um turno sem navegação tem de levar a chave na mesma, a null: é assim que
     * o widget distingue «não navegues» de «o servidor esqueceu-se».
     */
    public function test_a_turn_without_a_navigation_still_carries_the_key_as_null(): void
    {
        $response = $this->actingAs($this->user)
            ->postJson("/web-api/mida/conversations/{$this->conversation->id}/messages", [
                'message' => 'abre a página dos unicórnios',
            ]);

        $response->assertOk();
        $response->assertJsonPath('message.navigation', null);
        $this->assertArrayHasKey('navigation', $response->json('message'));
        $this->assertSame(1, $this->provider->calls, 'Sem destino reconhecido, o turno é do modelo.');
    }
}
