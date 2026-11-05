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
 * LF-100391 — the temporary interlock (TalkBawt #90): until Slice 2 PR-3, automatic Mida support
 * and the ProjectsTasks sync both on must not leave a ticket without its card. A ticket Mida
 * admits is created `immediate`, and a deferred ticket from before gets its card while open.
 * Synthetic data only; the board is Http::fake; no worker runs the Mida queue.
 */
class SupportTicketCardInterlockTest extends TestCase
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
        $this->assertTrue(ProjectsTasksTicketSync::$interlockUntilPr3, 'the interlock ships on');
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
            'MIDA on, ProjectsTasks on (interlock)' => [true, true, SupportTicket::CARD_IMMEDIATE, true],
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
        // Mida still analyses the ticket whenever it is on: the interlock only changes the card.
        $this->assertSame($mida ? 'queued' : null, $ticket->fresh()->mida_automation['state'] ?? null);
        $warnings = array_values(array_filter($logged, fn ($l) => str_contains($l, 'LF-100391 interlock')));
        $this->assertCount($mida && $projectsTasks ? 1 : 0, $warnings);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('Como guardo', $line);
            $this->assertStringNotContainsString('Autor Sintético', $line);
        }
    }

    public function test_categories_mida_does_not_analyse_are_unchanged_by_the_interlock(): void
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
            'answered (the C1/C2 gap until PR-3)' => ['answered', SupportTicket::STATUS_OPEN, true],
            'escalated' => ['escalated', SupportTicket::STATUS_IN_REVIEW, true],
            'resolved' => ['answered', SupportTicket::STATUS_RESOLVED, false],
            'closed' => ['invalidated', SupportTicket::STATUS_CLOSED, false],
        ];
    }

    #[DataProvider('statesWhenProjectsTasksTurnsOn')]
    public function test_deferred_tickets_created_before_projectstasks_is_configured_still_get_their_card(string $state, string $status, bool $card): void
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

    public function test_the_interlock_neither_creates_a_card_nor_reads_anything_when_projectstasks_is_off(): void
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
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'answered', 'fingerprint' => 'x'])]);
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
        $ticket->fresh()->forceFill(['projectstasks_card_mode' => SupportTicket::CARD_ON_ESCALATION])->save();
    }

    public function test_the_payload_is_unchanged_under_the_interlock(): void
    {
        $this->mida(true);
        $this->projectsTasks(true);
        $this->board();
        $this->open();

        Http::assertSent(fn ($request) => array_keys($request->data()['ticket']) === ['id', 'reference', 'title', 'category', 'category_label',
            'technical', 'kind', 'status', 'status_label', 'url', 'author_role', 'created_at', 'has_attachment']
            && ! str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'Como guardo'));
        $this->assertSame(0, DB::table('support_ticket_comments')->count());
    }
}
