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

        $this->assertStringContainsString('JOGO 1 — «Quiz do Francisco». Regras: Uma pergunta de cada vez.. Pontos por resposta certa: 2.', $prompt);
        $this->assertStringContainsString('P1: Em que ano nasceu a L&F? Opções: 2005 / 2009. [Resposta certa, só para si: 2009]', $prompt);
        $this->assertStringContainsString('P2: Qual é a cor do Natal?', $prompt);
        $this->assertStringContainsString('Fecho: Feliz Natal!', $prompt);
        $this->assertStringContainsString('JOGO 2 — «Mímica»', $prompt);
        $this->assertStringContainsString('update_score', $prompt);
        $this->assertStringContainsString('NUNCA a diga antes de alguém responder', $prompt);
        // The games block replaces the old fixed games, never adds to them.
        $this->assertStringNotContainsString('Quiz de Natal da L&F', $prompt);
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

    // ---------------------------------------------------------- update_score --

    public function test_update_score_is_offered_to_nobody_else(): void
    {
        $ceo = $this->user('CEO', 'outro@synthetic.test');
        $names = array_map(fn ($def) => $def['function']['name'], app(MidaToolRegistry::class)->definitionsForUser($ceo));

        $this->assertNotContains(MidaEventMode::SCORE_TOOL, $names);
        $this->assertFalse(app(MidaToolRegistry::class)->mayUseTool(MidaEventMode::SCORE_TOOL, $ceo));
        $this->assertFalse(app(MidaToolRegistry::class)->execute(MidaEventMode::SCORE_TOOL, ['game' => 'Quiz', 'scores' => [['name' => 'Ana', 'points' => 1]]], $ceo)['ok']);
    }

    public function test_update_score_is_gone_when_the_mode_is_off(): void
    {
        $event = $this->eventAccount();
        config(['services.mida.event_mode_enabled' => false]);

        $this->assertFalse(app(MidaToolRegistry::class)->mayUseTool(MidaEventMode::SCORE_TOOL, $event));
    }

    public function test_update_score_writes_nothing_and_returns_the_sorted_board(): void
    {
        $event = $this->eventAccount();
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $result = app(MidaToolRegistry::class)->execute(MidaEventMode::SCORE_TOOL, ['game' => 'Quiz de Natal', 'scores' => [
            ['name' => ' Rui ', 'points' => 1],
            ['name' => 'Ana', 'points' => 3],
            ['name' => 'rui', 'points' => 2],
            ['name' => '', 'points' => 5],
            ['name' => 'Zé', 'points' => 'muitos'],
            ['name' => 'Eva', 'points' => 2.0],
        ]], $event);

        $this->assertTrue($result['ok']);
        $this->assertSame(['game' => 'Quiz de Natal', 'scores' => [
            ['name' => 'Ana', 'points' => 3], ['name' => 'rui', 'points' => 2], ['name' => 'Eva', 'points' => 2],
        ]], $result['score']);
        $this->assertSame([], $writes);
    }

    public function test_update_score_refuses_an_empty_board(): void
    {
        $event = $this->eventAccount();
        $registry = app(MidaToolRegistry::class);

        $this->assertFalse($registry->execute(MidaEventMode::SCORE_TOOL, ['game' => 'Quiz'], $event)['ok']);
        $this->assertFalse($registry->execute(MidaEventMode::SCORE_TOOL, ['game' => 'Quiz', 'scores' => [['name' => '  ', 'points' => 1]]], $event)['ok']);
        $big = $registry->execute(MidaEventMode::SCORE_TOOL, ['game' => 'Quiz', 'scores' => array_map(fn ($i) => ['name' => "P$i", 'points' => $i], range(1, 50))], $event);
        $this->assertCount(MidaEventMode::SCORE_MAX_ROWS, $big['score']['scores']);
    }

    public function test_a_turn_returns_the_scoreboard_to_the_stage(): void
    {
        $event = $this->eventAccount();
        $this->actingAs($event);
        $provider = (new MidaFakeProvider)
            ->willCallTool(MidaEventMode::SCORE_TOOL, ['game' => 'Quiz de Natal', 'scores' => [['name' => 'Ana', 'points' => 1]]])
            ->willAnswer('Certo, Ana! Um ponto para ti.');
        $this->app->instance(MidaProvider::class, $provider);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);

        $assistant = app(MidaChatService::class)->send($conversation, $event, 'Sou a Ana, é bacalhau', ['shown_message_id' => null, 'voice' => true]);

        $this->assertSame(['greet_guest', 'update_score'], $provider->offeredTools(0));
        $this->assertSame(['game' => 'Quiz de Natal', 'scores' => [['name' => 'Ana', 'points' => 1]]], $assistant->scoreboard);
        $this->assertSame([], $assistant->guests);
    }
}
