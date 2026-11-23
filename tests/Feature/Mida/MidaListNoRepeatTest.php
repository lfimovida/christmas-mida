<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-1863 / LF-100962: a list the model already presents (markdown table) is
 * not repeated below it as the server's per-row lines. The row fragments stay
 * stored for per-row erasure, and come back when the answer is withdrawn.
 */
class MidaListNoRepeatTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['services.mida.enabled' => true, 'process_email.enabled' => false]);
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], ['value' => '["CEO"]', 'type' => 'json']);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
    }

    private function scenario(string $answer): array
    {
        $user = $this->staff('CEO', 'list-no-repeat@synthetic.test');
        [$a,,$consent] = $this->creditProcess($user, 'LF-LIST-A', 'Synthetic Holder Alpha');
        [$b] = $this->creditProcess($user, 'LF-LIST-B', 'Synthetic Holder Beta');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $this->app->instance(MidaProvider::class, new class($a->id, $b->id, $answer) implements MidaProvider
        {
            private int $calls = 0;

            public function __construct(private int $a, private int $b, private string $answer) {}

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                if (++$this->calls === 1) {
                    return ['content' => '', 'tool_calls' => [
                        ['id' => 'a', 'name' => 'get_process', 'arguments' => json_encode(['id' => $this->a])],
                        ['id' => 'b', 'name' => 'get_process', 'arguments' => json_encode(['id' => $this->b])],
                        ['id' => 'general', 'name' => 'get_current_user', 'arguments' => '{}'],
                    ], 'finish_reason' => 'tool_calls', 'total_tokens' => 1];
                }

                return ['content' => $this->answer, 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        });

        return [$user, $a, $b, $consent, $chat];
    }

    private function row($process): string
    {
        return implode(' — ', [$process->number, $process->stage, MidaToolRegistry::priorityLabel($process->priority)]);
    }

    private function table(): string
    {
        return "| Processo | Titular |\n|---|---|\n| LF-LIST-A | Synthetic Holder Alpha |\n| LF-LIST-B | Synthetic Holder Beta |\n| Eu | Utilizador |";
    }

    public function test_listed_answer_hides_row_lines_but_keeps_them_stored(): void
    {
        [$user, $a, $b, , $chat] = $this->scenario($this->table());
        $answer = app(MidaChatService::class)->send($chat, $user, 'Lista os meus processos');

        $this->assertSame($this->table(), $answer->content);
        $this->assertSame(1, substr_count($answer->content, 'LF-LIST-B'));
        foreach ([$a, $b] as $process) {
            $this->assertDatabaseHas('mida_message_fragments', ['message_id' => $answer->id, 'proposal_id' => $process->id, 'state' => 'active']);
        }
        $kinds = collect($answer->tool_calls['fragment_sources'])->pluck('kind')->all();
        $this->assertSame(['answer', 'row', 'row', 'row'], $kinds);

        $history = $this->actingAs($user)->getJson('/web-api/mida/conversations/'.$chat->id)->assertOk()->getContent();
        $this->assertStringNotContainsString($this->row($b), json_encode(json_decode($history, true), JSON_UNESCAPED_UNICODE));
    }

    public static function unlistedAnswers(): array
    {
        return ['empty answer' => [''], 'prose without the list' => ['Encontrei dois processos.'],
            // a2 (t42) on e27d3bf7e: the header and |---| must not count as rows, so a table
            // showing 2 of the 3 rows keeps the row lines (none of them is hidden).
            'table with a header showing 2 of 3 rows' => ["| Processo | Titular |
|---|---|
| LF-LIST-A | Synthetic Holder Alpha |
| LF-LIST-B | Synthetic Holder Beta |"]];
    }

    #[DataProvider('unlistedAnswers')]
    public function test_answer_that_does_not_list_the_rows_keeps_the_row_lines(string $text): void
    {
        [$user, $a, $b, , $chat] = $this->scenario($text);
        $answer = app(MidaChatService::class)->send($chat, $user, 'Lista os meus processos');

        $this->assertStringContainsString($this->row($a), $answer->content);
        $this->assertStringContainsString($this->row($b), $answer->content);
        $this->assertStringContainsString($user->name, $answer->content);
        $this->assertNotContains('row', collect($answer->tool_calls['fragment_sources'])->pluck('kind')->filter()->all());
    }

    public function test_withdrawing_one_listed_client_hides_the_table_and_shows_the_remaining_rows(): void
    {
        [$user, $a, $b, $consent, $chat] = $this->scenario($this->table());
        $answer = app(MidaChatService::class)->send($chat, $user, 'Lista os meus processos');
        $this->assertSame($this->table(), $answer->content);

        $this->confirmRgpdWithdrawalWithNif();
        $this->post(route('public.rgpd.reject', $consent->token), ['nif' => $consent->client_nif])->assertRedirect();
        $this->assertNotNull($consent->fresh()->rejected_at);

        $this->assertSame($this->row($b)."\n\n".$user->name, $answer->fresh()->content);
        $this->assertDatabaseMissing('mida_message_fragments', ['message_id' => $answer->id, 'proposal_id' => $a->id, 'state' => 'active']);
        $this->assertDatabaseMissing('mida_message_proposals', ['proposal_id' => $a->id]);
        $history = $this->actingAs($user)->getJson('/web-api/mida/conversations/'.$chat->id)->assertOk()->getContent();
        foreach (['LF-LIST-A', 'Synthetic Holder Alpha'] as $secret) {
            $this->assertStringNotContainsString($secret, $history);
        }
        $this->assertStringContainsString('LF-LIST-B', $history);
        $this->assertSame(1, DB::table('mida_message_fragments')->where('message_id', $answer->id)->where('proposal_id', $b->id)->where('state', 'active')->count());
    }
}
