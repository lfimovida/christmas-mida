<?php

namespace Tests\Feature;

use App\Console\Commands\CloseUnansweredMidaTickets;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Models\User;
use App\Notifications\SupportTicketSiteAlertNotification;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\RgpdConsentWithdrawalService;
use App\Services\Tickets\MidaAutomaticTicketSupport;
use App\Services\Tickets\TicketEscalation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Tests\TestCase;

/**
 * LF-100391 Slice 2, PR-4 (D5–D8): one reminder 120 h after a published Mida answer the author
 * did not react to, then closure with closure_reason=no_reply at 168 h. Any human reaction, an
 * escalation or an anonymisation stops the cycle. Synthetic data; the board is Http::fake.
 */
class SupportTicketMidaLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private User $ceo;

    private object $provider;

    private CarbonImmutable $published;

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
        config(['app.timezone' => 'Europe/Lisbon', 'mida_ticket_support.enabled' => true, 'services.mida.enabled' => true,
            'mida_ticket_support.publish_answers' => true, 'mida_ticket_support.inform_escalation' => false,
            'services.projectstasks.tickets_url' => 'https://board.test/api/ingest/tickets',
            'services.projectstasks.tickets_secret' => 'segredo-sintetico', 'services.projectstasks.tickets_project' => 'lf-seguros']);
        date_default_timezone_set('Europe/Lisbon');
        $this->provider = new class implements MidaProvider
        {
            public int $calls = 0;

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;

                throw new \RuntimeException('no Mida call expected');
            }

            public function name(): string
            {
                return 'synthetic';
            }
        };
        $this->app->instance(MidaProvider::class, $this->provider);
        Http::fake(['board.test/*' => fn ($request) => Http::response(['ok' => true, 'taskId' => 'LF-'.$request->data()['ticket']['id']], 201)]);
        $this->published = CarbonImmutable::parse('2026-06-01 10:00:00', 'UTC');
    }

    /** A «Dúvida» ticket (deferred card) with Mida's answer published at $this->published. */
    private function answeredTicket(?CarbonImmutable $at = null): array
    {
        $this->travelTo($at ?? $this->published);
        $this->actingAs($this->author)->post(route('tickets.store'), ['category' => 'duvida',
            'title' => 'Como guardo um rascunho?', 'description' => 'Quero guardar e continuar depois.'])->assertSessionHasNoErrors();
        $ticket = SupportTicket::where('user_id', $this->author->id)->latest('id')->firstOrFail();
        $this->assertSame(SupportTicket::CARD_ON_ESCALATION, $ticket->projectstasks_card_mode);
        $fingerprint = MidaAutomaticTicketSupport::fingerprint($ticket);
        $answer = new SupportTicketComment;
        $answer->forceFill(['support_ticket_id' => $ticket->id, 'user_id' => null, 'mida_key' => hash('sha256', 'a'.$ticket->id),
            'mida_provenance' => ['kind' => 'answer', 'fingerprint' => $fingerprint, 'rule_id' => null, 'sources' => []],
            'body' => 'Resposta sintética.'])->save();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'answered',
            'fingerprint' => $fingerprint, 'completed_at' => now()->toISOString(), 'notified' => true, 'author_informed' => true])]);

        return [$ticket->fresh(), $answer];
    }

    private function runAt(CarbonImmutable $at, int $exit = 0): void
    {
        $this->travelTo($at);
        $this->artisan('tickets:close-unanswered-mida')->assertExitCode($exit);
    }

    private function after(int $hours, int $minutes = 0, int $seconds = 0): CarbonImmutable
    {
        // In the app timezone, as now() is in production: DATETIME columns store that wall-clock time.
        return $this->published->addHours($hours)->addMinutes($minutes)->addSeconds($seconds)->setTimezone(config('app.timezone'));
    }

    private function reminders(): int
    {
        return Notification::sent($this->author, SupportTicketSiteAlertNotification::class,
            fn ($n) => $n->event === SupportTicketSiteAlertNotification::REMINDER)->count();
    }

    private function assertUntouched(SupportTicket $ticket, string $status = SupportTicket::STATUS_OPEN): void
    {
        $ticket = $ticket->fresh();
        $this->assertSame($status, $ticket->status);
        $this->assertNull($ticket->closure_reason);
        $this->assertArrayNotHasKey('reminded_at', $ticket->mida_automation ?? []);
        $this->assertSame(0, $this->reminders());
    }

    private function assertClosedNoReply(SupportTicket $ticket): void
    {
        $ticket = $ticket->fresh();
        $this->assertSame(SupportTicket::STATUS_CLOSED, $ticket->status);
        $this->assertSame('no_reply', $ticket->closure_reason);
        $this->assertNotNull($ticket->closed_at);
        $this->assertNull($ticket->resolved_at);
        $this->assertNull($ticket->escalated_at, 'a closure is not an escalation');
        $this->assertSame('answered', $ticket->mida_automation['state'], 'the Mida record is kept');
        $note = $ticket->comments()->reorder()->latest('id')->first();
        $this->assertSame(CloseUnansweredMidaTickets::CLOSURE_NOTE, $note->body);
        $this->assertNull($note->user_id);
        $this->assertSame([SupportTicket::STATUS_OPEN, SupportTicket::STATUS_CLOSED], [$note->status_from, $note->status_to]);
        $this->assertSame(1, $ticket->comments()->whereNotNull('mida_key')->count(), 'the answer is preserved');
        Http::assertNothingSent();
    }

    // ── D5: reminder ───────────────────────────────────────────────────────────────────

    public function test_1_no_reminder_at_119h59(): void
    {
        [$ticket] = $this->answeredTicket();

        $this->runAt($this->after(119, 59));
        $this->runAt($this->after(119, 59, 59));

        $this->assertUntouched($ticket);
    }

    public function test_2_one_reminder_at_exactly_120h_with_no_ticket_content(): void
    {
        [$ticket] = $this->answeredTicket();

        $this->runAt($this->after(120));

        $this->assertSame(1, $this->reminders());
        $sent = Notification::sent($this->author, SupportTicketSiteAlertNotification::class)->first();
        $payload = json_encode($sent->toArray($this->author));
        $this->assertStringContainsString($ticket->reference(), $payload);
        $this->assertStringNotContainsString('rascunho', $payload);
        $this->assertStringNotContainsString('Resposta sintética', $payload);
        $this->assertSame($this->after(120)->toISOString(), $ticket->fresh()->mida_automation['reminded_at']);
        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_3_repeated_runs_send_one_reminder(): void
    {
        [$ticket] = $this->answeredTicket();

        $this->runAt($this->after(120));
        $this->runAt($this->after(120, 0, 1));
        $this->runAt($this->after(150));

        $this->assertSame(1, $this->reminders());
    }

    public function test_3b_the_notification_key_holds_even_if_the_marker_is_lost(): void
    {
        Notification::swap(new \Illuminate\Notifications\ChannelManager($this->app)); // the real database channel
        [$ticket] = $this->answeredTicket();

        $this->runAt($this->after(120));
        $audit = $ticket->fresh()->mida_automation;
        unset($audit['reminded_at']);
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode($audit)]);
        $this->runAt($this->after(121));

        $this->assertSame(1, $this->author->notifications()->where('data->type', SupportTicketSiteAlertNotification::REMINDER)->count());
    }

    // ── D5: closure ────────────────────────────────────────────────────────────────────

    public function test_4_still_open_at_167h59(): void
    {
        [$ticket] = $this->answeredTicket();

        $this->runAt($this->after(120));
        $this->runAt($this->after(167, 59, 59));

        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->closure_reason);
    }

    public function test_5_closed_no_reply_at_exactly_168h_and_no_feedback_afterwards(): void
    {
        [$ticket, $answer] = $this->answeredTicket();

        $this->runAt($this->after(120));
        $this->runAt($this->after(168));

        $this->assertClosedNoReply($ticket);
        $this->assertSame(1, $this->reminders());
        // D6: no feedback and no reply from the author on the closed ticket.
        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id), ['comment_id' => $answer->id, 'feedback' => 'resolved'])
            ->assertSessionHasErrors('feedback');
        $this->actingAs($this->author)->post(route('tickets.comment', $ticket->id), ['body' => 'Afinal...'])
            ->assertSessionHasErrors('body');
        $this->assertSame('no_reply', $ticket->fresh()->closure_reason);
        // No late reminder or second closure.
        $this->runAt($this->after(200));
        $this->assertSame(1, $this->reminders());
        $this->assertSame(1, $ticket->comments()->where('status_to', SupportTicket::STATUS_CLOSED)->count());
        $this->assertSame(0, $this->provider->calls);
    }

    public function test_6_a_late_first_run_after_168h_closes_without_a_reminder(): void
    {
        [$ticket] = $this->answeredTicket();

        $this->runAt($this->after(240));

        $this->assertClosedNoReply($ticket);
        $this->assertSame(0, $this->reminders());
    }

    // ── Human reactions stop the cycle ────────────────────────────────────────────────

    public function test_7_an_author_reply_before_the_reminder(): void
    {
        [$ticket] = $this->answeredTicket();
        $this->travelTo($this->after(10));
        $this->actingAs($this->author)->post(route('tickets.comment', $ticket->id), ['body' => 'Ainda não consigo.'])->assertSessionHasNoErrors();

        $this->runAt($this->after(120));
        $this->runAt($this->after(168));

        $this->assertSame(TicketEscalation::AUTHOR_COMMENT, $ticket->fresh()->escalation_reason);
        $this->assertUntouched($ticket);
    }

    public function test_8_an_author_reply_after_the_reminder_and_before_the_closure(): void
    {
        [$ticket] = $this->answeredTicket();
        $this->runAt($this->after(120));
        $this->travelTo($this->after(130));
        $this->actingAs($this->author)->post(route('tickets.comment', $ticket->id), ['body' => 'Ainda não consigo.'])->assertSessionHasNoErrors();

        $this->runAt($this->after(168));

        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->closure_reason);
        $this->assertSame(1, $this->reminders());
    }

    public function test_9_resolved(): void
    {
        [$ticket, $answer] = $this->answeredTicket();
        $this->travelTo($this->after(130));
        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id), ['comment_id' => $answer->id, 'feedback' => 'resolved'])->assertSessionHasNoErrors();
        Notification::fake();

        $this->runAt($this->after(168));

        $this->assertUntouched($ticket, SupportTicket::STATUS_RESOLVED);
    }

    public function test_10_not_resolved(): void
    {
        [$ticket, $answer] = $this->answeredTicket();
        $this->travelTo($this->after(1));
        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id), ['comment_id' => $answer->id, 'feedback' => 'unresolved'])->assertSessionHasNoErrors();

        $this->runAt($this->after(120));
        $this->runAt($this->after(168));

        $this->assertSame(TicketEscalation::AUTHOR_UNRESOLVED, $ticket->fresh()->escalation_reason);
        $this->assertUntouched($ticket);
    }

    public function test_11_a_manager_reply_or_status_change(): void
    {
        [$replied] = $this->answeredTicket();
        [$moved] = $this->answeredTicket();
        $this->travelTo($this->after(5));
        $this->actingAs($this->ceo)->post(route('tickets.comment', $replied->id), ['body' => 'Vou ver.'])->assertSessionHasNoErrors();
        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $moved->id), ['status' => SupportTicket::STATUS_IN_REVIEW])->assertSessionHasNoErrors();
        Notification::fake();

        $this->runAt($this->after(120));
        $this->runAt($this->after(168));

        $this->assertSame(TicketEscalation::MANAGER_COMMENT, $replied->fresh()->escalation_reason);
        $this->assertSame(TicketEscalation::MANAGER_STATUS, $moved->fresh()->escalation_reason);
        $this->assertUntouched($replied);
        $this->assertUntouched($moved, SupportTicket::STATUS_IN_REVIEW);
    }

    public function test_11b_an_assignment_alone_neither_starts_nor_stops_the_cycle(): void
    {
        // Queued: the assignment invalidates Mida's work, so no answer and no cycle.
        $this->travelTo($this->published);
        $this->actingAs($this->author)->post(route('tickets.store'), ['category' => 'duvida', 'title' => 'Outra dúvida', 'description' => 'Texto.']);
        $queued = SupportTicket::latest('id')->firstOrFail();
        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $queued->id), ['status' => SupportTicket::STATUS_OPEN, 'assigned_to' => $this->ceo->id])->assertSessionHasNoErrors();
        $this->assertSame('invalidated', $queued->fresh()->mida_automation['state']);
        // Answered (Q5): an assignment alone is not a reaction, the cycle goes on.
        [$answered] = $this->answeredTicket();
        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $answered->id), ['status' => SupportTicket::STATUS_OPEN, 'assigned_to' => $this->ceo->id])->assertSessionHasNoErrors();

        $this->runAt($this->after(168));

        $this->assertSame(SupportTicket::STATUS_OPEN, $queued->fresh()->status);
        $this->assertNull($queued->fresh()->closure_reason);
        $this->assertSame('no_reply', $answered->fresh()->closure_reason);
    }

    public function test_12_escalated_and_invalidated_records_are_left_alone(): void
    {
        [$escalated] = $this->answeredTicket();
        [$invalidated] = $this->answeredTicket();
        $old = $this->published->toISOString();
        SupportTicket::whereKey($escalated->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'escalated',
            'reason' => 'author_unresolved', 'completed_at' => $old]), 'escalated_at' => $this->published, 'escalation_reason' => TicketEscalation::AUTHOR_UNRESOLVED]);
        // invalidated = a human change to a ticket Mida had not answered yet (never escalated_at).
        SupportTicket::whereKey($invalidated->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'invalidated',
            'reason' => 'ticket_changed', 'completed_at' => $old])]);

        $this->runAt($this->after(120));
        $this->runAt($this->after(168));

        $this->assertUntouched($escalated);
        $this->assertUntouched($invalidated);
        $this->assertNull($invalidated->fresh()->escalated_at);
        $this->assertSame(TicketEscalation::AUTHOR_UNRESOLVED, $escalated->fresh()->escalation_reason);
    }

    public function test_12b_immediate_and_pre_slice2_tickets_are_not_in_the_cycle(): void
    {
        [$ticket] = $this->answeredTicket();
        // Q4: only deferred-card tickets; an `immediate` or NULL ticket already has its card flow.
        foreach (['immediate', null] as $mode) {
            SupportTicket::whereKey($ticket->id)->toBase()->update(['projectstasks_card_mode' => $mode]);
            $this->runAt($this->after(168));
            $this->assertUntouched($ticket);
        }
    }

    // ── D8: flag off ──────────────────────────────────────────────────────────────────

    public function test_13_the_cycle_runs_with_the_flag_turned_off_and_starts_no_mida_work(): void
    {
        [$ticket] = $this->answeredTicket();
        config(['mida_ticket_support.enabled' => false, 'services.mida.enabled' => false]);

        $this->runAt($this->after(120));
        $this->assertSame(1, $this->reminders());
        $this->runAt($this->after(168));

        $this->assertClosedNoReply($ticket);
        $this->assertSame(0, $this->provider->calls);
    }

    // ── Anonymisation ─────────────────────────────────────────────────────────────────

    public function test_14_an_anonymised_ticket_purged_marker_gets_no_reminder_or_closure(): void
    {
        [$before] = $this->answeredTicket();
        [$after] = $this->answeredTicket();
        $this->runAt($this->after(120));
        $this->assertSame(2, $this->reminders());
        Notification::fake();
        foreach ([$before, $after] as $ticket) {
            SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'purged']),
                'title' => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, 'description' => RgpdConsentWithdrawalService::PURGED_DESCRIPTION_NOTE]);
        }

        $this->runAt($this->after(168));

        $this->assertUntouched($before);
        $this->assertUntouched($after);
    }

    public function test_14b_purged_before_the_reminder(): void
    {
        [$ticket] = $this->answeredTicket();
        $audit = $ticket->mida_automation;
        // A purge marker whatever else the record holds.
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode([...$audit, 'state' => 'purged'])]);

        $this->runAt($this->after(120));
        $this->runAt($this->after(168));

        $this->assertUntouched($ticket);
    }

    public function test_15_a_ticket_anonymised_before_the_marker_with_null_state(): void
    {
        [$ticket] = $this->answeredTicket();
        // Placeholder pair, but the Mida record kept its «answered» state (older purge).
        SupportTicket::whereKey($ticket->id)->toBase()->update(['title' => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
            'description' => RgpdConsentWithdrawalService::PURGED_DESCRIPTION_NOTE]);
        [$nullRecord] = $this->answeredTicket();
        SupportTicket::whereKey($nullRecord->id)->toBase()->update(['mida_automation' => null, 'title' => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
            'description' => RgpdConsentWithdrawalService::PURGED_DESCRIPTION_NOTE]);

        $this->runAt($this->after(120));
        $this->runAt($this->after(168));

        $this->assertUntouched($ticket);
        $this->assertUntouched($nullRecord);
    }

    // ── 16: serialised with a human action (process-level races in the concurrency test) ─

    public function test_16_the_author_acting_right_after_the_closure_is_refused_and_before_it_wins(): void
    {
        [$closed, $closedAnswer] = $this->answeredTicket();
        [$kept, $keptAnswer] = $this->answeredTicket();
        $this->travelTo($this->after(168));
        // Same instant: the author's «Não resolvido» commits first on one ticket, the command on the other.
        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $kept->id), ['comment_id' => $keptAnswer->id, 'feedback' => 'unresolved'])->assertSessionHasNoErrors();
        $this->artisan('tickets:close-unanswered-mida')->assertExitCode(0);
        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $closed->id), ['comment_id' => $closedAnswer->id, 'feedback' => 'unresolved'])
            ->assertSessionHasErrors('feedback');

        $this->assertSame('no_reply', $closed->fresh()->closure_reason);
        $this->assertNull($closed->fresh()->escalated_at);
        $this->assertNull($kept->fresh()->closure_reason);
        $this->assertSame(TicketEscalation::AUTHOR_UNRESOLVED, $kept->fresh()->escalation_reason);
    }

    public function test_16b_a_comment_left_without_escalation_before_pr3_stops_the_cycle(): void
    {
        [$ticket] = $this->answeredTicket();
        SupportTicketComment::create(['support_ticket_id' => $ticket->id, 'user_id' => $this->author->id, 'body' => 'Escrito antes do PR-3.']);

        $this->runAt($this->after(168));

        $this->assertUntouched($ticket);
    }

    // ── 17: UTC and Europe/Lisbon DST ─────────────────────────────────────────────────

    public function test_17_spring_forward_counts_real_hours(): void
    {
        // Published Fri 27/03 12:00 UTC (12:00 in Lisbon); clocks go forward Sun 29/03.
        $this->published = CarbonImmutable::parse('2026-03-27 12:00:00', 'UTC');
        [$ticket] = $this->answeredTicket();

        // 01/04 12:59:59 in Lisbon is 120h59 on the wall clock, but 119h59m59s real.
        $this->runAt(CarbonImmutable::parse('2026-04-01 12:59:59', 'Europe/Lisbon'));
        $this->assertSame(0, $this->reminders());
        $this->runAt(CarbonImmutable::parse('2026-04-01 13:00:00', 'Europe/Lisbon'));
        $this->assertSame(1, $this->reminders());
    }

    public function test_17b_fall_back_counts_real_hours(): void
    {
        // Published Tue 20/10 12:00 UTC (13:00 in Lisbon); clocks go back Sun 25/10.
        $this->published = CarbonImmutable::parse('2026-10-20 12:00:00', 'UTC');
        [$ticket] = $this->answeredTicket();
        $this->runAt($this->after(120));

        // 27/10 11:59:59 in Lisbon is 166h59 on the wall clock, 167h59m59s real.
        $this->runAt(CarbonImmutable::parse('2026-10-27 11:59:59', 'Europe/Lisbon'));
        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->fresh()->status);
        $this->runAt(CarbonImmutable::parse('2026-10-27 12:00:00', 'Europe/Lisbon'));
        $this->assertSame('no_reply', $ticket->fresh()->closure_reason);
    }

    // ── 18: notification failure ───────────────────────────────────────────────────────

    public function test_18_a_failed_reminder_keeps_nothing_and_the_next_run_sends_it_once(): void
    {
        [$ticket] = $this->answeredTicket();
        $fake = new class extends NotificationFake
        {
            public int $failures = 1;

            public function sendNow($notifiables, $notification, ?array $channels = null)
            {
                if ($this->failures-- > 0) {
                    throw new \RuntimeException('synthetic notification failure');
                }
                parent::sendNow($notifiables, $notification, $channels);
            }
        };
        Notification::swap($fake);

        $this->runAt($this->after(120), 1);
        $this->assertArrayNotHasKey('reminded_at', $ticket->fresh()->mida_automation);
        $this->assertSame(0, $this->reminders());

        $this->runAt($this->after(120, 15));
        $this->runAt($this->after(120, 30));
        $this->assertSame(1, $this->reminders());
        $this->assertSame($this->after(120, 15)->toISOString(), $ticket->fresh()->mida_automation['reminded_at']);
    }

    // ── Reopening (PR-4 adjustment, 05/11) ────────────────────────────────────────────

    private function reopen(SupportTicket $ticket, string $status = SupportTicket::STATUS_OPEN): void
    {
        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $ticket->id), ['status' => $status])->assertSessionHasNoErrors();
    }

    /** @return array<int, string> the created/status_changed events sent to the board */
    private function boardEvents(): array
    {
        return Http::recorded()->map(fn ($r) => $r[0]->data()['event'])->values()->all();
    }

    public function test_reopening_a_no_reply_ticket_clears_the_current_closure_and_escalates_d4(): void
    {
        [$ticket] = $this->answeredTicket();
        $this->runAt($this->after(120));
        $this->runAt($this->after(168));
        $this->travelTo($this->after(170));

        $this->reopen($ticket);

        $fresh = $ticket->fresh();
        $this->assertSame(SupportTicket::STATUS_OPEN, $fresh->status);
        $this->assertNull($fresh->closure_reason);
        $this->assertNull($fresh->closed_at);
        // D4 (PR-3): the reopen hands it to a human, with its card.
        $this->assertSame(TicketEscalation::MANAGER_STATUS, $fresh->escalation_reason);
        $this->assertSame($this->after(170)->getTimestamp(), $fresh->escalated_at->getTimestamp());
        $this->assertSame('escalated', $fresh->mida_automation['state']);
        $this->assertSame(['created'], $this->boardEvents());
    }

    public function test_reopening_keeps_the_previous_closure_in_the_history(): void
    {
        [$ticket] = $this->answeredTicket();
        $this->runAt($this->after(168));
        $this->travelTo($this->after(170));

        $this->reopen($ticket);

        $comments = $ticket->comments()->get();
        $closure = $comments->firstWhere('body', CloseUnansweredMidaTickets::CLOSURE_NOTE);
        $this->assertSame([SupportTicket::STATUS_OPEN, SupportTicket::STATUS_CLOSED], [$closure->status_from, $closure->status_to]);
        $this->assertSame($this->after(168)->getTimestamp(), $closure->created_at->getTimestamp());
        $reopened = $comments->last();
        $this->assertSame([SupportTicket::STATUS_CLOSED, SupportTicket::STATUS_OPEN], [$reopened->status_from, $reopened->status_to]);
        $this->assertSame($this->ceo->id, $reopened->user_id);
        // Structured too, and kept through the PR-3 escalation that rewrote the Mida record.
        $this->assertSame($this->after(168)->toISOString(), $ticket->fresh()->mida_automation['closed_no_reply_at']);
        $this->assertSame(1, $comments->whereNotNull('mida_key')->count(), 'the Mida answer is kept');
    }

    public function test_no_new_reminder_or_closure_after_a_reopen(): void
    {
        [$open] = $this->answeredTicket();
        [$review] = $this->answeredTicket();
        $this->runAt($this->after(120));
        $this->runAt($this->after(168));
        $this->reopen($open);
        $this->reopen($review, SupportTicket::STATUS_IN_REVIEW);
        Notification::fake();

        foreach ([288, 336, 1000] as $hours) {
            $this->runAt($this->after($hours));
        }

        $this->assertSame(0, $this->reminders());
        $this->assertSame(SupportTicket::STATUS_OPEN, $open->fresh()->status);
        $this->assertSame(SupportTicket::STATUS_IN_REVIEW, $review->fresh()->status);
        $this->assertNull($open->fresh()->closure_reason);
        $this->assertNull($review->fresh()->closure_reason);
    }

    public function test_the_closure_marker_alone_prevents_a_second_cycle(): void
    {
        // Defence in depth: even with no escalation and the answer as the last word again.
        [$ticket] = $this->answeredTicket();
        $this->runAt($this->after(168));
        $ticket->comments()->whereNull('mida_key')->delete();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['status' => SupportTicket::STATUS_OPEN, 'closure_reason' => null, 'closed_at' => null]);
        Notification::fake();

        $this->runAt($this->after(400));

        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->fresh()->status);
        $this->assertSame(0, $this->reminders());
    }

    public function test_leaving_a_no_reply_closure_for_resolved_also_clears_it_without_escalating(): void
    {
        [$ticket] = $this->answeredTicket();
        $this->runAt($this->after(168));

        $this->reopen($ticket, SupportTicket::STATUS_RESOLVED);

        $fresh = $ticket->fresh();
        $this->assertNull($fresh->closure_reason);
        $this->assertNull($fresh->closed_at);
        $this->assertNotNull($fresh->resolved_at);
        $this->assertNull($fresh->escalated_at, 'a resolution is not a D4 hand-off');
    }

    public function test_reopening_tickets_closed_for_other_reasons(): void
    {
        // A Mida-answered ticket a manager closed by hand, and an ordinary ticket outside Mida.
        [$answered] = $this->answeredTicket();
        $this->actingAs($this->author)->post(route('tickets.store'), ['category' => 'pedido', 'title' => 'Um pedido', 'description' => 'Texto.']);
        $plain = SupportTicket::latest('id')->firstOrFail();
        $this->travelTo($this->after(10));
        $this->reopen($answered, SupportTicket::STATUS_CLOSED);
        $this->reopen($plain, SupportTicket::STATUS_CLOSED);
        $this->assertNull($answered->fresh()->closure_reason, 'a manual closure has no automatic reason');
        $this->assertNotNull($answered->fresh()->closed_at);

        $this->travelTo($this->after(20));
        $this->reopen($answered);
        $this->reopen($plain);

        foreach ([$answered, $plain] as $ticket) {
            $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->fresh()->status);
            $this->assertNull($ticket->fresh()->closed_at);
            $this->assertNull($ticket->fresh()->closure_reason);
        }
        $this->assertSame(TicketEscalation::MANAGER_STATUS, $answered->fresh()->escalation_reason, 'D4 as before');
        $this->assertNull($plain->fresh()->escalated_at, 'not in the Mida flow: no escalation');
        $this->runAt($this->after(400));
        $this->assertSame(SupportTicket::STATUS_OPEN, $answered->fresh()->status);
        $this->assertNull($answered->fresh()->closure_reason);
    }

    // ── completed_at: canonical UTC only (review of 909cbdbaf, LOW) ───────────────────

    private function setCompletedAt(SupportTicket $ticket, mixed $value): void
    {
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode([...$ticket->mida_automation, 'completed_at' => $value])]);
    }

    public static function nonCanonicalCompletedAt(): array
    {
        return [
            'impossible date' => ['2026-02-30T00:00:00.000000Z'],
            'impossible hour' => ['2026-05-01T24:00:00.000000Z'],
            'relative expression' => ['10 days ago'],
            'RFC 2822' => ['Mon, 01 Jun 2026 10:00:00 +0000'],
            'RFC 3339 without fraction' => ['2026-06-01T10:00:00Z'],
            'milliseconds' => ['2026-06-01T10:00:00.000Z'],
            'offset +00:00' => ['2026-06-01T10:00:00.000000+00:00'],
            'offset +01:00' => ['2026-06-01T11:00:00.000000+01:00'],
            'lower-case z' => ['2026-06-01T10:00:00.000000z'],
            'space separator' => ['2026-06-01 10:00:00.000000Z'],
            'trailing newline' => ["2026-06-01T10:00:00.000000Z\n"],
            'leading space' => [' 2026-06-01T10:00:00.000000Z'],
            'number' => [1780308000],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonCanonicalCompletedAt')]
    public function test_a_non_canonical_completed_at_is_ignored_safely(mixed $value): void
    {
        [$ticket] = $this->answeredTicket();
        $this->setCompletedAt($ticket, $value);

        $this->runAt($this->after(121));
        $this->runAt($this->after(400)); // a late scheduler would otherwise close at once

        $this->assertUntouched($ticket);
        $this->assertSame($value, $ticket->fresh()->mida_automation['completed_at'], 'left as it was, not normalised');
    }

    public function test_a_canonical_completed_at_keeps_the_exact_thresholds(): void
    {
        [$ticket] = $this->answeredTicket();
        // Microsecond precision: published half a second after the hour.
        $this->setCompletedAt($ticket, '2026-06-01T10:00:00.500000Z');

        $this->runAt($this->after(120));
        $this->assertSame(0, $this->reminders(), '0.5 s early');
        $this->runAt($this->after(120)->addMicroseconds(500000));
        $this->assertSame(1, $this->reminders());
        $this->runAt($this->after(168));
        $this->assertNull($ticket->fresh()->closure_reason, '0.5 s early');
        $this->runAt($this->after(168)->addMicroseconds(500000));
        $this->assertSame('no_reply', $ticket->fresh()->closure_reason);
    }

    public function test_the_writers_produce_the_canonical_form(): void
    {
        [$ticket] = $this->answeredTicket();
        $this->travelTo(CarbonImmutable::parse('2026-07-01 12:34:56.123456', 'Europe/Lisbon'));

        $this->assertSame('2026-07-01T11:34:56.123456Z', now()->toISOString());
        $this->assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/', $ticket->mida_automation['completed_at']);
    }

    public function test_the_command_is_scheduled(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'tickets:close-unanswered-mida'));

        $this->assertCount(1, $events);
        $this->assertTrue($events->first()->onOneServer);
        $this->assertTrue($events->first()->withoutOverlapping);
    }
}
