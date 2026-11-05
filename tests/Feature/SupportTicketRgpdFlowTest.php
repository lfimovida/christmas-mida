<?php

namespace Tests\Feature;

use App\Models\Proposal;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Models\User;
use App\Notifications\SupportTicketSiteAlertNotification;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * LF-100391 Slice 2 — a deferred ticket anonymised by an RGPD consent withdrawal leaves the
 * support flow for good: no later stale escalation, alert or ProjectsTasks card, whatever the
 * Mida flag, and no Mida work. A ticket already handed to a human keeps its card as before.
 * Synthetic data only; the board is Http::fake.
 */
class SupportTicketRgpdFlowTest extends TestCase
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
        $this->author = User::factory()->create();
        $this->author->assignRole('Consultant');
        $this->ceo = User::factory()->create();
        $this->ceo->assignRole('CEO');
        Notification::fake();
        config(['mida_ticket_support.enabled' => true,
            'services.projectstasks.tickets_url' => 'https://board.test/api/ingest/tickets',
            'services.projectstasks.tickets_secret' => 'segredo-sintetico', 'services.projectstasks.tickets_project' => 'lf-seguros']);
        Http::fake(['board.test/*' => fn ($request) => Http::response(['ok' => true, 'taskId' => 'LF-'.$request->data()['ticket']['id']], 201)]);
    }

    /** A deferred ticket of a process, in the given Mida state, then anonymised. */
    private function anonymised(string $state): SupportTicket
    {
        $this->actingAs($this->author)->post(route('tickets.store'), ['category' => 'duvida',
            'title' => 'Dúvida do cliente', 'description' => 'Dados do cliente.'])->assertSessionHasNoErrors();
        $ticket = SupportTicket::where('user_id', $this->author->id)->latest('id')->firstOrFail();
        $this->assertSame(SupportTicket::CARD_ON_ESCALATION, $ticket->projectstasks_card_mode);
        if ($state === 'answered') {
            $answer = new SupportTicketComment;
            $answer->forceFill(['support_ticket_id' => $ticket->id, 'user_id' => null, 'mida_key' => hash('sha256', 'r'.$ticket->id),
                'mida_provenance' => ['kind' => 'answer', 'fingerprint' => 'x'], 'body' => 'Resposta sintética.'])->save();
        }
        SupportTicket::whereKey($ticket->id)->toBase()->update(['proposal_id' => 991,
            'mida_automation' => json_encode(['state' => $state, 'fingerprint' => 'x', 'queued_at' => now()->toISOString()])]);
        $proposal = new Proposal;
        $proposal->id = 991;
        (new ReflectionMethod(RgpdConsentWithdrawalService::class, 'anonymiseSupportTickets'))->invoke(null, $proposal);
        Notification::fake(); // only what happens after the anonymisation counts

        return $ticket->fresh();
    }

    public static function states(): array
    {
        return ['Mida still working' => ['queued'], 'Mida answered' => ['answered']];
    }

    #[DataProvider('states')]
    public function test_the_card_sweep_never_creates_a_card_for_an_anonymised_ticket(string $state): void
    {
        $ticket = $this->anonymised($state);

        $this->artisan('tickets:sync-projectstasks')->assertExitCode(0);
        config(['mida_ticket_support.enabled' => false]); // the fail-safe for a flag turned off
        $this->artisan('tickets:sync-projectstasks')->assertExitCode(0);
        $this->travel(2)->hours();
        config(['mida_ticket_support.enabled' => true]); // the 30-minute fail-safe
        $this->artisan('tickets:sync-projectstasks')->assertExitCode(0);

        Http::assertNothingSent();
        $this->assertNull($ticket->fresh()->projectstasks_task_id);
    }

    #[DataProvider('states')]
    public function test_the_stale_recovery_neither_escalates_nor_alerts_an_anonymised_ticket(string $state): void
    {
        $ticket = $this->anonymised($state);
        $this->travel(2)->hours();

        $this->artisan('tickets:escalate-stale-mida')->assertExitCode(0);
        $this->artisan('tickets:sync-projectstasks')->assertExitCode(0);

        $this->assertNull($ticket->fresh()->escalated_at);
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_an_anonymised_ticket_takes_no_mida_work_feedback_or_escalation_trigger(): void
    {
        $ticket = $this->anonymised('answered');
        $answer = $ticket->comments()->whereNotNull('mida_key')->sole();

        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id), ['comment_id' => $answer->id, 'feedback' => 'unresolved'])
            ->assertSessionHasErrors('feedback');
        $this->actingAs($this->author)->post(route('tickets.comment', $ticket->id), ['body' => 'Olá.'])->assertSessionHasNoErrors();
        app(\App\Services\Tickets\MidaAutomaticTicketSupport::class)->schedule($ticket->fresh());

        $this->assertNull($ticket->fresh()->escalated_at);
        $this->assertNotSame('queued', $ticket->fresh()->mida_automation['state'] ?? null);
        Notification::assertNotSentTo($this->ceo, SupportTicketSiteAlertNotification::class,
            fn ($n) => $n->event === SupportTicketSiteAlertNotification::ESCALATED);
        Http::assertNothingSent();
    }

    public function test_a_ticket_escalated_before_the_anonymisation_keeps_its_card_flow(): void
    {
        $ticket = $this->anonymised('queued');
        // As if it had been escalated before the withdrawal.
        SupportTicket::whereKey($ticket->id)->toBase()->update(['escalated_at' => now()->subHour(), 'escalation_reason' => 'mida_stale']);

        $this->artisan('tickets:sync-projectstasks')->assertExitCode(0);

        $this->assertSame('LF-'.$ticket->id, $ticket->fresh()->projectstasks_task_id);
        Http::assertSent(fn ($request) => ! str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'Dúvida do cliente'));
    }
}
