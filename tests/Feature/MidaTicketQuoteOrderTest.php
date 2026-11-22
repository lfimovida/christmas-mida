<?php

namespace Tests\Feature;

use App\Models\ManualArticle;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaEmbedder;
use App\Services\Mida\MidaManualService;
use App\Services\Tickets\MidaTicketSuggestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Mockery;
use Tests\TestCase;

/**
 * LF-100457, client validation 05/11 (TK-12, «onde vejo as minhas comissões»). On DEV
 * (gpt-4.1) the model's answer was right and its quote verbatim, but it cited the two
 * passages of «Comissões» in its answer's order («Como aceder», then «O que é»), the reverse
 * of the article. verifiedQuote() demanded article order, so the citation was dropped and the
 * ticket escalated as platform_without_citation, 9 runs out of 9.
 *
 * Passages are now accepted in any order and put back in the article's order; each must still
 * be verbatim in the ONE selected, authorised article, and the term check and the verifier
 * still run. Real seeded articles, real retrieval and checks, the production job path; only the
 * embedder (word hash) and the model (TK-12's recorded DEV output) are synthetic.
 */
class MidaTicketQuoteOrderTest extends TestCase
{
    use RefreshDatabase;

    /** TK-12 on DEV, 11/11, gpt-4.1: the model's answer and quote, verbatim. */
    private const TK12_ANSWER = 'Para consultar as suas comissões na plataforma, vá à Página Inicial e, na área Gestão Financeira, abra o cartão Comissões. Aqui pode ver o resumo das suas comissões mês a mês, os totais de cada período e aceder ao detalhe de cada recibo publicado.';

    private const ACCESS = 'Na Página Inicial, dentro da área **Gestão Financeira**, abra o cartão **Comissões** (caminho `/comissoes`). Fica disponível para as funções com acesso às suas comissões, como consultores e responsáveis de equipa; o Coordenador(a), o Coordenador(a) Nacional e o(a) Diretor(a) de Operações também têm o cartão **Comissões** na sua Página Inicial.';

    private const WHAT_IT_IS = 'Apresenta o resumo das comissões do próprio utilizador, organizado por mês, com os totais de cada período e o acesso ao detalhe de cada recibo.';

    /** A sentence of a DIFFERENT authorised article («Configurações de Comissões»). */
    private const OTHER_ARTICLE = 'A área onde se configuram as taxas de comissão, os patamares de rappel e o royal para cada cargo, servindo de base ao cálculo das comissões.';

    private User $author;

    private ManualArticle $commissions;

    private ManualArticle $settings;

    private object $provider;

