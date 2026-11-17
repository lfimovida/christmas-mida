<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Models\User;
use App\Notifications\SupportTicketSiteAlertNotification;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaManualService;
use App\Services\Tickets\MidaAutomaticTicketSupport;
use App\Services\Tickets\TicketEscalation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LF-100391 Slice 2, PR-3: the human triggers. A person writing on, or moving, a ticket Mida still
 * holds (Mida state «queued» or «answered», ticket open or in review) hands it to a human through
 * TicketEscalation: escalated_at + the first reason, one alert for the author's reply, the card
 * (deferred mode), and no Mida answer afterwards. Resolutions, closures, assignments alone and
 * tickets outside the automatic flow are left as they were. Synthetic data only; the board is
 * Http::fake; no worker runs the Mida queue.
 */
class TicketEscalationTriggersTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private User $ceo;

    private User $admin;

    private object $provider;

    private object $manual;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'SuperAdmin', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->author = User::factory()->create(['name' => 'Autor Sintético']);
        $this->author->assignRole('Consultant');
        $this->ceo = User::factory()->create(['name' => 'Gestora Sintética']);
        $this->ceo->assignRole('CEO');
        $this->admin = User::factory()->create(['name' => 'Admin Sintético']);
        $this->admin->assignRole('SuperAdmin');
        Notification::fake();
        config(['mida_ticket_support.enabled' => true, 'services.mida.enabled' => true,
            'mida_ticket_support.publish_answers' => true, 'mida_ticket_support.general_knowledge' => false,
            'mida_ticket_support.inform_escalation' => false,
            'services.projectstasks.tickets_url' => 'https://board.test/api/ingest/tickets',
            'services.projectstasks.tickets_secret' => 'segredo-sintetico', 'services.projectstasks.tickets_project' => 'lf-seguros']);
        $this->manual = $manual = Mockery::mock(MidaManualService::class);
        $manual->shouldReceive('search')->byDefault()->andReturn([]);
        $this->provider = new class implements MidaProvider
        {
            public int $calls = 0;

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;

                throw new \RuntimeException('synthetic provider down');
            }

            public function name(): string
            {
                return 'synthetic';
            }
        };
        $this->app->instance(MidaManualService::class, $manual);
        $this->app->instance(MidaProvider::class, $this->provider);
        Http::fake(['board.test/*' => fn ($request) => Http::response(['ok' => true, 'taskId' => 'LF-'.$request->data()['ticket']['id']], 201)]);
    }

    private function open(): SupportTicket
    {
        $this->actingAs($this->author)->post(route('tickets.store'), ['category' => 'duvida',
            'title' => 'Como guardo um rascunho?', 'description' => 'Quero guardar e continuar depois.'])->assertSessionHasNoErrors();

        return SupportTicket::where('user_id', $this->author->id)->latest('id')->firstOrFail();
    }

    /** Mida's published answer, as process() leaves it; returns the answer comment. */
    private function answered(SupportTicket $ticket, string $status = SupportTicket::STATUS_OPEN): SupportTicketComment
    {
        $fingerprint = MidaAutomaticTicketSupport::fingerprint($ticket->fresh());
        $answer = new SupportTicketComment;
        $answer->forceFill(['support_ticket_id' => $ticket->id, 'user_id' => null, 'mida_key' => hash('sha256', 'a'.$ticket->id),
            'mida_provenance' => ['kind' => 'answer', 'fingerprint' => $fingerprint, 'rule_id' => null, 'sources' => []],
            'body' => 'Resposta sintética.'])->save();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['status' => $status, 'mida_automation' => json_encode(['state' => 'answered',
            'fingerprint' => $fingerprint, 'completed_at' => now()->toISOString(), 'notified' => true, 'author_informed' => true])]);

        return $answer;
    }

    private function comment(User $user, SupportTicket $ticket, string $body = 'Ainda não consigo.'): void
    {
        $this->actingAs($user)->post(route('tickets.comment', $ticket->id), ['body' => $body])->assertSessionHasNoErrors();
    }

    private function moveTo(SupportTicket $ticket, string $status, array $extra = []): void
    {
        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $ticket->id), ['status' => $status, ...$extra])->assertSessionHasNoErrors();
    }

    private function alerts(string $event, ?User $to = null): int
    {
        $count = 0;
        foreach ($to ? [$to] : [$this->ceo, $this->admin] as $user) {
            $count += Notification::sent($user, SupportTicketSiteAlertNotification::class, fn ($n) => $n->event === $event)->count();
        }

        return $count;
    }

    private function createdCards(): int
    {
        return Http::recorded()->filter(fn ($r) => $r[0]->data()['event'] === 'created')->count();
    }

    private function assertEscalated(SupportTicket $ticket, string $reason, string $from): void
    {
        $ticket = $ticket->fresh();
        $this->assertNotNull($ticket->escalated_at);
        $this->assertSame($reason, $ticket->escalation_reason);
        $this->assertSame('escalated', $ticket->mida_automation['state']);
        $this->assertSame($reason, $ticket->mida_automation['reason']);
        $this->assertSame($from, $ticket->mida_automation['escalated_from']);
        $this->assertTrue($ticket->mida_automation['notified']);
        $this->assertSame('LF-'.$ticket->id, $ticket->projectstasks_task_id);
    }

    private function assertNotEscalated(SupportTicket $ticket): void
    {
        $this->assertNull($ticket->fresh()->escalated_at);
        $this->assertNull($ticket->fresh()->escalation_reason);
        $this->assertSame(0, $this->alerts(SupportTicketSiteAlertNotification::ESCALATED));
    }

    // ── D3: the author's reply ─────────────────────────────────────────────────────────

    public function test_opening_a_ticket_is_not_an_escalation(): void
    {
        $ticket = $this->open();

        $this->assertSame(SupportTicket::CARD_ON_ESCALATION, $ticket->projectstasks_card_mode);
        $this->assertSame('queued', $ticket->fresh()->mida_automation['state']);
        $this->assertNotEscalated($ticket);
        Http::assertNothingSent();
    }

    public function test_the_author_replying_after_the_mida_answer_escalates_with_one_alert_and_one_card(): void
    {
        $ticket = $this->open();
        $answer = $this->answered($ticket);
        Notification::fake();

        $this->comment($this->author, $ticket);

        $this->assertEscalated($ticket, TicketEscalation::AUTHOR_COMMENT, 'answered');
        $this->assertSame(2, $this->alerts(SupportTicketSiteAlertNotification::ESCALATED), 'one per manager');
        $this->assertSame(0, $this->alerts(SupportTicketSiteAlertNotification::REPLY), 'the escalation alert replaces the reply alert');
        $this->assertSame(1, $this->createdCards());
        // History kept: the Mida answer and the reply; the Mida record keeps its provenance.
        $this->assertSame(2, $ticket->comments()->count());
        $this->assertSame($answer->id, $ticket->comments()->whereNotNull('mida_key')->value('id'));
        $this->assertSame($ticket->fresh()->mida_automation['fingerprint'], $answer->mida_provenance['fingerprint']);
        // The answer no longer takes «Resolveu/Não resolveu».
        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id), ['comment_id' => $answer->id, 'feedback' => 'unresolved'])
            ->assertSessionHasErrors('feedback');
    }

    public function test_later_replies_keep_the_first_reason_and_alert_as_ordinary_replies(): void
    {
        $ticket = $this->open();
        $this->answered($ticket);
        Notification::fake();

        $this->comment($this->author, $ticket);
        $this->comment($this->author, $ticket, 'Mais um detalhe.');
        $this->comment($this->ceo, $ticket, 'Vou ver.');

        $this->assertEscalated($ticket, TicketEscalation::AUTHOR_COMMENT, 'answered');
        $this->assertSame(2, $this->alerts(SupportTicketSiteAlertNotification::ESCALATED));
        $this->assertSame(2, $this->alerts(SupportTicketSiteAlertNotification::REPLY), 'the second reply, to each manager');
        $this->assertSame(1, $this->alerts(SupportTicketSiteAlertNotification::REPLY, $this->author));
        $this->assertSame(1, $this->createdCards());
    }

    public function test_the_author_replying_while_mida_is_still_working_escalates_and_the_job_publishes_nothing(): void
    {
        $ticket = $this->open();
        $fingerprint = $ticket->fresh()->mida_automation['fingerprint'];
        Notification::fake();

        $this->comment($this->author, $ticket);
        $result = app(MidaAutomaticTicketSupport::class)->process($ticket->id, $fingerprint);

        $this->assertSame('done', $result);
        $this->assertEscalated($ticket, TicketEscalation::AUTHOR_COMMENT, 'queued');
        $this->assertSame(0, $this->provider->calls, 'no model call after the hand-off');
        $this->assertSame(0, $ticket->comments()->whereNotNull('mida_key')->count());
        $this->assertSame(0, $this->alerts(SupportTicketSiteAlertNotification::REPLY, $this->author));
        $this->assertSame(2, $this->alerts(SupportTicketSiteAlertNotification::ESCALATED));
        $this->assertSame(1, $this->createdCards());
        // Nor the stale recovery, 30 minutes on.
        $this->travel(31)->minutes();
        $this->artisan('tickets:escalate-stale-mida')->assertExitCode(0);
        $this->assertSame(2, $this->alerts(SupportTicketSiteAlertNotification::ESCALATED));
        $this->assertSame(TicketEscalation::AUTHOR_COMMENT, $ticket->fresh()->escalation_reason);
    }

    public function test_a_reply_during_the_model_call_wins_over_the_answer(): void
    {
        // The job read the ticket and called the model; the reply lands before it publishes.
        $this->manual->shouldReceive('search')->andReturn([['slug' => 'perfil']]);
        \App\Models\ManualArticle::create(['slug' => 'perfil', 'title' => 'Perfil', 'category' => 'Geral', 'body' => 'Abra o Perfil e guarde.',
            'status' => 'published', 'include_in_mida' => true, 'is_general' => true]);
        $ticket = $this->open();
        $fingerprint = $ticket->fresh()->mida_automation['fingerprint'];
        $this->provider = new class($this, $ticket) implements MidaProvider
        {
            public int $calls = 0;

            public function __construct(private TicketEscalationTriggersTest $test, private SupportTicket $ticket) {}

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;
                $this->test->replyAsAuthor($this->ticket);

                throw new \RuntimeException('synthetic provider down');
            }

            public function name(): string
            {
                return 'synthetic';
            }
        };
        $this->app->instance(MidaProvider::class, $this->provider);
        Notification::fake();

        app(MidaAutomaticTicketSupport::class)->process($ticket->id, $fingerprint);

        $this->assertSame(1, $this->provider->calls);
        $this->assertEscalated($ticket, TicketEscalation::AUTHOR_COMMENT, 'queued');
        $this->assertSame(0, $ticket->comments()->whereNotNull('mida_key')->count());
        $this->assertSame(2, $this->alerts(SupportTicketSiteAlertNotification::ESCALATED), 'one hand-off, not a second for the failure');
    }

    /** @internal Used by the provider above. */
    public function replyAsAuthor(SupportTicket $ticket): void
    {
        $this->comment($this->author, $ticket);
    }

    public function test_a_failed_alert_keeps_neither_the_reply_nor_the_escalation(): void
    {
        $ticket = $this->open();
        $this->answered($ticket);
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('alerts down'));
        $this->withoutExceptionHandling();

        try {
            $this->actingAs($this->author)->post(route('tickets.comment', $ticket->id), ['body' => 'Ainda não consigo.']);
            $this->fail('the alert failure must surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('alerts down', $e->getMessage());
        }

        $this->assertNull($ticket->fresh()->escalated_at);
        $this->assertSame('answered', $ticket->fresh()->mida_automation['state']);
        $this->assertSame(1, $ticket->comments()->count(), 'only the Mida answer: the reply is rolled back with it');
        Http::assertNothingSent();
    }

    // ── D4: a manager's reply and status change ──────────────────────────────────────

    public static function midaStates(): array
    {
        return ['Mida still working' => ['queued'], 'Mida answered' => ['answered']];
    }

    #[DataProvider('midaStates')]
    public function test_a_manager_reply_escalates_without_alerting_support_and_tells_the_author(string $state): void
    {
        $ticket = $this->open();
        if ($state === 'answered') {
            $this->answered($ticket);
        }
        Notification::fake();

        $this->comment($this->ceo, $ticket, 'Já explico.');

        $this->assertEscalated($ticket, TicketEscalation::MANAGER_COMMENT, $state);
        $this->assertSame(0, $this->alerts(SupportTicketSiteAlertNotification::ESCALATED), 'the manager is the human support');
        $this->assertSame(1, $this->alerts(SupportTicketSiteAlertNotification::REPLY, $this->author));
        $this->assertSame(1, $this->createdCards());
    }

    public static function openMoves(): array
    {
        // [Mida state, status before, status after]
        return [
            'queued, taken into review' => ['queued', SupportTicket::STATUS_OPEN, SupportTicket::STATUS_IN_REVIEW],
            'answered, taken into review' => ['answered', SupportTicket::STATUS_OPEN, SupportTicket::STATUS_IN_REVIEW],
            'answered, back to open' => ['answered', SupportTicket::STATUS_IN_REVIEW, SupportTicket::STATUS_OPEN],
            'answered and resolved, reopened' => ['answered', SupportTicket::STATUS_RESOLVED, SupportTicket::STATUS_OPEN],
            'answered and closed, reopened into review' => ['answered', SupportTicket::STATUS_CLOSED, SupportTicket::STATUS_IN_REVIEW],
        ];
    }

    #[DataProvider('openMoves')]
    public function test_a_manager_moving_it_to_an_open_status_escalates(string $state, string $before, string $after): void
    {
        $ticket = $this->open();
        $state === 'answered' ? $this->answered($ticket, $before) : SupportTicket::whereKey($ticket->id)->toBase()->update(['status' => $before]);
        Notification::fake();

        $this->moveTo($ticket, $after);

        $this->assertEscalated($ticket, TicketEscalation::MANAGER_STATUS, $state);
        $this->assertSame($after, $ticket->fresh()->status);
        $this->assertSame(0, $this->alerts(SupportTicketSiteAlertNotification::ESCALATED));
        $this->assertSame(1, $this->alerts(SupportTicketSiteAlertNotification::STATUS, $this->author));
        // One push makes the card (a ticket already in review goes as «status_changed»).
        Http::assertSentCount(1);
        $this->assertSame(1, $ticket->comments()->whereNotNull('status_to')->count(), 'the status change stays in the history');
    }

    public static function closingMoves(): array
    {
        return [
            'queued, resolved' => ['queued', SupportTicket::STATUS_RESOLVED],
            'queued, closed' => ['queued', SupportTicket::STATUS_CLOSED],
            'answered, resolved' => ['answered', SupportTicket::STATUS_RESOLVED],
            'answered, closed' => ['answered', SupportTicket::STATUS_CLOSED],
        ];
    }

    #[DataProvider('closingMoves')]
    public function test_a_manager_resolving_or_closing_it_neither_escalates_nor_creates_a_card(string $state, string $after): void
    {
        $ticket = $this->open();
        if ($state === 'answered') {
            $this->answered($ticket);
        }
        Notification::fake();

        $this->moveTo($ticket, $after);
        $this->travel(2)->hours();
        $this->artisan('tickets:escalate-stale-mida')->assertExitCode(0);
        $this->artisan('tickets:sync-projectstasks')->assertExitCode(0);

        $this->assertNotEscalated($ticket);
        $this->assertSame($state === 'queued' ? 'invalidated' : 'answered', $ticket->fresh()->mida_automation['state']);
        Http::assertNothingSent();
    }

    #[DataProvider('midaStates')]
    public function test_an_assignment_alone_is_not_an_escalation(string $state): void
    {
        $ticket = $this->open();
        if ($state === 'answered') {
            $this->answered($ticket);
        }
        Notification::fake();

        $this->moveTo($ticket, SupportTicket::STATUS_OPEN, ['assigned_to' => $this->admin->id]);

        $this->assertNotEscalated($ticket);
        $this->assertSame($this->admin->id, $ticket->fresh()->assigned_to);
        // As in #873/#876 (measured identical): queued work is discarded by the edit (LF-100457:
        // assigned_to is part of the Mida fingerprints), so Mida will never answer and the PR-1
        // gate gives the «invalidated» ticket its card through the sweep, without escalated_at,
        // reason or alert. An answer stays an answer: no card.
        $this->assertSame($state === 'queued' ? 'invalidated' : 'answered', $ticket->fresh()->mida_automation['state']);
        $this->assertSame(0, $ticket->comments()->whereNotNull('status_to')->count());
        $this->artisan('tickets:sync-projectstasks')->assertExitCode(0);
        $this->assertSame($state === 'queued' ? 'LF-'.$ticket->id : null, $ticket->fresh()->projectstasks_task_id);
        $this->assertNotEscalated($ticket);
    }

    public function test_an_escalated_ticket_alerts_its_assignee_only(): void
    {
        $ticket = $this->open();
        $this->answered($ticket);
        $this->moveTo($ticket, SupportTicket::STATUS_OPEN, ['assigned_to' => $this->admin->id]);
        Notification::fake();

        $this->comment($this->author, $ticket);

        $this->assertSame(1, $this->alerts(SupportTicketSiteAlertNotification::ESCALATED, $this->admin));
        $this->assertSame(0, $this->alerts(SupportTicketSiteAlertNotification::ESCALATED, $this->ceo));
    }

    // ── Tickets outside the automatic flow ───────────────────────────────────────────

    public function test_replies_on_resolved_or_closed_tickets_do_not_escalate(): void
    {
        $resolved = $this->open();
        $this->answered($resolved, SupportTicket::STATUS_RESOLVED);
        $closed = $this->open();
        $this->answered($closed, SupportTicket::STATUS_CLOSED);
        Notification::fake();

        $this->comment($this->author, $resolved);
        $this->comment($this->ceo, $closed, 'Nota interna.');

        $this->assertNotEscalated($resolved);
        $this->assertNotEscalated($closed);
        $this->assertSame('answered', $resolved->fresh()->mida_automation['state']);
        $this->assertSame(2, $this->alerts(SupportTicketSiteAlertNotification::REPLY), 'the reply still reaches the managers');
        Http::assertNothingSent();
    }

    public function test_an_already_escalated_ticket_keeps_its_first_reason_and_gets_no_second_alert(): void
    {
        $ticket = $this->open();
        $answer = $this->answered($ticket);
        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id), ['comment_id' => $answer->id, 'feedback' => 'unresolved'])
            ->assertSessionHasNoErrors();
        Notification::fake();

        $this->comment($this->author, $ticket);
        $this->comment($this->ceo, $ticket, 'Vou ver.');
        $this->moveTo($ticket, SupportTicket::STATUS_IN_REVIEW);

        $this->assertSame(TicketEscalation::AUTHOR_UNRESOLVED, $ticket->fresh()->escalation_reason);
        $this->assertSame('author_unresolved', $ticket->fresh()->mida_automation['reason']);
        $this->assertSame(0, $this->alerts(SupportTicketSiteAlertNotification::ESCALATED));
        $this->assertSame(1, $this->createdCards());
    }

    public function test_legacy_and_non_mida_tickets_are_not_escalated_by_replies_or_status_changes(): void
    {
        config(['mida_ticket_support.enabled' => false]);
        $immediate = $this->open(); // Mida off: immediate, no Mida record, card at submission
        $legacy = SupportTicket::create(['user_id' => $this->author->id, 'category' => 'duvida', 'title' => 'Antigo',
            'description' => 'Sintético.', 'status' => SupportTicket::STATUS_OPEN]);
        $invalidated = $this->open();
        SupportTicket::whereKey($invalidated->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'invalidated', 'reason' => 'ticket_changed'])]);
        config(['mida_ticket_support.enabled' => true]);
        Notification::fake();

        foreach ([$immediate, $legacy, $invalidated] as $ticket) {
            $this->comment($this->author, $ticket);
            $this->comment($this->ceo, $ticket, 'Vou ver.');
            $this->moveTo($ticket, SupportTicket::STATUS_IN_REVIEW);
            $this->assertNotEscalated($ticket);
        }
        $this->assertNull($immediate->fresh()->mida_automation);
        $this->assertSame('invalidated', $invalidated->fresh()->mida_automation['state']);
    }

    public function test_an_immediate_ticket_mida_answered_escalates_on_its_existing_card(): void
    {
        // Created `immediate` (legacy NULL, or under the PR-1 interlock) with its card, then Mida answered.
        $ticket = $this->open();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['projectstasks_card_mode' => null]);
        $this->artisan('tickets:sync-projectstasks')->assertExitCode(0);
        $this->assertSame('LF-'.$ticket->id, $ticket->fresh()->projectstasks_task_id);
        $this->answered($ticket);
        Notification::fake();

        $this->comment($this->author, $ticket);

        $this->assertEscalated($ticket, TicketEscalation::AUTHOR_COMMENT, 'answered');
        $this->assertSame(2, $this->alerts(SupportTicketSiteAlertNotification::ESCALATED));
        $this->assertSame(1, $this->createdCards(), 'never a second card');
    }

    // ── D10: «Não resolvido» ────────────────────────────────────────────────────────────

    public function test_not_resolved_still_escalates_when_humans_wrote_before_the_answer(): void
    {
        $ticket = $this->open();
        // Human messages older than the Mida answer (e.g. data from before the automatic flow).
        foreach ([$this->author, $this->ceo] as $user) {
            $ticket->comments()->create(['user_id' => $user->id, 'body' => 'Mensagem anterior.']);
        }
        $this->travel(1)->minutes();
        $answer = $this->answered($ticket);
        Notification::fake();

        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id), ['comment_id' => $answer->id, 'feedback' => 'unresolved'])
            ->assertSessionHasNoErrors();

        $ticket = $ticket->fresh();
        $this->assertSame(TicketEscalation::AUTHOR_UNRESOLVED, $ticket->escalation_reason);
        $this->assertSame('escalated', $ticket->mida_automation['state']);
        $this->assertSame(2, $this->alerts(SupportTicketSiteAlertNotification::ESCALATED));
        $this->assertSame('LF-'.$ticket->id, $ticket->projectstasks_task_id);
    }

    public function test_resolved_feedback_is_unchanged_and_feedback_after_closure_is_refused(): void
    {
        $ticket = $this->open();
        $answer = $this->answered($ticket);
        Notification::fake();

        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id), ['comment_id' => $answer->id, 'feedback' => 'resolved'])
            ->assertSessionHasNoErrors();
        $this->assertSame(SupportTicket::STATUS_RESOLVED, $ticket->fresh()->status);
        $this->assertNotEscalated($ticket);

        $closed = $this->open();
        $closedAnswer = $this->answered($closed, SupportTicket::STATUS_CLOSED);
        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $closed->id), ['comment_id' => $closedAnswer->id, 'feedback' => 'unresolved'])
            ->assertSessionHasErrors('feedback');
        $this->assertNotEscalated($closed);
        Http::assertNothingSent();
    }

    // ── The service, concurrency and privacy ───────────────────────────────────────────

    public function test_from_human_action_refuses_unknown_reasons_and_is_a_no_op_when_repeated(): void
    {
        $ticket = $this->open();
        $this->answered($ticket);
        $row = $ticket->fresh();

        $this->assertTrue(DB::transaction(fn () => TicketEscalation::fromHumanAction($row, TicketEscalation::MANAGER_COMMENT)));
        $this->assertFalse(DB::transaction(fn () => TicketEscalation::fromHumanAction($ticket->fresh(), TicketEscalation::AUTHOR_COMMENT)));
        $this->assertSame(TicketEscalation::MANAGER_COMMENT, $ticket->fresh()->escalation_reason);

        $this->expectException(\InvalidArgumentException::class);
        TicketEscalation::fromHumanAction($ticket->fresh(), TicketEscalation::AUTHOR_UNRESOLVED);
    }

    public function test_the_real_alert_channel_dedupes_across_paths(): void
    {
        // The real database channel: the per-ticket key is checked against stored alerts.
        Notification::swap(new \Illuminate\Notifications\ChannelManager($this->app));
        $ticket = $this->open();
        $fingerprint = $ticket->fresh()->mida_automation['fingerprint'];
        DB::table('notifications')->delete();

        $this->comment($this->author, $ticket);
        app(MidaAutomaticTicketSupport::class)->process($ticket->id, $fingerprint);
        app(MidaAutomaticTicketSupport::class)->process($ticket->id, $fingerprint, true);
        $this->travel(31)->minutes();
        $this->artisan('tickets:escalate-stale-mida')->assertExitCode(0);
        $this->artisan('tickets:sync-projectstasks')->assertExitCode(0);

        $this->assertSame(2, DB::table('notifications')->where('data', 'like', '%support_ticket_escalated%')->count(), 'one per manager');
        $this->assertSame(1, $this->createdCards());
    }

    public function test_logs_and_the_mida_record_carry_codes_and_fixed_text_only(): void
    {
        $logged = [];
        $this->app['events']->listen(\Illuminate\Log\Events\MessageLogged::class, function ($e) use (&$logged) {
            $logged[] = $e->message.' '.json_encode($e->context, JSON_UNESCAPED_UNICODE);
        });
        $ticket = $this->open();
        $this->answered($ticket);

        $this->comment($this->author, $ticket, 'O meu NIF é 123456789.');

        $record = json_encode($ticket->fresh()->mida_automation, JSON_UNESCAPED_UNICODE);
        foreach ([...$logged, $record] as $line) {
            $this->assertStringNotContainsString('123456789', $line);
            $this->assertStringNotContainsString('Como guardo', $line);
            $this->assertStringNotContainsString('Autor Sintético', $line);
        }
        $this->assertNotEmpty(array_filter($logged, fn ($l) => str_contains($l, 'author_comment')));
    }
}
