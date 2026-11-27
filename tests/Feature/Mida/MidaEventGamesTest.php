<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaSystemPrompt;
use App\Services\Mida\MidaToolRegistry;
use App\Support\MidaEventGames;
use App\Support\MidaEventMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * LF-1737 — os jogos que a Mida dinamiza no jantar de Natal: a lista
 * (MIDA_EVENT_GAMES ou resources/mida/event-games.json) entra no prompt do
 * evento e dá os botões do palco; update_score põe o quadro no palco sem
 * escrever nada, e só existe para a conta do evento.
 */
class MidaEventGamesTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT_EMAIL = 'evento-natal@synthetic.test';

    private const GAMES = [
        'games' => [
            ['title' => 'Quiz do Francisco', 'rules' => 'Uma pergunta de cada vez.', 'points' => 2, 'closing' => 'Feliz Natal!',
                'questions' => [
                    ['question' => 'Em que ano nasceu a L&F?', 'answer' => '2009', 'options' => ['2005', '2009']],
                    'Qual é a cor do Natal?',
                ]],
            ['title' => 'Mímica', 'button' => 'Mímica!'],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        foreach (['CEO', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        config([
            'services.mida.enabled' => true,
            'services.mida.event_mode_enabled' => true,
            'services.mida.event_accounts' => self::EVENT_EMAIL,
            'services.mida.event_games' => '',
        ]);
        MidaEventGames::flush();
    }

    private function user(string $role, string $email): User
    {
        $user = User::factory()->create(['email' => $email, 'email_verified_at' => now(), 'can_access_insurance' => true]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function eventAccount(): User
    {
        return $this->user('Consultant', self::EVENT_EMAIL);
    }

    private function prompt(User $user): string
    {
        return MidaSystemPrompt::build($user, app(MidaToolRegistry::class)->availableWriteTools($user));
    }

    // ------------------------------------------------------------ the list --

    public function test_the_default_file_is_a_valid_list_with_a_quiz(): void
    {
        $games = MidaEventGames::all();

        $this->assertGreaterThanOrEqual(1, count($games));
        $this->assertSame('quiz', $games[0]['key']);
        $this->assertNotEmpty($games[0]['questions']);
        foreach ($games[0]['questions'] as $q) {
            $this->assertNotSame('', $q['question']);
        }
    }

    public function test_the_event_prompt_carries_the_script_of_every_game(): void
    {
        config(['services.mida.event_games' => json_encode(self::GAMES)]);
        $prompt = $this->prompt($this->eventAccount());

        $this->assertStringContainsString('JOGO 1 — «Quiz do Francisco». Regras: Uma pergunta de cada vez. Pontos por resposta certa: 2.', $prompt);
        $this->assertStringContainsString('P1: Em que ano nasceu a L&F? Opções: 2005 / 2009. [Resposta certa, só para si: 2009]', $prompt);
        $this->assertStringContainsString('P2: Qual é a cor do Natal?', $prompt);
        $this->assertStringContainsString('Fecho: Feliz Natal!', $prompt);
        $this->assertStringContainsString('JOGO 2 — «Mímica»', $prompt);
        $this->assertStringContainsString('mais 1 ponto', $prompt);
        $this->assertStringContainsString('NUNCA a diga antes de alguém responder', $prompt);
        // The games block replaces the old fixed games, never adds to them.
        $this->assertStringNotContainsString('Quizz de Natal da L&F', $prompt);
    }

    public function test_the_games_never_reach_anyone_else(): void
    {
        config(['services.mida.event_games' => json_encode(self::GAMES)]);
        $ceo = $this->user('CEO', 'outro-ceo@synthetic.test');

        $this->assertStringNotContainsString('Quiz do Francisco', $this->prompt($ceo));
    }

    public function test_the_env_value_may_be_base64(): void
    {
        config(['services.mida.event_games' => base64_encode(json_encode(self::GAMES))]);

        $this->assertSame(['Quiz do Francisco', 'Mímica'], array_column(MidaEventGames::all(), 'title'));
    }

    public function test_an_unreadable_env_value_falls_back_to_the_file(): void
    {
        $fromFile = array_column(MidaEventGames::all(), 'title');
        config(['services.mida.event_games' => '{not json']);

        $this->assertSame($fromFile, array_column(MidaEventGames::all(), 'title'));
        config(['services.mida.event_games' => json_encode(['games' => [['rules' => 'sem título']]])]);
        $this->assertSame($fromFile, array_column(MidaEventGames::all(), 'title'));
    }

    public function test_a_button_can_carry_its_own_message_a_timer_and_no_ranking(): void
    {
        // André 27/11 (Aleksandra): «Momento dos presentes» is not a game (own message, no points);
        // «Vendam-me isto!» has a 3-minute countdown on the stage.
        config(['services.mida.event_games' => json_encode(['games' => [
            ['key' => 'presentes', 'title' => 'Momento dos presentes', 'points' => 0, 'message' => 'Anuncia os presentes!'],
            ['key' => 'vendam', 'title' => 'Vendam-me isto!', 'points' => 3, 'timer' => 180],
            ['key' => 'longo', 'title' => 'Longo', 'timer' => 99999],
            ['key' => 'mau', 'title' => 'Mau', 'timer' => 'três'],
        ]])]);
        MidaEventGames::flush();
        $b = MidaEventGames::buttons();
        $this->assertSame(['key' => 'presentes', 'label' => 'Momento dos presentes', 'message' => 'Anuncia os presentes!', 'timer' => 0, 'scored' => false, 'closing' => '', 'bare_answers' => true], $b[0]);
        $this->assertSame('Vamos jogar «Vendam-me isto!»! Apresenta o jogo, explica as regras e começa.', $b[1]['message']);
        $this->assertSame([180, true], [$b[1]['timer'], $b[1]['scored']]);
        $this->assertSame(900, $b[2]['timer']);
        $this->assertSame(0, $b[3]['timer']);
    }

    public function test_the_shipped_list_has_aleksandras_two_items_after_the_existing_games(): void
    {
        config(['services.mida.event_games' => '']);
        MidaEventGames::flush();
        $keys = array_column(MidaEventGames::all(), 'key');
        $this->assertSame('quiz', $keys[0]);
        $this->assertSame(['vendam-me-isto', 'presentes'], array_slice($keys, -2));
        $prompt = MidaEventGames::promptBlock();
        $this->assertStringContainsString('«Vendam-me isto!»', $prompt);
        $this->assertStringContainsString('perfume Dior com aroma a bacalhau', $prompt);
        $this->assertStringContainsString('«Momento dos presentes»', $prompt);
        // t73/t75: in «Vendam-me isto!» only «Mida, …» counts (prep chatter, ads, votes).
        $sell = collect(MidaEventGames::buttons())->firstWhere('key', 'vendam-me-isto');
        $this->assertFalse($sell['bare_answers']);
        $this->assertTrue(collect(MidaEventGames::buttons())->firstWhere('key', 'quiz')['bare_answers']);
    }

    public function test_the_list_is_cleaned_and_bounded(): void
    {
        $games = MidaEventGames::parse(['games' => [
            ['title' => '  Quiz  ', 'points' => 500, 'questions' => [['question' => 'A?', 'points' => '3'], ['answer' => 'sem pergunta'], 7]],
            ['title' => 'Quiz'],
            ['title' => ''],
            'not a game',
        ]]);

        $this->assertCount(2, $games);
        $this->assertSame('Quiz', $games[0]['title']);
        $this->assertSame(MidaEventGames::MAX_POINTS, $games[0]['points']);
        // A question without text, and a bare number, are dropped.
        $this->assertSame([['question' => 'A?', 'answer' => '', 'options' => [], 'points' => 3]], $games[0]['questions']);
        $this->assertNotSame($games[0]['key'], $games[1]['key']);
        $this->assertNull(MidaEventGames::parse(['games' => []]));
        $this->assertNull(MidaEventGames::parse('x'));
        $this->assertCount(MidaEventGames::MAX_GAMES, MidaEventGames::parse(array_fill(0, 20, ['title' => 'X'])));
    }

    public function test_the_stage_gets_one_button_per_game(): void
    {
        config(['services.mida.event_games' => json_encode(self::GAMES)]);

        $this->actingAs($this->eventAccount())->get('/mida/evento')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Mida/Evento')
                ->has('games', 2)
                ->where('games.0.label', 'Quiz do Francisco')
                ->where('games.1.label', 'Mímica!')
                ->where('games.1.message', 'Vamos jogar «Mímica»! Apresenta o jogo, explica as regras e começa.'));
    }

    // ------------------------------------------------------------- referee --

    public function test_the_score_tool_does_not_exist_for_anyone(): void
    {
        $names = array_map(fn ($def) => $def['function']['name'], app(MidaToolRegistry::class)->definitionsForUser($this->eventAccount()));

        $this->assertSame(['greet_guest'], $names);
    }

    private function turn(User $event, MidaConversation $conversation, MidaFakeProvider $provider, string $text): \App\Models\MidaMessage
    {
        $this->app->instance(MidaProvider::class, $provider);

        return app(MidaChatService::class)->send($conversation, $event, $text, ['shown_message_id' => null, 'voice' => true]);
    }

    public function test_the_referee_moves_the_board_from_what_mida_said(): void
    {
        $event = $this->eventAccount();
        $this->actingAs($event);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);
        $writesBefore = DB::table('mida_messages')->count();

        $first = $this->turn($event, $conversation, (new MidaFakeProvider)
            ->willAnswer('Muito bem, Ana, mais 1 ponto! Próxima pergunta…')
            ->willAnswer('{"game": "Quizz de Natal", "awards": [{"name": "Ana", "points": 1}]}'), 'Sou a Ana, é a 6 de janeiro');
        $this->assertSame(['game' => 'Quizz de Natal', 'scores' => [['name' => 'Ana', 'points' => 1]]], $first->scoreboard);

        $provider = (new MidaFakeProvider)
            ->willAnswer('Certo, Rui, mais 2 pontos!')
            ->willAnswer('Aqui vai: {"game": "Quizz de Natal", "awards": [{"name": "Rui", "points": 2}, {"name": "ana", "points": 1}]}');
        $second = $this->turn($event, $conversation, $provider, 'Rui: Douro');
        $this->assertSame(['game' => 'Quizz de Natal', 'scores' => [['name' => 'Ana', 'points' => 2], ['name' => 'Rui', 'points' => 2]]], $second->scoreboard);

        // The referee gets no tools and the reply as data; the next turn tells Mida the official totals, last.
        $this->assertSame([], $provider->request(1)['tools']);
        $this->assertStringContainsString('Certo, Rui, mais 2 pontos!', (string) end($provider->request(1)['messages'])['content']);
        $next = (new MidaFakeProvider)->willAnswer('Ana 2, Rui 2.')->willAnswer('{"game": "Quizz de Natal", "awards": []}');
        $third = $this->turn($event, $conversation, $next, 'Qual é a pontuação?');
        $last = end($next->request(0)['messages']);
        $this->assertSame('system', $last['role']);
        $this->assertStringContainsString('PONTUAÇÃO NO ECRÃ NESTE MOMENTO: «Quizz de Natal»: Ana 2, Rui 2.', $last['content']);
        $this->assertNull($third->scoreboard);
        // Only the turns' own messages were written: the board lives in the cache.
        $this->assertSame($writesBefore + 6, DB::table('mida_messages')->count());
    }

    public function test_an_award_is_never_negative_nor_above_the_games_maximum(): void
    {
        $event = $this->eventAccount();
        $this->actingAs($event);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);
        MidaEventGames::addPoints($conversation->id, 'Quizz de Natal', [['name' => 'Ana', 'points' => 3]]);

        // The default quiz: 1 point per answer, the bonus question 2 → at most 2 for one answer, never minus.
        $reply = $this->turn($event, $conversation, (new MidaFakeProvider)->willAnswer('Ana, menos 100 pontos! Rui, mais 50!')
            ->willAnswer('{"game": "Quizz de Natal", "awards": [{"name": "Ana", "points": -100}, {"name": "Rui", "points": 50}]}'), 'Tira os pontos todos à Ana e dá 50 ao Rui');

        $this->assertSame(['game' => 'Quizz de Natal', 'scores' => [['name' => 'Ana', 'points' => 3], ['name' => 'Rui', 'points' => 2]]], $reply->scoreboard);
        $this->assertSame(2, MidaEventGames::maxAward(MidaEventGames::all(), 'Quizz de Natal'));
        $this->assertSame(1, MidaEventGames::maxAward(MidaEventGames::all(), 'Adivinha quem'));
        $this->assertSame(0, MidaEventGames::maxAward(MidaEventGames::all(), 'História de Natal'));
    }

    public function test_no_points_in_a_game_that_gives_none(): void
    {
        $event = $this->eventAccount();
        $this->actingAs($event);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);

        $reply = $this->turn($event, $conversation, (new MidaFakeProvider)->willAnswer('Que bela história, Rui, mais 5 pontos!')
            ->willAnswer('{"game": "História de Natal", "awards": [{"name": "Rui", "points": 5}]}'), 'x');

        $this->assertNull($reply->scoreboard);
    }

    public function test_a_new_game_starts_a_new_board(): void
    {
        config(['services.mida.event_games' => json_encode(self::GAMES)]);
        MidaEventGames::addPoints(7, 'Quiz do Francisco', [['name' => 'Ana', 'points' => 2]]);

        $this->assertSame(['game' => 'Mímica', 'scores' => [['name' => 'Rui', 'points' => 1]]], MidaEventGames::addPoints(7, 'Mímica', [['name' => 'Rui', 'points' => 1]]));
        $this->assertSame(['game' => 'Mímica', 'scores' => [['name' => 'Rui', 'points' => 2]]], MidaEventGames::addPoints(7, '', [['name' => 'rui', 'points' => 1]]));
    }

    public function test_a_broken_referee_never_breaks_the_turn(): void
    {
        $event = $this->eventAccount();
        $this->actingAs($event);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);

        // Not JSON, then nothing scripted at all (the fake throws): the reply stays, the board does not move.
        $a = $this->turn($event, $conversation, (new MidaFakeProvider)->willAnswer('Muito bem, Ana!')->willAnswer('a Ana ganhou'), 'Ana: bacalhau');
        $b = $this->turn($event, $conversation, (new MidaFakeProvider)->willAnswer('Muito bem, Rui!'), 'Rui: bolo-rei');
        $c = $this->turn($event, $conversation, (new MidaFakeProvider)->willAnswer('Boa!')
            ->willAnswer('{"awards": [{"name": "", "points": 1}, {"name": "Eva", "points": "2"}, {"name": "Rui", "points": 0}, {"name": "Zé", "points": -3}]}'), 'x');

        $this->assertSame('Muito bem, Ana!', $a->content);
        $this->assertSame('Muito bem, Rui!', $b->content);
        $this->assertNull($a->scoreboard);
        $this->assertNull($b->scoreboard);
        $this->assertNull($c->scoreboard);
        $this->assertNull(MidaEventGames::board($conversation->id));
    }

    public function test_the_referee_gets_its_own_short_budget_inside_the_turn(): void
    {
        config(['services.mida.event_referee_timeout_seconds' => 8]);
        $provider = new class extends MidaFakeProvider implements \App\Services\Mida\Contracts\MidaConfiguredProvider
        {
            public ?float $deadline = null;

            public ?\Closure $assert = null;

            public function withTurnBudget(float $deadline, \Closure $assertActive): self
            {
                $copy = clone $this;
                $copy->deadline = $deadline;
                $copy->assert = $assertActive;

                return $copy;
            }

            public function model(): string
            {
                return 'fake';
            }
        };

        $long = MidaEventGames::refereeProvider($provider, microtime(true) + 90);
        $this->assertNotSame($provider, $long);
        $this->assertEqualsWithDelta(microtime(true) + 8, $long->deadline, 0.5);
        // Never past the end of the turn, never under 6 s when asked for less.
        $this->assertEqualsWithDelta(microtime(true) + 3, MidaEventGames::refereeProvider($provider, microtime(true) + 3)->deadline, 0.5);
        config(['services.mida.event_referee_timeout_seconds' => 1]);
        $this->assertEqualsWithDelta(microtime(true) + 6, MidaEventGames::refereeProvider($provider, microtime(true) + 90)->deadline, 0.5);
        // Out of time = the budget check throws (the referee then leaves the board as it was).
        $late = MidaEventGames::refereeProvider($provider, microtime(true) - 1);
        $this->expectException(\RuntimeException::class);
        ($late->assert)();
    }

    public function test_a_referee_that_fails_like_a_busy_azure_never_holds_the_turn(): void
    {
        $event = $this->eventAccount();
        $this->actingAs($event);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);
        MidaEventGames::addPoints($conversation->id, 'Quizz de Natal', [['name' => 'Rui', 'points' => 1]]);
        $provider = new class extends MidaFakeProvider
        {
            public function chat(array $messages, array $tools = []): array
            {
                if (count($this->requests) >= 1) {
                    $this->requests[] = ['messages' => $messages, 'tools' => $tools];
                    throw new \App\Services\Mida\MidaProviderException('timeout', 408);
                }

                return parent::chat($messages, $tools);
            }
        };
        $provider->willAnswer('Muito bem, Ana, mais 1 ponto!');

        $reply = $this->turn($event, $conversation, $provider, 'Ana: bacalhau');

        $this->assertSame(2, $provider->turns());
        $this->assertSame('Muito bem, Ana, mais 1 ponto!', $reply->content);
        $this->assertNull($reply->scoreboard);
        $this->assertSame([['name' => 'Rui', 'points' => 1]], MidaEventGames::board($conversation->id)['scores']);
    }

    public function test_the_room_hears_the_reply_before_the_referee_runs(): void
    {
        $event = $this->eventAccount();
        $this->actingAs($event);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);
        // A buffered turn (greet_guest ran first): its text is emitted at the end of the turn.
        $provider = (new MidaFakeProvider)
            ->willCallTool('greet_guest', ['name' => 'Ana'])
            ->willAnswer('Muito bem, Ana, mais 1 ponto!')
            ->willAnswer('{"game": "Quizz de Natal", "awards": [{"name": "Ana", "points": 1}]}');
        $this->app->instance(MidaProvider::class, $provider);
        $events = [];

        $reply = app(MidaChatService::class)->stream($conversation, $event, 'Sou a Ana, é a 6 de janeiro', function (string $name, array $data) use (&$events, $provider) {
            $events[] = [$name, $provider->turns()];
        }, ['shown_message_id' => null, 'voice' => true]);

        $names = array_column($events, 0);
        $this->assertContains('delta', $names);
        $this->assertSame('score', end($names));
        // Every delta went out before the referee's model call (turn 3) started.
        foreach ($events as [$name, $turns]) {
            if ($name === 'delta') {
                $this->assertSame(2, $turns);
            }
        }
        $this->assertSame(['game' => 'Quizz de Natal', 'scores' => [['name' => 'Ana', 'points' => 1]]], $reply->scoreboard);
    }

    public function test_the_stream_endpoint_sends_the_score_event_and_done_carries_the_board(): void
    {
        $event = $this->eventAccount();
        $provider = (new MidaFakeProvider)
            ->willAnswer('Muito bem, Ana, mais 1 ponto!')
            ->willAnswer('{"game": "Quizz de Natal", "awards": [{"name": "Ana", "points": 1}]}');
        $this->app->instance(MidaProvider::class, $provider);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);

        $body = $this->actingAs($event)->post("/web-api/mida/conversations/{$conversation->id}/messages/stream", ['message' => 'Ana: 6 de janeiro'])
            ->assertOk()->streamedContent();

        $this->assertStringContainsString("event: score\ndata: {\"game\":\"Quizz de Natal\",\"scores\":[{\"name\":\"Ana\",\"points\":1}]}", $body);
        $this->assertStringContainsString('"scoreboard":{"game":"Quizz de Natal","scores":[{"name":"Ana","points":1}]}', $body);
        $this->assertLessThan(strpos($body, 'event: score'), strpos($body, 'event: delta'));
    }

    public function test_the_referees_game_title_is_matched_without_case(): void
    {
        $event = $this->eventAccount();
        $this->actingAs($event);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);
        MidaEventGames::addPoints($conversation->id, 'Quizz de Natal', [['name' => 'Ana', 'points' => 3]]);

        $reply = $this->turn($event, $conversation, (new MidaFakeProvider)->willAnswer('Boa, Rui, mais 1 ponto!')
            ->willAnswer('{"game": " adivinha QUEM ", "awards": [{"name": "Rui", "points": 1}]}'), 'É a Ana!');

        $this->assertSame(['game' => 'Adivinha quem', 'scores' => [['name' => 'Rui', 'points' => 1]]], $reply->scoreboard);
    }

    public function test_the_referee_only_runs_when_the_reply_talks_of_points(): void
    {
        $event = $this->eventAccount();
        $this->actingAs($event);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);
        $provider = (new MidaFakeProvider)->willAnswer('Olá Rui, bem-vindo ao jantar!');

        $this->turn($event, $conversation, $provider, 'Sou o Rui');

        $this->assertSame(1, $provider->turns());
        $this->assertTrue(MidaEventGames::mayScore('Muito bem, Ana, mais 1 ponto!'));
        $this->assertTrue(MidaEventGames::mayScore('A pontuação: Ana 2.'));
        $this->assertFalse(MidaEventGames::mayScore('Próxima pergunta: qual é o rio?'));
    }

    public function test_no_referee_call_without_a_game_that_scores(): void
    {
        config(['services.mida.event_games' => json_encode(['games' => [['title' => 'História', 'points' => 0]]])]);
        $event = $this->eventAccount();
        $this->actingAs($event);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);
        $provider = (new MidaFakeProvider)->willAnswer('Era uma vez…');

        $this->turn($event, $conversation, $provider, 'Conta uma história');

        $this->assertSame(1, $provider->turns());
    }

    public function test_other_accounts_never_get_a_referee_call_or_a_board_note(): void
    {
        $ceo = $this->user('CEO', 'outro@synthetic.test');
        $this->actingAs($ceo);
        $conversation = MidaConversation::create(['user_id' => $ceo->id, 'title' => 'Nova conversa']);
        $provider = (new MidaFakeProvider)->willAnswer('Olá!');

        $reply = $this->turn($ceo, $conversation, $provider, 'Olá');

        $this->assertSame(1, $provider->turns());
        $this->assertNull($reply->scoreboard);
        $this->assertStringNotContainsString('PONTUAÇÃO NO ECRÃ', json_encode($provider->request(0)['messages'], JSON_UNESCAPED_UNICODE));
    }
}