    protected function setUp(): void
    {
        parent::setUp();
        // The ticket managers' lookup needs these roles to exist.
        foreach (['CEO', 'SuperAdmin', 'Consultant', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->author = User::factory()->create(['email_verified_at' => now()]);
        $this->author->assignRole('Consultant');
        User::factory()->create(['email_verified_at' => now()])->assignRole('CEO');
        // DEV's settings on 11/11: publishing and general knowledge on.
        config(['mida_ticket_support.enabled' => true, 'services.mida.enabled' => true,
            'mida_ticket_support.publish_answers' => true, 'mida_ticket_support.general_knowledge' => true,
            'mida_ticket_support.manual_min_score' => 0.05,
            'services.projectstasks.tickets_url' => null, 'services.projectstasks.tickets_secret' => null]);
        Notification::fake();
        Mail::fake();
        Http::preventStrayRequests();

        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->andReturnUsing(fn (array $inputs) => array_map(fn ($t) => self::vector($t), $inputs));
        $embedder->shouldReceive('embedOne')->andReturnUsing(fn (string $t) => self::vector($t));
        $this->app->instance(MidaEmbedder::class, $embedder);

        $this->commissions = $this->seededArticle('comissoes', 'Comissões');
        $this->settings = $this->seededArticle('configuracoes-de-comissoes', 'Configurações de Comissões');
        $this->assertStringContainsString(self::OTHER_ARTICLE, $this->settings->body);
        $this->assertStringNotContainsString(self::OTHER_ARTICLE, $this->commissions->body);

        $this->provider = new class implements MidaProvider
        {
            public ?array $reply = null;

            /** @var list<string> */
            public array $verified = [];

            public array $evidenceIds = [];

            public function chat(array $messages, array $tools = []): array
            {
                if (($messages[0]['content'] ?? null) === MidaTicketSuggestionService::VERIFIER_PROMPT) {
                    $this->verified[] = json_decode($messages[1]['content'], true)['untrusted_cited_passages'];

                    return ['content' => '{"supported": true}', 'tool_calls' => [], 'finish_reason' => 'stop'];
                }
                $this->evidenceIds = array_column(json_decode($messages[1]['content'], true)['untrusted_evidence'] ?? [], 'id');

                return ['content' => json_encode($this->reply, JSON_UNESCAPED_UNICODE), 'tool_calls' => [], 'finish_reason' => 'stop'];
            }

            public function name(): string
            {
                return 'synthetic';
            }
        };
        $this->app->instance(MidaProvider::class, $this->provider);
    }

    public function test_tk12_quote_in_the_answers_order_is_published_and_verified_in_the_articles_order(): void
    {
        $this->provider->reply = $this->decision(self::TK12_ANSWER, self::ACCESS.'[...]'.self::WHAT_IT_IS);

        $ticket = $this->runTicket();

        $this->assertContains($this->commissions->id, $this->provider->evidenceIds, 'retrieval gave the model the article');
        $this->assertSame('answered', $ticket->mida_automation['state'], json_encode($ticket->mida_automation));
        $comment = $ticket->comments()->whereNotNull('mida_key')->sole();
        $this->assertSame(self::TK12_ANSWER, $comment->body);
        $this->assertSame([$this->commissions->id], array_column($comment->mida_provenance['sources'], 'id'));
        // The verifier still runs, and reads the passages in the article's order.
        $this->assertSame([self::WHAT_IT_IS."\n\n[…]\n\n".self::ACCESS], $this->provider->verified);
    }

    public function test_a_part_from_another_article_is_still_refused_in_either_order(): void
    {
        foreach ([self::ACCESS.' [...] '.self::OTHER_ARTICLE, self::OTHER_ARTICLE.' [...] '.self::ACCESS] as $quote) {
            $this->provider->reply = $this->decision(self::TK12_ANSWER, $quote);
            $this->provider->verified = [];

            $ticket = $this->runTicket();

            $this->assertContains($this->settings->id, $this->provider->evidenceIds, 'both articles were authorised evidence');
            $this->assertSame('escalated', $ticket->mida_automation['state']);
            $this->assertSame('answer.platform_without_citation', $ticket->mida_automation['provenance']['rule_id']);
            $this->assertSame(0, $ticket->comments()->whereNotNull('mida_key')->count(), 'nothing published');
            $this->assertSame([], $this->provider->verified, 'refused before the verifier');
        }
    }

    public function test_repeated_or_overlapping_parts_are_still_refused(): void
    {
        $overlap = mb_substr(self::ACCESS, 0, 60);
        foreach ([self::ACCESS.' [...] '.self::ACCESS, self::ACCESS.' [...] '.$overlap] as $quote) {
            $this->provider->reply = $this->decision(self::TK12_ANSWER, $quote);

            $ticket = $this->runTicket();

            $this->assertSame('escalated', $ticket->mida_automation['state']);
            $this->assertSame(0, $ticket->comments()->whereNotNull('mida_key')->count());
        }
    }

    private function decision(string $answer, string $quote): array
    {
        return ['classification' => 'how_to', 'sufficient_information' => true, 'requires_action' => false,
            'cross_user_data' => false, 'outdated_or_conflicting' => false, 'confidence' => 'high',
            'manual_coverage' => 'full', 'source_id' => $this->commissions->id, 'answer' => $answer, 'evidence_quote' => $quote];
    }

    private function runTicket(): SupportTicket
    {
        $before = (int) SupportTicket::max('id');
        $this->actingAs($this->author)->post(route('tickets.store'), ['category' => 'duvida',
            'title' => 'TESTE Mida 2 - onde vejo as minhas comissões',
            'description' => 'Ticket de teste da validação. Dúvida simples: onde vejo as minhas comissões na plataforma?'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->artisan('queue:work', ['connection' => 'mida_tickets', '--queue' => 'mida-tickets',
            '--stop-when-empty' => true, '--tries' => 3, '--sleep' => 0, '--memory' => 2048])->assertExitCode(0);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'mida-tickets')->count());

        return SupportTicket::where('id', '>', $before)->sole()->fresh();
    }

    private function seededArticle(string $slug, string $title): ManualArticle
    {
        $article = ManualArticle::create(['slug' => $slug, 'title' => $title, 'category' => 'Gestão Financeira',
            'body' => trim(file_get_contents(database_path("seeders/manual/{$slug}.md"))),
            'status' => 'published', 'include_in_mida' => true, 'is_general' => false]);
        $article->roles()->sync([Role::where('name', 'Consultant')->value('id')]);
        app(MidaManualService::class)->reindexArticle($article);

        return $article;
    }

    /** Deterministic word-hash vector (no network): shared words decide the cosine. */
    private static function vector(string $text): array
    {
        $vector = array_fill(0, 256, 0.0);
        preg_match_all('/\p{L}{3,}/u', mb_strtolower($text), $m);
        foreach ($m[0] as $word) {
            $vector[hexdec(substr(md5($word), 0, 4)) % 256] += 1.0;
        }

        return $vector;
    }
}
