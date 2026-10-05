<?php

namespace Tests\Feature;

use App\Console\Commands\SendCreditProcessReminders;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Reminders for documents the client still owes — reminders:credit-process and
 * the staff-triggered POST /processos/{id}/docs/lembrete.
 *
 * The regression this guards: a PARTIAL submission used to kill both the
 * reminder schedule (docs_submitted_at was in the query) and the manual button
 * (which posted to the docs-request resend endpoint, refused after submission).
 * A client who sent 4 of 12 documents was never chased again.
 *
 * Notification::fake() must NOT be used here: the dedupe ledger these tests
 * assert on is written by the LogProposalEmail listener on NotificationSent.
 */
class DocsReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        // Relógio fixo para a classe inteira, como o DocsFlowPackageBTest
        // (LF-100337): os fixtures contam dias com now()->subDays() em
        // instantes do fuso da aplicação e os lembretes contam-nos no
        // calendário de Lisboa. Perto da meia-noite de Lisboa, com uma mudança
        // de hora pelo meio, as duas contas divergem num dia (revisão M da
        // LF-100415: 6 vermelhos a 03/11 23:30 e a 05/04 00:30). Meio-dia de
        // Lisboa fica longe de qualquer fronteira.
        \Illuminate\Support\Carbon::setTestNow(
            \Illuminate\Support\Carbon::parse('2026-09-24 12:00', \App\Models\Proposal::DOCS_WINDOW_TIMEZONE)
                ->setTimezone(config('app.timezone'))
        );

        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    /**
     * A credit process with `$holders` holders, `$filledSlots` of its required
     * slots already submitted, backdated to day `$day` of the docs window.
     */
    private function makeProcess(
        int $day,
        ?int $filledSlots = null,
        bool $submitted = true,
        string $stage = 'Documentos em validação',
        int $holders = 2
    ): Proposal {
        // ProposalStatus is not mass-assignable — same forceFill dance as
        // tests/Feature/SyncPolicyStatusesCommandTest.
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id'   => 2,
            'proposal_status_id'   => $status->id,
            'creator_id'           => $this->creditManager->id,
            'stage'                => $stage,
            'priority'             => 'media',
            'docs_request_token'   => 'tok' . uniqid(),
            'docs_request_sent_at' => now()->subDays($day),
            'docs_submitted_at'    => $submitted ? now()->subDays(max(0, $day - 1)) : null,
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        for ($i = 0; $i < $holders; $i++) {
            // AccountHolder has an explicit $fillable that omits the FK.
            (new AccountHolder())->forceFill([
                'funding_proposal_id' => $details->id,
                'name'                => $i === 0 ? 'João Silva' : 'Maria Santos',
                'email'               => $i === 0 ? 'joao@teste.pt' : 'maria@teste.pt',
                'phone_number'        => '912345678',
                'first_holder'        => $i === 0,
            ])->save();
        }

        // The docs request only ever goes out after every holder signed the
        // RGPD, and the manual reminder re-checks that before contacting the
        // client — so the fixture has to carry a signed consent per holder.
        foreach ($details->accountHolders()->get() as $holder) {
            (new ProposalRgpdConsent())->forceFill([
                'proposal_id'  => $proposal->id,
                // "Um consentimento assinado por titular" só é verdade com o
                // titular preenchido: o portão conta titulares, não linhas
                // (LF-100147).
                'account_holder_id' => $holder->id,
                'client_email' => $holder->email,
                'client_name'  => $holder->name,
                'token'        => 'rgpd' . uniqid(),
                'sent_at'      => now()->subDays($day + 1),
                'signed_at'    => now()->subDays($day + 1),
            ])->save();
        }

        $proposal->setRelation('proposalDetails', $details);
        if ($filledSlots !== null) {
            $this->fillSlots($proposal, $filledSlots);
        }

        return $proposal->fresh();
    }

    /** Submit `$count` required slots, in checklist order. */
    private function fillSlots(Proposal $proposal, int $count): void
    {
        $proposal->loadProposalDetails();
        $holderIds = $proposal->proposalDetails->accountHolders()
            ->orderByDesc('first_holder')->orderBy('id')->pluck('id');
        $reqs = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('is_required', true)->orderBy('order')->get();

        $done = 0;
        foreach ($reqs as $req) {
            foreach ($holderIds as $holderId) {
                if ($done >= $count) {
                    return;
                }
                Document::create([
                    'proposal_id'                  => $proposal->id,
                    'account_holder_id'            => $holderId,
                    'funding_required_document_id' => $req->id,
                    'name'                         => 'ficheiro.pdf',
                    'path'                         => 'documents/ficheiro.pdf',
                    'submitted_at'                 => now(),
                ]);
                $done++;
            }
        }
    }

    private function runReminders(Proposal $proposal): int
    {
        Artisan::call('reminders:credit-process', ['--proposal' => $proposal->id]);

        return ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'funding_documents_reminder')
            ->count();
    }

    // -- Automatic schedule ------------------------------------------------

    public function test_partial_submission_still_gets_the_day_10_reminder(): void
    {
        $proposal = $this->makeProcess(day: 10, filledSlots: 4);

        $this->assertSame(1, $this->runReminders($proposal));
    }

    /**
     * The weekly tail that used to carry partial submissions to day 90 died with
     * the exemption behind it (LF-100081): there is no reminding to do past day
     * 30 because docs:check-expired cancels the process on the day-31 run.
     */
    public function test_no_reminder_survives_the_thirty_day_window(): void
    {
        foreach ([31, 35, 37, 44, 86] as $day) {
            $proposal = $this->makeProcess(day: $day, filledSlots: 4);
            $this->assertSame(0, $this->runReminders($proposal), "dia {$day} não devia enviar");
        }
    }

    public function test_never_submitted_process_keeps_the_original_schedule(): void
    {
        $onDay10 = $this->makeProcess(day: 10, filledSlots: 0, submitted: false, stage: 'Documentos requisitados');
        $this->assertSame(1, $this->runReminders($onDay10));

        // No tail for a process that never submitted — docs:check-expired
        // cancels it on day 31, so there is nothing left to remind.
        $onDay37 = $this->makeProcess(day: 37, filledSlots: 0, submitted: false, stage: 'Documentos requisitados');
        $this->assertSame(0, $this->runReminders($onDay37));
    }

    public function test_complete_set_awaiting_approval_gets_no_reminder(): void
    {
        $proposal = $this->makeProcess(day: 15, filledSlots: 12);

        $this->assertSame(0, $this->runReminders($proposal));
    }

    public function test_approved_process_gets_no_reminder(): void
    {
        $approved = $this->makeProcess(day: 15, filledSlots: 4);
        $approved->forceFill(['docs_approved_at' => now()])->save();

        $this->assertSame(0, $this->runReminders($approved));
    }

    public function test_reminder_is_sent_once_per_day(): void
    {
        $proposal = $this->makeProcess(day: 10, filledSlots: 4);

        $this->assertSame(1, $this->runReminders($proposal));
        $this->assertSame(1, $this->runReminders($proposal));
    }

    /**
     * Decision C was overridden by the L&F on 20/08 (LF-100081): the 30 days run
     * from the document request whatever the client managed to send, so a
     * partial submission is cancelled like any other incomplete one.
     */
    public function test_partial_submission_is_auto_cancelled_after_the_window(): void
    {
        $proposal = $this->makeProcess(day: 37, filledSlots: 4);

        Artisan::call('docs:check-expired', ['--proposal' => $proposal->id]);

        $this->assertSame('Cancelado', $proposal->fresh()->stage);
    }

    /**
     * The other half of that override: a partial submission is now on the
     * cancelling track, so the day-30 email has to carry the ultimatum. Staying
     * silent about the deadline would be the lie it was written to avoid.
     */
    public function test_partial_reminder_carries_the_deadline(): void
    {
        $proposal = $this->makeProcess(day: 30, filledSlots: 4);
        $this->runReminders($proposal);

        $log = ProposalEmailLog::where('proposal_id', $proposal->id)->latest('id')->first();
        $this->assertTrue((bool) ($log->context['can_expire'] ?? false));
        $this->assertTrue((bool) ($log->context['is_final_day'] ?? false));
    }

    /** The list in the email and the X/Y counter come from the same enumeration. */
    public function test_missing_list_always_matches_the_counter(): void
    {
        foreach ([0, 1, 5, 11, 12] as $filled) {
            $proposal = $this->makeProcess(day: 5, filledSlots: $filled);
            $proposal->loadProposalDetails();

            $summary = $proposal->fundingDocumentSlotSummary(true);
            $missing = $proposal->fundingMissingDocumentSlots(true);

            $this->assertSame($summary['filled'], $filled);
            $this->assertCount($summary['total'] - $summary['filled'], $missing);
        }
    }

    /** With two holders every per-holder document has to say whose it is. */
    public function test_missing_labels_name_the_holder_when_there_are_two(): void
    {
        $proposal = $this->makeProcess(day: 5, filledSlots: 0);
        $proposal->loadProposalDetails();

        $labels = array_column($proposal->fundingMissingDocumentSlots(true), 'label');

        $this->assertContains('Recibos de vencimento — João Silva', $labels);
        $this->assertContains('Recibos de vencimento — Maria Santos', $labels);
    }

    // -- Returned documentation --------------------------------------------

    /**
     * A returned process: docs_submitted_at is null again but every slot still
     * holds a (rejected) file, so the missing list is empty. The reminder used
     * to fall back to "aguarda a submissão dos documentos" — asking a client
     * who already sent everything to send it again, and never naming a single
     * correction.
     */
    private function makeReturnedProcess(int $day, int $filledSlots = 12, string $note = null): Proposal
    {
        $proposal = $this->makeProcess(
            day: $day,
            filledSlots: $filledSlots,
            submitted: false,
            stage: 'Documentos requisitados'
        );

        $proposal->forceFill([
            'docs_last_rejection_at'   => now()->subDays($day),
            'docs_last_rejection_note' => $note ?? "• João Silva — Recibos de vencimento: Os ficheiros estão ilegíveis.\n"
                . '• Maria Santos — Declaração de efetividade: O documento está fora do prazo.',
        ])->save();

        return $proposal->fresh();
    }

    /** Render the email exactly as the command would send it. */
    private function renderReminder(Proposal $proposal, int $day): array
    {
        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        $holder = $details->accountHolders()->where('first_holder', true)->first();

        $payload = SendCreditProcessReminders::documentsReminderPayload(
            $proposal,
            $holder,
            $details,
            $day,
            $proposal->docs_submitted_at !== null,
            $proposal->fundingMissingDocumentSlots(true)
        );

        $html = view('emails.notifications.funding-documents-reminder', ['data' => $payload])->render();
        $html = preg_replace('#<style.*?</style>#s', '', $html);
        // Blade indentation lands inside the sentences, so a raw strip_tags
        // string never matches a phrase — collapse it first.
        $body = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html))));

        return [$payload, $body];
    }

    public function test_returned_process_reminder_repeats_the_corrections(): void
    {
        $proposal = $this->makeReturnedProcess(day: 5);
        [$payload, $body] = $this->renderReminder($proposal, 5);

        $this->assertTrue($payload['is_returned']);
        $this->assertCount(2, $payload['rejection_lines']);

        // What it must say, and what it must no longer say.
        $this->assertStringContainsString('Os ficheiros estão ilegíveis.', $body);
        $this->assertStringContainsString('O documento está fora do prazo.', $body);
        $this->assertStringNotContainsString('a aguardar a submissão dos documentos', $body);
    }

    /** The deadline is truthful here — check-expired does cancel on day 31. */
    public function test_returned_process_ultimatum_still_names_the_corrections(): void
    {
        $proposal = $this->makeReturnedProcess(day: 30);
        [$payload, $body] = $this->renderReminder($proposal, 30);

        $this->assertTrue($payload['can_expire']);
        $this->assertTrue($payload['is_final_day']);
        // "Cancelado" é a etapa para onde o processo vai e a palavra que o corpo
        // do email usa; o cabeçalho dizia "Descontinuado", que é outra etapa.
        $this->assertStringContainsString('Cancelado', $body);
        $this->assertStringNotContainsString('Descontinuado', $body);
        $this->assertStringContainsString('Os ficheiros estão ilegíveis.', $body);
    }

    /** Corrections and never-sent documents ask for different things. */
    public function test_returned_process_keeps_the_two_lists_apart(): void
    {
        $proposal = $this->makeReturnedProcess(day: 5, filledSlots: 10);
        [$payload, $body] = $this->renderReminder($proposal, 5);

        $this->assertNotEmpty($payload['missing_documents']);
        $this->assertStringContainsString('Os ficheiros estão ilegíveis.', $body);
        $this->assertStringContainsString('E continuam a faltar-nos estes documentos', $body);
    }

    /** Legacy rows carry no note: no empty list, no dangling colon. */
    public function test_returned_process_without_a_stored_note_stays_readable(): void
    {
        $proposal = $this->makeReturnedProcess(day: 5, note: '');
        [$payload, $body] = $this->renderReminder($proposal, 5);

        $this->assertSame([], $payload['rejection_lines']);
        $this->assertStringContainsString('falta corrigir o que te indicámos.', $body);
    }

    /** The subject has to change too — "documentos em falta" is not true here. */
    public function test_returned_reminder_subject_speaks_of_corrections(): void
    {
        $proposal = $this->makeReturnedProcess(day: 5);
        $this->runReminders($proposal);

        $log = ProposalEmailLog::where('proposal_id', $proposal->id)->latest('id')->first();
        $this->assertTrue((bool) ($log->context['is_returned'] ?? false));
        $this->assertStringContainsString('por corrigir', (string) $log->subject);
    }

    /** Nothing above may leak into a process that was never returned. */
    public function test_never_returned_process_keeps_the_original_copy(): void
    {
        $proposal = $this->makeProcess(day: 5, filledSlots: 0, submitted: false, stage: 'Documentos requisitados');
        [$payload, $body] = $this->renderReminder($proposal, 5);

        $this->assertFalse($payload['is_returned']);
        $this->assertSame([], $payload['rejection_lines']);
        $this->assertStringContainsString('a aguardar a submissão dos documentos', $body);
    }

    /** buildRejectionNote writes "• ...": the template renders its own bullet. */
    public function test_rejection_note_lines_drop_the_stored_bullet(): void
    {
        $lines = SendCreditProcessReminders::rejectionNoteLines(
            "• Primeira: razão A\n\n•  Segunda: razão B\n"
        );

        $this->assertSame(['Primeira: razão A', 'Segunda: razão B'], $lines);
    }

    // -- Manual send -------------------------------------------------------

    private function reminderUrl(Proposal $proposal): string
    {
        return "/processos/{$proposal->id}/docs/lembrete";
    }

    public function test_credit_manager_can_send_a_manual_reminder(): void
    {
        $proposal = $this->makeProcess(day: 12, filledSlots: 4);

        $this->actingAs($this->creditManager)->post($this->reminderUrl($proposal))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('proposal_email_logs', [
            'proposal_id'    => $proposal->id,
            'email_type_key' => 'funding_documents_reminder',
            'dedupe_key'     => 'docs_manual_reminder:proposal:' . $proposal->id . ':date:' . today()->format('Ymd'),
        ]);
    }

    public function test_second_manual_reminder_the_same_day_is_refused(): void
    {
        $proposal = $this->makeProcess(day: 12, filledSlots: 4);

        $this->actingAs($this->creditManager)->post($this->reminderUrl($proposal));
        $this->actingAs($this->creditManager)->post($this->reminderUrl($proposal))
            ->assertSessionHasErrors('docs_reminder');

        $this->assertSame(1, ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'funding_documents_reminder')->count());
    }

    /** Decision H: the two channels are independent. */
    public function test_manual_send_does_not_consume_the_automatic_schedule(): void
    {
        $proposal = $this->makeProcess(day: 10, filledSlots: 4);

        $this->actingAs($this->creditManager)->post($this->reminderUrl($proposal));
        Artisan::call('reminders:credit-process', ['--proposal' => $proposal->id]);

        $this->assertSame(2, ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'funding_documents_reminder')->count());
    }

    /** Decision I: the returned state has its own email, with the fixes to make. */
    public function test_returned_process_refuses_the_manual_reminder(): void
    {
        $proposal = $this->makeProcess(day: 5, filledSlots: 4, submitted: false, stage: 'Documentos requisitados');
        $proposal->forceFill(['docs_last_rejection_at' => now(), 'docs_last_rejection_note' => 'Ilegível'])->save();

        $this->actingAs($this->creditManager)->post($this->reminderUrl($proposal))
            ->assertSessionHasErrors('docs_reminder');
    }

    public function test_complete_set_refuses_the_manual_reminder(): void
    {
        $proposal = $this->makeProcess(day: 12, filledSlots: 12);

        $this->actingAs($this->creditManager)->post($this->reminderUrl($proposal))
            ->assertSessionHasErrors('docs_reminder');
    }

    public function test_consultant_cannot_send_a_manual_reminder(): void
    {
        $proposal = $this->makeProcess(day: 12, filledSlots: 4);
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $this->actingAs($consultant)->post($this->reminderUrl($proposal))->assertForbidden();
    }
}
