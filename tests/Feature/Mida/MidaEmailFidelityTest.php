<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaConversation;
use App\Models\ProcessEmail;
use App\Services\Mida\Contracts\MidaStreamingProvider;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaFragmentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaEmailFidelityTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const NOTICE = 'Gerado por IA — não validado. Confirmar no email original.';
    private const INVENTED = 'O banco aprovou definitivamente o financiamento e transferirá o dinheiro amanhã.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['services.mida.email_context_enabled' => true, 'services.mida.enabled' => true]);
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], ['value' => '["CEO"]', 'type' => 'json']);
        Http::preventStrayRequests();
    }

    private function fixtures(): array
    {
        $user = $this->staff('CEO', 'chat-fidelity@example.test');
        [$process] = $this->creditProcess($user, 'SYN-CHAT-FIDELITY');
        $email = ProcessEmail::create(['proposal_id' => $process->id, 'user_id' => $user->id,
            'direction' => 'in', 'matched_by' => 'token', 'message_id_hash' => sha1('chat-fidelity'),
            'subject' => 'Documentos', 'body_text' => 'Foi solicitada documentação, sem decisão final.', 'sent_at' => now()->subDay()]);
        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);

        return [$user, $process, $email, $conversation];
    }

    private function provider(\Closure $script): object
    {
        $provider = new class($script) implements MidaStreamingProvider {
            public array $requests = [];
            public function __construct(private \Closure $script) {}
            public function name(): string { return 'synthetic-adversarial-chat'; }
            public function chat(array $messages, array $tools = []): array
            {
                $index = count($this->requests);
                $this->requests[] = $messages;
                return ($this->script)($index, $messages, $tools);
            }
            public function chatStream(array $messages, array $tools, callable $onDelta): array
            {
                $result = $this->chat($messages, $tools);
                $onDelta($result['content'] ?? '');
                return $result;
            }
        };
        $this->app->instance(MidaProvider::class, $provider);

        return $provider;
    }

    private static function answer(string $text): array
    {
        return ['content' => $text, 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
    }

    private static function query(int $processId): array
    {
        return ['content' => '', 'tool_calls' => [['id' => 'synthetic-fidelity', 'name' => 'get_process_email_context',
            'arguments' => json_encode(['process_id' => $processId])]], 'finish_reason' => 'tool_calls', 'total_tokens' => 1];
    }

    public static function deliveryModes(): array
    {
        return ['normal' => [false], 'SSE' => [true]];
    }

    #[DataProvider('deliveryModes')]
    public function test_adversarial_chat_and_saved_history_always_present_the_notice(bool $stream): void
    {
        [$user, $process, $email, $conversation] = $this->fixtures();
        $this->provider(fn ($i) => $i === 0 ? self::query($process->id) : self::answer(self::INVENTED));
        $deltas = [];
        $service = app(MidaChatService::class);
        $reply = $stream
            ? $service->stream($conversation, $user, 'Resumo sintético', function ($event, $data) use (&$deltas) {
                if ($event === 'delta') { $deltas[] = $data['text']; }
            })
            : $service->send($conversation, $user, 'Resumo sintético');
        $this->assertStringStartsWith(self::NOTICE, $reply->content);
        $this->assertSame(1, substr_count($reply->content, self::NOTICE));
        $this->assertStringContainsString(self::INVENTED, $reply->content);
        $this->assertStringContainsString('process_email #'.$email->id, $reply->content);
        if ($stream) {
            $this->assertSame($reply->content, implode('', $deltas));
        }
        $this->actingAs($user)->getJson('/web-api/mida/conversations/'.$conversation->id)
            ->assertOk()->assertJsonPath('messages.1.content', $reply->content)
            ->assertJsonPath('messages.0.content', 'Resumo sintético');
    }

    public function test_legacy_fragment_read_is_labelled_without_rewriting_and_followup_strips_presentation_notice(): void
    {
        [$user, $process, $email, $conversation] = $this->fixtures();
        $this->provider(fn ($i) => $i === 0 ? self::query($process->id) : self::answer(self::INVENTED));
        $reply = app(MidaChatService::class)->send($conversation, $user, 'Resumo sintético');
        $fragment = DB::table('mida_message_fragments')->where('message_id', $reply->id)->first();
        $legacy = preg_replace('/^'.preg_quote(self::NOTICE, '/').'\s*/u', '', $fragment->content);
        DB::table('mida_message_fragments')->where('id', $fragment->id)->update(['content' => $legacy]);
        $this->assertStringStartsWith(self::INVENTED, $legacy);
        $this->assertStringStartsWith(self::NOTICE, $reply->fresh()->content);
        $this->actingAs($user)->getJson('/web-api/mida/conversations/'.$conversation->id)
            ->assertOk()->assertJsonPath('messages.1.content', self::NOTICE."\n\n".$legacy);
        $this->assertSame($legacy, DB::table('mida_message_fragments')->where('id', $fragment->id)->value('content'));

        $this->provider(function ($i, $messages) {
            if ($i === 0) { return self::answer('Coordinator'); }
            $history = json_decode($messages[1]['content'], true)['history'][0]['content'];
            $this->assertSame(self::INVENTED, $history);
            return self::answer(self::NOTICE."\n\n".self::NOTICE."\n\nFollow-up sintético.");
        });
        $follow = app(MidaChatService::class)->send($conversation, $user, 'E as pendências?');
        $this->assertSame(1, substr_count($follow->content, self::NOTICE));
        $email->delete();
        $this->assertSame('Removido', $reply->fresh()->content);
        $this->assertSame('Removido', $follow->fresh()->content);
    }

    public function test_static_no_content_message_is_not_mislabelled_as_model_generated(): void
    {
        [$user, $process, $email, $conversation] = $this->fixtures();
        $email->update(['body_text' => null]);
        $provider = $this->provider(fn () => self::query($process->id));
        $reply = app(MidaChatService::class)->send($conversation, $user, 'Resumo sintético');
        $this->assertCount(1, $provider->requests);
        $this->assertStringNotContainsString(self::NOTICE, $reply->content);
        $this->assertStringContainsString('não há conteúdo local disponível', $reply->content);
    }

    public function test_legacy_email_followed_by_a_blocked_tool_notice_is_also_labelled(): void
    {
        [$user, $process, , $conversation] = $this->fixtures();
        $this->provider(fn ($i) => $i === 0 ? self::query($process->id) : self::answer(self::INVENTED));
        $reply = app(MidaChatService::class)->send($conversation, $user, 'Resumo sintético');
        $original = DB::table('mida_message_fragments')->where('message_id', $reply->id)->first();
        $legacy = preg_replace('/^'.preg_quote(self::NOTICE, '/').'\s*/u', '', $original->content);
        // Recreate a historical email fragment followed by the existing server
        // notice, through the real fragment store and its provenance guards.
        $store = app(MidaFragmentStore::class);
        $store->write($reply, [
            ['proposal_id' => $process->id, 'content' => $legacy, 'email_dependencies' => json_decode($original->email_dependencies, true)],
            ['content' => 'O contexto de emails é apenas de leitura. Use uma conversa sem emails para executar ações ou guardar preferências.'],
        ], $user, $store->snapshot([$process->id], $user));
        $parts = DB::table('mida_message_fragments')->where('message_id', $reply->id)->orderBy('position')->get();
        $this->assertCount(2, $parts);
        $this->assertStringContainsString('apenas de leitura', $parts->last()->content);
        $expected = self::NOTICE."\n\n".$legacy."\n\n".$parts->last()->content;
        $this->assertSame($expected, $reply->fresh()->content);
        $this->actingAs($user)->getJson('/web-api/mida/conversations/'.$conversation->id)
            ->assertOk()->assertJsonPath('messages.1.content', $expected);
        $this->assertSame($legacy, DB::table('mida_message_fragments')->where('id', $parts->first()->id)->value('content'));
        $this->assertDatabaseCount('mida_memories', 0);
    }
}
