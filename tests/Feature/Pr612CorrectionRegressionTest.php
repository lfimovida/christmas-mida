<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\SupportTicketSiteAlertNotification;
use App\Services\Tickets\MidaAutomaticTicketSupport;
use App\Services\Tickets\MidaTicketSuggestionService;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;

class Pr612CorrectionRegressionTest extends \Tests\TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    private object $provider;

    private object $manual;

    private User $author;

    private User $manager;

    private \App\Models\ManualArticle $article;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'SuperAdmin', 'Consultant'] as $role) {
            \App\Models\Role::findOrCreate($role, 'web');
        }
        $this->author = User::factory()->create(['email_verified_at' => now()]);
        $this->author->assignRole('Consultant');
        $this->manager = User::factory()->create(['email_verified_at' => now()]);
        $this->manager->assignRole('CEO');
        config(['mida_ticket_support.enabled' => true, 'mida_ticket_support.inform_escalation' => false,
            // The 27/10 manual-only, internal-draft contract (still available with these
            // knobs); the 29/10 defaults are covered by MidaTicketLessConservativeTest.
            'mida_ticket_support.publish_answers' => false, 'mida_ticket_support.general_knowledge' => false,
            'mida_ticket_support.manual_min_score' => 0.5,
            'services.mida.enabled' => true, 'services.mida.ticket_drafts_enabled' => true,
            'services.projectstasks.tickets_url' => null, 'services.projectstasks.tickets_secret' => null]);
        Notification::fake();
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $this->article = \App\Models\ManualArticle::create(['slug' => 'guardar', 'title' => 'Guardar',
            'category' => 'Geral', 'body' => 'Clique em Guardar para concluir.', 'status' => 'published',
            'include_in_mida' => true, 'is_general' => false]);
        $this->article->roles()->attach(\App\Models\Role::where('name', 'Consultant')->first());
        $this->manual = \Mockery::mock(\App\Services\Mida\MidaManualService::class);
        $this->manual->shouldReceive('search')->byDefault()->andReturn([['slug' => 'guardar']]);
        $this->app->instance(\App\Services\Mida\MidaManualService::class, $this->manual);
        $this->provider = new class implements \App\Services\Mida\Contracts\MidaProvider
        {
            public ?array $reply = null;

            public int $calls = 0;

            public function name(): string
            {
                return 'synthetic';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;

                return $this->reply;
            }
        };
        $this->provider->reply = ['content' => json_encode(['classification' => 'how_to',
            'sufficient_information' => true, 'requires_action' => false, 'cross_user_data' => false,
            'outdated_or_conflicting' => false, 'confidence' => 'high', 'source_id' => $this->article->id,
            'answer' => 'Clique em Guardar para concluir.', 'evidence_quote' => $this->article->body]),
            'tool_calls' => [], 'finish_reason' => 'stop'];
        $this->app->instance(\App\Services\Mida\Contracts\MidaProvider::class, $this->provider);
    }

    private function ticket(array $changes = []): \App\Models\SupportTicket
    {
        return \App\Models\SupportTicket::create($changes + ['user_id' => $this->author->id,
            'category' => 'duvida', 'title' => 'Como guardar?', 'description' => 'Como guardo uma alteração?',
            'status' => \App\Models\SupportTicket::STATUS_OPEN]);
    }

    private function runAutomatic(\App\Models\SupportTicket $ticket): void
    {
        $support = app(MidaAutomaticTicketSupport::class);
        $support->schedule($ticket);
        \Illuminate\Support\Facades\Queue::pushed(\App\Jobs\AnalyzeSupportTicket::class)->last()->handle($support);
    }

    public static function generatedAnswers(): array
    {
        return [
            'documented-pt' => ['Clique em Guardar para concluir.'],
            'unsupported' => ['A plataforma aprova todos os pedidos em cinco minutos.'],
            'english' => ['Click Save to keep your changes.'],
            'mixed-variant' => ['Você deve clicar em Salvar para guardar as alterações.'],
        ];
    }

    #[DataProvider('generatedAnswers')]
    public function test_correction_generated_text_is_internal_even_with_true_quote_and_high_confidence(string $answer): void
    {
        config(['mida_ticket_support.inform_escalation' => false]);
        $provider = $this->provider;
        $article = $this->article;
        $provider->reply = ['content' => json_encode([
            'classification' => 'how_to', 'sufficient_information' => true, 'requires_action' => false,
            'cross_user_data' => false, 'outdated_or_conflicting' => false, 'confidence' => 'high',
            'source_id' => $article->id, 'answer' => $answer, 'evidence_quote' => $article->body,
        ]), 'tool_calls' => [], 'finish_reason' => 'stop'];
        $ticket = $this->ticket();
        $this->runAutomatic($ticket);
        $ticket->refresh();
        $this->assertSame('escalated', $ticket->mida_automation['state']);
        $this->assertSame(0, $ticket->comments()->count());
        // Round 7: the platform-term check always runs, so an answer naming a button that is not
        // in its quote («Save», «Salvar») is refused outright instead of kept as a draft.
        $this->assertContains($ticket->mida_automation['reason'], ['human_review_required', 'low_confidence']);
        if ($ticket->mida_automation['reason'] === 'human_review_required') {
            $draft = app(MidaTicketSuggestionService::class)->current($ticket);
            $this->assertSame($answer, $draft['body']);
            $this->assertTrue($draft['requires_human_review']);
        }
        Notification::assertSentTo($this->manager, SupportTicketSiteAlertNotification::class,
            fn ($n) => $n->event === SupportTicketSiteAlertNotification::ESCALATED);
        Notification::assertNotSentTo($this->author, SupportTicketSiteAlertNotification::class);
    }

    public static function personalInputs(): array
    {
        return [
            'client-context' => ['Como guardar?', 'A cliente fictícia Aurora Nebulosa precisa de saber como guardar.'],
            'bare-name' => ['Aurora Nebulosa', 'Como guardo uma alteração?'],
            // André 30/10: only values escalate, not words such as «titular» or «endereço».
            'cc-number' => ['Como guardar?', 'O CC do titular é 12345678 9 ZZ1.'],
            'spaced-phone' => ['Contacto +351 910 000 001', 'Como guardar?'],
            'iban' => ['PT50 0000 0000 0000 0000 0000 0', 'Como guardar?'],
            'postcode' => ['Como guardar?', 'O endereço para o teste é rua fictícia, 1000-001.'],
        ];
    }

    #[DataProvider('personalInputs')]
    public function test_correction_personal_inputs_reach_neither_embeddings_nor_model(string $title, string $description): void
    {
        config(['mida_ticket_support.inform_escalation' => false]);
        $ticket = $this->ticket(['title' => $title, 'description' => $description]);
        $this->assertTrue(mb_check_encoding($title.$description, 'UTF-8'));
        $this->assertSame($description, $ticket->fresh()->description);
        $this->runAutomatic($ticket);
        $ticket->refresh();
        $this->assertSame('process_data', $ticket->mida_automation['reason']);
        $this->manual->shouldNotHaveReceived('search');
        $this->assertSame(0, $this->provider->calls);
        $this->assertSame(0, $ticket->comments()->count());
        $this->assertStringNotContainsString($description, json_encode($ticket->mida_automation));
    }

    public function test_correction_known_author_identity_is_checked_before_search_in_manual_mode(): void
    {
        $author = $this->author;
        $author->update(['name' => 'aurora sintética']);
        $ticket = $this->ticket(['description' => 'eu aurora sintética preciso de ajuda para guardar']);
        $result = app(MidaTicketSuggestionService::class)->generate($ticket, $this->manager, request());
        $this->assertSame('process_data', $result['reason']);
        $this->manual->shouldNotHaveReceived('search');
        $this->assertSame(0, $this->provider->calls);
    }

    public function test_correction_cached_draft_without_mandatory_review_is_not_reused(): void
    {
        $ticket = $this->ticket();
        $service = app(MidaTicketSuggestionService::class);
        $draft = $service->generateAutomatically($ticket);
        $draft['requires_human_review'] = false;
        $ticket->forceFill(['mida_suggestion' => $draft])->save();
        $this->assertNull($service->current($ticket->fresh()));
    }

    public function test_correction_static_notice_keeps_draft_visible_only_to_manager(): void
    {
        config(['mida_ticket_support.inform_escalation' => true]);
        $ticket = $this->ticket();
        $this->runAutomatic($ticket);
        $ticket->refresh();
        $draft = app(MidaTicketSuggestionService::class)->current($ticket);
        $this->assertNotNull($draft, 'Our own static notice must not hide the internal draft.');
        $this->assertTrue($draft['requires_human_review']);
        $this->assertSame(1, $ticket->comments()->count());
        $this->assertNotSame($draft['body'], $ticket->comments()->first()->body);
        $this->actingAs($this->manager)->get(route('tickets.show', $ticket))->assertInertia(fn ($page) => $page
            ->where('midaSuggestion.body', $draft['body'])->where('midaSuggestion.requires_human_review', true));
        $this->actingAs($this->author)->get(route('tickets.show', $ticket))->assertInertia(fn ($page) => $page
            ->where('midaSuggestion', null));
        $ticket->comments()->create(['user_id' => $this->manager->id, 'body' => 'Comentário humano sintético.']);
        $this->assertNull(app(MidaTicketSuggestionService::class)->current($ticket->fresh()));
    }
}
