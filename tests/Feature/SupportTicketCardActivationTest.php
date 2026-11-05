<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Tickets\ProjectsTasksTicketSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LF-100391 Slice 2 PR-3 — the card mode with every flag combination now that the temporary PR-1
 * interlock (TalkBawt #90) is gone: a ticket Mida admits is deferred whatever ProjectsTasks does,
 * and gets its card only when a human is needed. Tickets the interlock made `immediate`, and
 * legacy ones, keep their card. (Removing the interlock is not the operational authorisation to
 * turn both features on.) Synthetic data only; the board is Http::fake; no worker runs the queue.
 */
class SupportTicketCardActivationTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private User $ceo;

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
        Notification::fake();
    }

    private function mida(bool $on): void
    {
        config(['mida_ticket_support.enabled' => $on]);
    }

    private function projectsTasks(bool $on): void
    {
        config(['services.projectstasks.tickets_url' => $on ? 'https://board.test/api/ingest/tickets' : null,
            'services.projectstasks.tickets_secret' => $on ? 'segredo-sintetico' : null]);
    }

    private function board(): void
    {
        Http::fake(['board.test/*' => fn ($request) => Http::response(['ok' => true, 'taskId' => 'LF-'.$request->data()['ticket']['id']], 201)]);
    }

    private function open(string $category = 'duvida'): SupportTicket
    {
        $this->actingAs($this->author)->post(route('tickets.store'), ['category' => $category,
            'title' => 'Como guardo um rascunho?', 'description' => 'Quero guardar e continuar depois.'])->assertSessionHasNoErrors();

        return SupportTicket::where('user_id', $this->author->id)->latest('id')->firstOrFail();
    }

    private function sweep(): void
    {
        $this->artisan('tickets:sync-projectstasks');
    }

    public static function matrix(): array
    {
        // [Mida on, ProjectsTasks on, card mode, card at submission]
        return [
            'MIDA off, ProjectsTasks off' => [false, false, SupportTicket::CARD_IMMEDIATE, false],
            'MIDA on, ProjectsTasks off' => [true, false, SupportTicket::CARD_ON_ESCALATION, false],
            'MIDA off, ProjectsTasks on' => [false, true, SupportTicket::CARD_IMMEDIATE, true],
            'MIDA on, ProjectsTasks on (deferred, no interlock)' => [true, true, SupportTicket::CARD_ON_ESCALATION, false],
        ];
    }

    #[DataProvider('matrix')]
    public function test_the_card_mode_for_each_combination(bool $mida, bool $projectsTasks, string $mode, bool $card): void
    {
        $this->mida($mida);
        $this->projectsTasks($projectsTasks);
        $this->board();
        $logged = [];
        $this->app['events']->listen(\Illuminate\Log\Events\MessageLogged::class, function ($e) use (&$logged) {
            $logged[] = $e->message.' '.json_encode($e->context, JSON_UNESCAPED_UNICODE);
        });

        $ticket = $this->open();

        $this->assertSame($mode, $ticket->projectstasks_card_mode);
        $this->assertSame($card ? 'LF-'.$ticket->id : null, $ticket->fresh()->projectstasks_task_id);
        $this->assertSame($mida ? 'queued' : null, $ticket->fresh()->mida_automation['state'] ?? null);
        $this->assertNull($ticket->fresh()->escalated_at, 'opening a ticket is not an escalation');
        $this->assertSame([], array_values(array_filter($logged, fn ($l) => str_contains($l, 'interlock'))));
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('Como guardo', $line);
            $this->assertStringNotContainsString('Autor Sintético', $line);
        }
    }

    public function test_categories_mida_does_not_analyse_keep_their_card_at_submission(): void
    {
        $this->mida(true);
        $this->projectsTasks(true);
        $this->board();

        $ticket = $this->open('tecnico');

        $this->assertSame(SupportTicket::CARD_IMMEDIATE, $ticket->projectstasks_card_mode);
        $this->assertNull($ticket->fresh()->mida_automation);
        $this->assertSame('LF-'.$ticket->id, $ticket->fresh()->projectstasks_task_id);
    }

    public static function statesWhenProjectsTasksTurnsOn(): array
    {
        // [Mida state, status, card expected once ProjectsTasks is configured later]
        return [
            'queued' => ['queued', SupportTicket::STATUS_OPEN, true],
            // No human needed yet: the PR-3 triggers give it its card when someone acts on it.
            'answered' => ['answered', SupportTicket::STATUS_OPEN, false],
            'escalated' => ['escalated', SupportTicket::STATUS_IN_REVIEW, true],
            'resolved' => ['answered', SupportTicket::STATUS_RESOLVED, false],
            'closed' => ['invalidated', SupportTicket::STATUS_CLOSED, false],
        ];
    }

    #[DataProvider('statesWhenProjectsTasksTurnsOn')]
    public function test_deferred_tickets_created_before_projectstasks_is_configured_get_their_card_when_a_human_is_needed(string $state, string $status, bool $card): void
    {
        // Created with Mida on and ProjectsTasks off: deferred, no card anywhere yet.
        $this->mida(true);
        $this->projectsTasks(false);
        $ticket = $this->open();
        $this->assertSame(SupportTicket::CARD_ON_ESCALATION, $ticket->projectstasks_card_mode);
        SupportTicket::whereKey($ticket->id)->toBase()->update(['status' => $status,
            'mida_automation' => json_encode(['state' => $state, 'fingerprint' => 'x'])]);

        // Later ProjectsTasks is configured (Mida on or off).
        foreach ([true, false] as $midaLater) {
            $this->mida($midaLater);
            $this->projectsTasks(true);
            $this->board();
            $this->sweep();
        }

        $this->assertSame($card ? 'LF-'.$ticket->id : null, $ticket->fresh()->projectstasks_task_id);
        $this->assertSame(SupportTicket::CARD_ON_ESCALATION, $ticket->fresh()->projectstasks_card_mode, 'the mode never changes');
    }

    public function test_a_ticket_created_under_the_interlock_keeps_its_card_whatever_the_flags_do_later(): void
    {
        $this->mida(true);
        $this->projectsTasks(true);
        $this->board();
        $ticket = $this->open();
        // As the PR-1 interlock created it: `immediate`, with its card at submission.
        SupportTicket::whereKey($ticket->id)->toBase()->update(['projectstasks_card_mode' => SupportTicket::CARD_IMMEDIATE]);
        $this->sweep();
        $this->assertSame('LF-'.$ticket->id, $ticket->fresh()->projectstasks_task_id);

        // Mida answers and the author resolves it: the same card is updated, never a second one.
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'answered', 'fingerprint' => 'x'])]);
        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_RESOLVED]);
        $this->mida(false);
        $this->sweep();

        Http::assertSent(fn ($request) => $request->data()['event'] === 'status_changed' && $request->data()['ticket']['status'] === 'resolvido');
        $this->assertCount(1, Http::recorded()->filter(fn ($r) => $r[0]->data()['event'] === 'created'));
        $this->assertSame(SupportTicket::CARD_IMMEDIATE, $ticket->fresh()->projectstasks_card_mode);
    }

    public function test_legacy_tickets_behave_as_before(): void
    {
        $this->mida(true);
        $this->projectsTasks(true);
        $this->board();
        $legacy = SupportTicket::create(['user_id' => $this->author->id, 'category' => 'duvida', 'title' => 'Antigo',
            'description' => 'Sintético.', 'status' => SupportTicket::STATUS_OPEN]);

        $this->sweep();

        $this->assertNull($legacy->fresh()->projectstasks_card_mode);
        $this->assertSame('LF-'.$legacy->id, $legacy->fresh()->projectstasks_task_id);
    }

    public function test_an_answered_deferred_ticket_gets_no_card_and_nothing_is_sent_when_projectstasks_is_off(): void
    {
        $this->mida(true);
        $this->projectsTasks(false);
        Http::fake();
        $ticket = $this->open();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'answered', 'fingerprint' => 'x'])]);

        $this->assertFalse(ProjectsTasksTicketSync::allowsCard($ticket->fresh()));
        $this->sweep();
        Http::assertNothingSent();
    }

    public function test_concurrent_pushes_and_retries_still_give_one_card(): void
    {
        $this->mida(true);
        $this->projectsTasks(false);
        $ticket = $this->open();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'escalated', 'fingerprint' => 'x'])]);
        $this->projectsTasks(true);
        $events = [];
        Http::fake(['board.test/*' => function ($request) use ($ticket, &$events) {
            $events[] = $request->data()['event'];
            if (count($events) === 1) {
                return Http::response(['error' => 'down'], 503);
            }
            if (count($events) === 2) {
                // A second push (the request path) arrives while the sweep holds the ticket.
                $this->assertFalse(ProjectsTasksTicketSync::push($ticket->fresh()));
            }

            return Http::response(['ok' => true, 'taskId' => 'LF-'.$ticket->id], 201);
        }]);

        $this->sweep();
        $this->assertNull($ticket->fresh()->projectstasks_task_id);
        $this->sweep();
        $this->sweep();

        $this->assertSame(['created', 'created'], $events, 'one failed attempt, then one card');
        $this->assertSame('LF-'.$ticket->id, $ticket->fresh()->projectstasks_task_id);
        $this->assertTrue(Cache::lock('projectstasks-ticket:'.$ticket->id, 1)->get(), 'the lock was released');
    }

    public function test_the_card_mode_is_still_set_once(): void
    {
        $this->mida(true);
        $this->projectsTasks(true);
        $this->board();
        $ticket = $this->open();

        $this->expectException(\LogicException::class);
        $ticket->fresh()->forceFill(['projectstasks_card_mode' => SupportTicket::CARD_IMMEDIATE])->save();
    }

    public function test_the_payload_of_a_card_made_by_a_trigger_carries_no_ticket_text(): void
    {
        $this->mida(true);
        $this->projectsTasks(true);
        $this->board();
        $ticket = $this->open();
        Http::assertNothingSent();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'answered', 'fingerprint' => 'x'])]);

        // A manager reply (PR-3, D4) hands it to a human: its card now, once.
        $this->actingAs($this->ceo)->post(route('tickets.comment', $ticket->id), ['body' => 'Como guardo, explico já.'])->assertSessionHasNoErrors();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => array_keys($request->data()['ticket']) === ['id', 'reference', 'title', 'category', 'category_label',
            'technical', 'kind', 'status', 'status_label', 'url', 'author_role', 'created_at', 'has_attachment']
            && ! str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'Como guardo'));
        $this->assertSame(1, DB::table('support_ticket_comments')->count());
    }
}
