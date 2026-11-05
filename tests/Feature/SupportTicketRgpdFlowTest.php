<?php

namespace Tests\Feature;

use App\Models\Proposal;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Models\User;
use App\Notifications\SupportTicketSiteAlertNotification;
use App\Services\RgpdConsentWithdrawalService;
use App\Services\Tickets\MidaAutomaticTicketSupport;
use App\Services\Tickets\ProjectsTasksTicketSync;
use App\Services\Tickets\TicketEscalation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * LF-100391 Slice 2 — a ticket anonymised by an RGPD consent withdrawal leaves the support flow
 * for good, in every card mode and whether it was anonymised before («NULL») or after the
 * «purged» Mida marker: no stale escalation, alert, new card or card update, whatever the flags.
 * A card confirmed before the anonymisation keeps its stored id. Tickets that merely look alike
 * (partial markers) and legitimate never-processed tickets keep the normal flow.
 * Synthetic data only; the board is Http::fake.
 */
class SupportTicketRgpdFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private User $ceo;

    /** What the fake board answers (one fake for the whole test: Http::fake stubs only add up). */
    private int $boardStatus = 201;

    private ?\Closure $duringRequest = null;

    private int $requests = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'SuperAdmin', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->author = User::factory()->create();
        $this->author->assignRole('Consultant');
        $this->ceo = User::factory()->create();
        $this->ceo->assignRole('CEO');
        Notification::fake();
        $this->flags(mida: true, projectsTasks: true);
        Http::fake(['board.test/*' => function ($request) {
            $this->requests++;
            if ($this->duringRequest) {
                ($this->duringRequest)();
            }

            return $this->boardStatus === 201
                ? Http::response(['ok' => true, 'taskId' => 'LF-'.$request->data()['ticket']['id']], 201)
                : Http::response(['error' => 'down'], $this->boardStatus);
        }]);
    }

    private function flags(bool $mida, bool $projectsTasks): void
    {
        config(['mida_ticket_support.enabled' => $mida,
            'services.projectstasks.tickets_url' => $projectsTasks ? 'https://board.test/api/ingest/tickets' : null,
            'services.projectstasks.tickets_secret' => $projectsTasks ? 'segredo-sintetico' : null,
            'services.projectstasks.tickets_project' => 'lf-seguros']);
    }

    /** Count only what is sent from now on. */
    private function board(int $status = 201): void
    {
        $this->boardStatus = $status;
        $this->requests = 0;
    }

    /**
     * A ticket of process 991 in the given card mode and Mida state (null = no record). Created
     * directly, so nothing has been sent to the board yet.
     */
    private function ticket(?string $mode, ?string $state, array $extra = []): SupportTicket
    {
        $ticket = SupportTicket::forceCreate(['user_id' => $this->author->id, 'category' => 'duvida',
            'title' => 'Dúvida do cliente', 'description' => 'Dados do cliente.', 'status' => SupportTicket::STATUS_OPEN,
            'proposal_id' => 991, 'projectstasks_card_mode' => $mode, ...$extra]);
        if ($state !== null) {
            if ($state === 'answered') {
                $answer = new SupportTicketComment;
                $answer->forceFill(['support_ticket_id' => $ticket->id, 'user_id' => null, 'mida_key' => hash('sha256', 'r'.$ticket->id),
                    'mida_provenance' => ['kind' => 'answer', 'fingerprint' => 'x'], 'body' => 'Resposta sintética.'])->save();
            }
            SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => $state,
                'fingerprint' => 'x', 'queued_at' => now()->toISOString(), 'notified' => true])]);
        }

        return $ticket->fresh();
    }

    /** The current anonymisation («purged» marker). */
    private function anonymise(): void
    {
        $proposal = new Proposal;
        $proposal->id = 991;
        (new ReflectionMethod(RgpdConsentWithdrawalService::class, 'anonymiseSupportTickets'))->invoke(null, $proposal);
    }

    /** An anonymisation from before the «purged» marker: the same columns, Mida record NULL. */
    private function anonymiseAsBefore(SupportTicket $ticket): void
    {
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_suggestion' => null, 'mida_automation' => null,
            'title' => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, 'description' => RgpdConsentWithdrawalService::PURGED_DESCRIPTION_NOTE,
            'page_url' => null, 'attachment_path' => null, 'attachment_name' => null, 'attachment_size' => null]);
        SupportTicketComment::where('support_ticket_id', $ticket->id)->whereNotNull('body')
            ->update(['body' => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, 'mida_provenance' => null]);
    }

    /** Everything that could hand the ticket to support or the board, twice, at once and 2 hours on. */
    private function everyRecoveryAndSync(SupportTicket $ticket): void
    {
        foreach ([0, 2] as $hours) {
            $this->travel($hours)->hours();
            foreach ([true, false] as $mida) {
                config(['mida_ticket_support.enabled' => $mida]);
                $this->artisan('tickets:escalate-stale-mida')->assertExitCode(0);
                $this->artisan('tickets:sync-projectstasks')->assertExitCode(0);
                ProjectsTasksTicketSync::push($ticket->fresh());
                TicketEscalation::pushCard($ticket->fresh());
                app(MidaAutomaticTicketSupport::class)->process($ticket->id, 'x');
            }
        }
    }

    private function assertLeftAlone(SupportTicket $ticket, ?string $card = null): void
    {
        $this->assertSame(0, $this->requests, 'nothing sent to the board');
        Notification::assertNothingSent();
        $this->assertSame($card, $ticket->fresh()->projectstasks_task_id);
        $this->assertTrue($ticket->fresh()->isAnonymised());
    }

    // ── Every mode, both anonymisations, both flag settings ──────────────────────────────

    public static function anonymisedTickets(): array
    {
        $cases = [];
        foreach (['deferred' => SupportTicket::CARD_ON_ESCALATION, 'immediate' => SupportTicket::CARD_IMMEDIATE, 'legacy (NULL mode)' => null] as $label => $mode) {
            foreach (['queued', 'answered', null] as $state) {
                foreach (['purged marker' => false, 'historic NULL' => true] as $how => $historic) {
                    foreach (['Mida on' => true, 'Mida off' => false] as $flag => $mida) {
                        $cases["$label, ".($state ?? 'no Mida record').", $how, $flag"] = [$mode, $state, $historic, $mida];
                    }
                }
            }
        }

        return $cases;
    }

    #[DataProvider('anonymisedTickets')]
    public function test_an_anonymised_ticket_gets_no_card_escalation_or_alert(?string $mode, ?string $state, bool $historic, bool $mida): void
    {
        $this->flags($mida, true);
        $ticket = $this->ticket($mode, $state);
        $historic ? $this->anonymiseAsBefore($ticket) : $this->anonymise();

        $this->everyRecoveryAndSync($ticket);

        $this->assertLeftAlone($ticket);
        $this->assertNull($ticket->fresh()->escalated_at);
    }

    public function test_projectstasks_configured_only_after_the_anonymisation_still_makes_no_card(): void
    {
        $this->flags(true, false);
        $deferred = $this->ticket(SupportTicket::CARD_ON_ESCALATION, null);
        $legacy = $this->ticket(null, 'answered');
        $this->anonymiseAsBefore($deferred);
        $this->anonymiseAsBefore($legacy);
        $this->flags(true, true);

        $this->everyRecoveryAndSync($deferred);
        $this->everyRecoveryAndSync($legacy);

        $this->assertLeftAlone($deferred);
        $this->assertLeftAlone($legacy);
    }

    public function test_a_ticket_escalated_before_the_anonymisation_gets_no_new_card(): void
    {
        $ticket = $this->ticket(SupportTicket::CARD_ON_ESCALATION, 'escalated',
            ['escalated_at' => now()->subHour(), 'escalation_reason' => TicketEscalation::MIDA_STALE]);
        $this->anonymise();

        $this->everyRecoveryAndSync($ticket);

        $this->assertLeftAlone($ticket);
        $this->assertSame(TicketEscalation::MIDA_STALE, $ticket->fresh()->escalation_reason, 'the record is kept');
    }

    public static function cardModes(): array
    {
        return ['deferred' => [SupportTicket::CARD_ON_ESCALATION], 'immediate' => [SupportTicket::CARD_IMMEDIATE], 'legacy' => [null]];
    }

    #[DataProvider('cardModes')]
    public function test_a_card_confirmed_before_the_anonymisation_keeps_its_id_and_gets_no_more_updates(?string $mode): void
    {
        $ticket = $this->ticket($mode, 'escalated', ['escalated_at' => now()]);
        $this->assertTrue(ProjectsTasksTicketSync::push($ticket));
        $this->assertSame('LF-'.$ticket->id, $ticket->fresh()->projectstasks_task_id);
        $this->anonymise();
        $this->board();
        Notification::fake();

        // Even a later status change by a manager is not sent to the board.
        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_IN_REVIEW])
            ->assertSessionHasNoErrors();
        Notification::fake();
        $this->everyRecoveryAndSync($ticket);

        $this->assertLeftAlone($ticket, 'LF-'.$ticket->id);
        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->fresh()->projectstasks_synced_status, 'the last confirmed status stays');
    }

    // ── The anonymisation racing a push (single process) ───────────────────────────────

    public function test_an_anonymisation_during_the_board_request_stores_no_card(): void
    {
        $ticket = $this->ticket(SupportTicket::CARD_ON_ESCALATION, 'escalated', ['escalated_at' => now()]);
        $logged = [];
        $this->app['events']->listen(\Illuminate\Log\Events\MessageLogged::class, function ($e) use (&$logged) {
            $logged[] = $e->message.' '.json_encode($e->context, JSON_UNESCAPED_UNICODE);
        });
        // Committed while the request is out; the board then confirms.
        $this->duringRequest = fn () => $this->anonymise();

        $this->assertFalse(ProjectsTasksTicketSync::push($ticket));
        $this->assertSame(1, $this->requests);
        $this->duringRequest = null;
        $this->board();
        $this->everyRecoveryAndSync($ticket);

        // Local guarantee only: the one request already sent may have made a card on the board.
        $this->assertSame(0, $this->requests, 'no retry after the anonymisation');
        $this->assertNull($ticket->fresh()->projectstasks_task_id);
        $this->assertNull($ticket->fresh()->projectstasks_synced_status);
        $this->assertNotEmpty(array_filter($logged, fn ($l) => str_contains($l, 'anonymised meanwhile') && str_contains($l, '"ticket_id":'.$ticket->id)));
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('Dúvida do cliente', $line);
        }
    }

    public function test_a_board_failure_then_an_anonymisation_is_never_retried(): void
    {
        $ticket = $this->ticket(SupportTicket::CARD_IMMEDIATE, null);
        $this->board(503);
        $this->assertFalse(ProjectsTasksTicketSync::push($ticket));
        $this->assertSame(1, $this->requests);
        $this->anonymise();
        $this->board();

        $this->everyRecoveryAndSync($ticket);

        $this->assertSame(0, $this->requests);
        $this->assertNull($ticket->fresh()->projectstasks_task_id);
    }

    // ── What must keep working ──────────────────────────────────────────────────────────

    public static function lookAlikes(): array
    {
        return [
            'never processed, no markers' => [[]],
            'title placeholder only' => [['title' => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER]],
            'description note only' => [['description' => RgpdConsentWithdrawalService::PURGED_DESCRIPTION_NOTE]],
            'both, but no process' => [['title' => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
                'description' => RgpdConsentWithdrawalService::PURGED_DESCRIPTION_NOTE, 'proposal_id' => null]],
            'both, other case' => [['title' => 'removido', 'description' => RgpdConsentWithdrawalService::PURGED_DESCRIPTION_NOTE]],
        ];
    }

    #[DataProvider('lookAlikes')]
    public function test_a_legitimate_ticket_mida_never_processed_is_still_recovered(array $columns): void
    {
        // Deferred, its «queued» write failed (NULL record): the stale recovery hands it to a human.
        $ticket = $this->ticket(SupportTicket::CARD_ON_ESCALATION, null, $columns);
        $this->assertFalse($ticket->isAnonymised());
        $this->travel(31)->minutes();

        $this->artisan('tickets:escalate-stale-mida')->assertExitCode(0);
        $this->artisan('tickets:escalate-stale-mida')->assertExitCode(0);
        $this->artisan('tickets:sync-projectstasks')->assertExitCode(0);

        $this->assertSame(TicketEscalation::MIDA_STALE, $ticket->fresh()->escalation_reason);
        $this->assertSame('LF-'.$ticket->id, $ticket->fresh()->projectstasks_task_id);
        $this->assertSame(1, $this->requests);
        Notification::assertSentTo($this->ceo, SupportTicketSiteAlertNotification::class,
            fn ($n) => $n->event === SupportTicketSiteAlertNotification::ESCALATED);
    }

    public function test_the_sql_and_php_forms_of_the_marker_agree(): void
    {
        $rows = [];
        foreach (array_merge(self::lookAlikes(), ['anonymised' => [['title' => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
            'description' => RgpdConsentWithdrawalService::PURGED_DESCRIPTION_NOTE]]]) as [$columns]) {
            $rows[] = $this->ticket(SupportTicket::CARD_IMMEDIATE, null, $columns);
        }

        $kept = SupportTicket::query()->whereNotAnonymised()->pluck('id')->sort()->values()->all();

        $this->assertSame(collect($rows)->reject(fn ($t) => $t->isAnonymised())->pluck('id')->sort()->values()->all(), $kept);
        $this->assertCount(count($rows) - 1, $kept);
    }

    public function test_an_anonymised_ticket_takes_no_mida_work_feedback_or_escalation_trigger(): void
    {
        $ticket = $this->ticket(SupportTicket::CARD_ON_ESCALATION, 'answered');
        $answer = $ticket->comments()->whereNotNull('mida_key')->sole();
        $this->anonymise();

        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id), ['comment_id' => $answer->id, 'feedback' => 'unresolved'])
            ->assertSessionHasErrors('feedback');
        $this->actingAs($this->author)->post(route('tickets.comment', $ticket->id), ['body' => 'Olá.'])->assertSessionHasNoErrors();
        app(MidaAutomaticTicketSupport::class)->schedule($ticket->fresh());

        $this->assertNull($ticket->fresh()->escalated_at);
        $this->assertSame('purged', $ticket->fresh()->mida_automation['state']);
        Notification::assertNotSentTo($this->ceo, SupportTicketSiteAlertNotification::class,
            fn ($n) => $n->event === SupportTicketSiteAlertNotification::ESCALATED);
        $this->assertSame(0, $this->requests);
    }
}
