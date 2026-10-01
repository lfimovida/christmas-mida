<?php

namespace Tests\Feature;

use App\Http\Controllers\ProcessManagementController;
use App\Mail\ProcessNoteAlertMail;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100230 — "comunicar com o cliente por email não está a funcionar".
 *
 * O envio em si funcionava; o que não existia era prova nenhuma de que tivesse
 * saído. O alerta de nota é um Mailable directo, logo escapava ao listener que
 * alimenta "Emails enviados", e qualquer razão para não sair (titular sem
 * email, tipo desligado nas Definições de Email, falha do servidor de mail)
 * morria num Log::warning enquanto a interface dizia "Nota adicionada". A
 * equipa via só as cópias internas no painel e lia isso como avaria.
 */
class ProcessNoteClientEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        foreach ([
            'CEO', 'CreditManager', 'CreditTeamManager', 'Consultant', 'TeamDirector',
            'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator',
            'NorthCoordinator', 'SouthCoordinator', 'AdministrativeCoordinator',
            'OperationsDirector', 'FinancialDirector', 'SuperAdmin', 'AcademyDirector',
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        return $user;
    }

    /** @return array{0: Proposal, 1: ?AccountHolder} */
    private function makeCreditProposal(User $creator, ?string $holderEmail = 'cliente@exemplo.pt'): array
    {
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
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);

        $funding = new FundingProposal();
        $funding->forceFill([
            'proposal_id'       => $proposal->id,
            'requested_capital' => 100000,
        ])->save();

        $holder = new AccountHolder();
        $holder->forceFill([
            'name'                => 'Cliente Teste',
            'birth_date'          => '1980-01-01',
            'email'               => $holderEmail ?? '',
            'phone_number'        => '910000000',
            'funding_proposal_id' => $funding->id,
            'first_holder'        => true,
        ])->save();

        return [$proposal, $holder];
    }

    private function addClientNote(User $author, Proposal $proposal, bool $inertia = false)
    {
        $test = $this->actingAs($author);
        if ($inertia) {
            // O compositor de notas é Inertia: é o ramo que devolve o aviso em
            // sessão (flash), que é o que a página consegue mostrar.
            $test = $test->withHeaders([
                'X-Inertia'         => 'true',
                'X-Inertia-Version' => \Inertia\Inertia::getVersion(),
            ]);
        }

        return $test->post("/processos/{$proposal->id}/notes", [
            'note'              => 'Precisamos das declarações em falta.',
            'assigned_to'       => 'cliente',
            'delivery_channels' => ['email'],
        ]);
    }

    public function test_note_addressed_to_the_client_emails_the_first_holder(): void
    {
        Mail::fake();
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();

        [$proposal] = $this->makeCreditProposal($this->makeUser('Consultant'));

        $this->addClientNote($this->makeUser('CEO'), $proposal)->assertSessionHasNoErrors();

        Mail::assertSent(ProcessNoteAlertMail::class, fn ($mail) => $mail->hasTo('cliente@exemplo.pt'));
    }

    public function test_the_client_email_is_registered_in_the_process_email_ledger(): void
    {
        Mail::fake();
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();

        [$proposal] = $this->makeCreditProposal($this->makeUser('Consultant'));

        $this->addClientNote($this->makeUser('CEO'), $proposal)->assertSessionHasNoErrors();

        $log = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', ProcessManagementController::PROCESS_NOTE_EMAIL_TYPE)
            ->first();

        $this->assertNotNull($log, '"Emails enviados" tem de registar o email da nota ao cliente.');
        $this->assertSame('cliente@exemplo.pt', $log->recipient_email);
        $this->assertStringContainsString('declarações em falta', $log->context['body_preview']);
        $this->assertFalse((bool) $log->context['failed']);
    }

    /**
     * LF-100448 — the client's reply to a note lands in the GC's mailbox (the
     * client leg goes out From/Reply-To = her). Without a Message-ID of ours on
     * the row, that reply quotes an id nothing knows and never reaches the
     * process.
     */
    public function test_a_note_email_records_the_message_id_it_went_out_with(): void
    {
        Mail::fake();
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();

        [$proposal] = $this->makeCreditProposal($this->makeUser('Consultant'));

        $this->addClientNote($this->makeUser('CEO'), $proposal)->assertSessionHasNoErrors();

        $messageId = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', ProcessManagementController::PROCESS_NOTE_EMAIL_TYPE)
            ->value('message_id');

        $this->assertNotNull($messageId, 'O email da nota tem de guardar o Message-ID com que saiu.');
        Mail::assertSent(ProcessNoteAlertMail::class, fn ($mail) => $mail->outgoingMessageId === $messageId);
        $this->assertSame($proposal->id, \App\Services\BankEmailCorrelation::proposalIdFromMessageId($messageId));
    }

    /**
     * LF-100448, found on dev: there sent_at has ON UPDATE CURRENT_TIMESTAMP and
     * the database clock runs in UTC, so the write that stores the Message-ID
     * moved a note sent at 17:37 to 16:37. That write has to carry sent_at
     * itself — measured on the statement, since the local column has no
     * ON UPDATE to reproduce it with. A July date, when the hour is lost.
     */
    public function test_storing_the_message_id_keeps_the_summer_send_time(): void
    {
        Mail::fake();
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-07-15 17:37:00', 'Europe/Lisbon'));

        [$proposal] = $this->makeCreditProposal($this->makeUser('Consultant'));

        $updates = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$updates) {
            if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'message_id')) {
                $updates[] = $query->sql;
            }
        });

        $this->addClientNote($this->makeUser('CEO'), $proposal)->assertSessionHasNoErrors();

        $this->assertCount(1, $updates, 'O Message-ID da nota é gravado numa segunda escrita.');
        $this->assertStringContainsString('sent_at', $updates[0], 'Essa escrita tem de regravar sent_at, ou um servidor com ON UPDATE muda-lhe a hora.');

        $log = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', ProcessManagementController::PROCESS_NOTE_EMAIL_TYPE)
            ->first();
        $this->assertSame('2026-07-15 17:37', $log->sent_at->format('Y-m-d H:i'));
    }

    /** The id has to be on the wire, not only on the Mailable: it is what the client's mail program quotes. */
    public function test_the_note_email_leaves_with_our_message_id_header(): void
    {
        config(['mail.default' => 'array']);

        Mail::to('cliente@exemplo.pt')->send(new ProcessNoteAlertMail(
            noteText: 'Falta o recibo.',
            processNumber: '5001',
            outgoingMessageId: 'lf.7.abcdefghijklmnopqrstuvwx@lfimovida.pt',
        ));

        $sent = app('mailer')->getSymfonyTransport()->messages()->last();
        $this->assertSame(
            '<lf.7.abcdefghijklmnopqrstuvwx@lfimovida.pt>',
            $sent->getOriginalMessage()->getHeaders()->get('Message-ID')->getBodyAsString()
        );
    }

    public function test_a_note_email_that_did_not_go_out_has_no_message_id(): void
    {
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();
        // A real attempt that the mail server refuses: the id was minted for
        // it, and must not be recorded.
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('550 relay refused cliente@exemplo.pt'));

        [$proposal] = $this->makeCreditProposal($this->makeUser('Consultant'));

        $this->addClientNote($this->makeUser('CEO'), $proposal, inertia: true);

        $this->assertSame(1, ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)
            ->count(), 'O envio ao cliente foi tentado e falhou.');
        $this->assertSame(0, ProposalEmailLog::where('proposal_id', $proposal->id)
            ->whereNotNull('message_id')
            ->count(), 'Uma tentativa que não saiu não pode ter um Message-ID a que alguém responda.');
    }

    public function test_a_holder_without_email_warns_the_author_instead_of_failing_silently(): void
    {
        Mail::fake();
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();

        [$proposal] = $this->makeCreditProposal($this->makeUser('Consultant'), holderEmail: null);

        $response = $this->addClientNote($this->makeUser('CEO'), $proposal, inertia: true);

        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('warning', fn ($warning) => str_contains($warning, 'NÃO foi enviado')
            && str_contains($warning, 'não tem email registado'));
        Mail::assertNothingSent();

        // O aviso no ecrã desaparece com a próxima página; o registo é o que
        // fica, e é ali que a equipa pergunta "o cliente foi contactado?".
        // A falha do CLIENTE usa a maquinaria da LF-1133, que além da linha
        // alimenta o aviso persistente no topo do processo e se resolve
        // sozinha quando o email corrigido sair.
        $log = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)
            ->first();

        $this->assertNotNull($log, 'Um envio que não saiu tem de deixar linha em "Emails enviados".');
        $this->assertTrue((bool) $log->context['failed']);
        $this->assertSame(ProcessManagementController::PROCESS_NOTE_EMAIL_TYPE, $log->context['attempted_type_key']);
        $this->assertStringContainsString('não tem email registado', $log->context['error']);
        $this->assertCount(1, ProposalEmailLog::pendingFor($proposal->fresh()));

        // E não pode existir nenhuma linha a dizer que o email seguiu.
        $this->assertSame(0, ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', ProcessManagementController::PROCESS_NOTE_EMAIL_TYPE)
            ->count());
    }

    public function test_the_email_settings_switch_being_off_is_reported_to_the_author(): void
    {
        Mail::fake();
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();
        EmailNotificationType::where('key', 'process_note_added')->first()
            ?->setting?->update(['is_enabled' => false]);

        [$proposal] = $this->makeCreditProposal($this->makeUser('Consultant'));

        $response = $this->addClientNote($this->makeUser('CEO'), $proposal, inertia: true);

        $response->assertSessionHas('warning', fn ($warning) => str_contains($warning, 'Definições de Email'));
        Mail::assertNothingSent();

        $log = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', ProcessManagementController::PROCESS_NOTE_EMAIL_FAILED_TYPE)
            ->first();

        $this->assertNotNull($log, 'O tipo desligado é o único caminho que a LF-1133 não registava.');
        $this->assertStringContainsString('Definições de Email', $log->context['error']);

        // Não é um problema de entrega: não pode acender o aviso persistente,
        // que manda verificar o email do titular — aqui o titular está bem.
        $this->assertSame([], ProposalEmailLog::pendingFor($proposal->fresh())->all());
    }

    public function test_a_failed_send_never_leaves_a_row_that_reads_as_delivered(): void
    {
        Mail::fake();
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();

        [$proposal] = $this->makeCreditProposal($this->makeUser('Consultant'), holderEmail: null);

        $this->addClientNote($this->makeUser('CEO'), $proposal, inertia: true);

        // O painel marca a linha a vermelho a partir da chave OU do contexto —
        // as duas têm de concordar, senão uma tentativa falhada lê-se como mais
        // um email enviado (foi assim que a queixa começou).
        foreach (ProposalEmailLog::where('proposal_id', $proposal->id)->get() as $log) {
            if (in_array($log->email_type_key, [
                ProcessManagementController::PROCESS_NOTE_EMAIL_FAILED_TYPE,
                ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE,
            ], true)) {
                $this->assertTrue((bool) $log->context['failed']);
                $this->assertNotEmpty($log->context['error']);
            }
        }
    }
}
