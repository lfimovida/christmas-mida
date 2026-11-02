<?php

namespace Tests\Feature;

use App\Mail\ProcessDocumentsToBanksMail;
use App\Models\AccountHolder;
use App\Models\BankContact;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalBankResponse;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100133 — renomear um banco em Bancos Mutuantes não pode apagar o
 * histórico desse banco nos processos.
 *
 * Antes, as quatro coisas que perguntam «este banco já foi contactado?»
 * comparavam o nome gravado no envio com o nome ATUAL do cadastro: a grelha
 * (pré-seleção), o contador «X de Y», o pedido de simulações do primeiro envio
 * e a cadência de lembretes diários. Cada teste aqui renomeia o banco entre o
 * envio e a pergunta.
 */
class BankRenameKeepsHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    private function makeProcess(): Proposal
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
            'business_sector_id'       => 2,
            'proposal_status_id'       => $status->id,
            'creator_id'               => $this->creditManager->id,
            'stage'                    => 'Documentos Aprovados',
            'rgpd_consent_flow_exempt' => true,
            'priority'                 => 'media',
            'number'                   => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Nova Aquisição',
            'requested_capital' => 100000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'joao@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        return $proposal->fresh();
    }

    private function makeDocument(Proposal $proposal): Document
    {
        $req = FundingRequiredDocument::where('financing_type', 'Nova Aquisição')
            ->where('title', 'Recibos de vencimento')->firstOrFail();

        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails->accountHolders()->first();
        $path = 'proposals/' . $proposal->id . '/' . uniqid() . '.pdf';

        $document = Document::create([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $holder->id,
            'funding_required_document_id' => $req->id,
            'name'                         => 'ficheiro.pdf',
            'path'                         => $path,
            'submitted_at'                 => now(),
        ]);
        Storage::disk('private')->put($path, '%PDF-1.4 ' . $document->id);

        return $document->fresh();
    }

    private function bank(string $name = 'BPI', string $email = 'gestor@bpi-teste.pt'): BankContact
    {
        return BankContact::updateOrCreate(['bank_name' => $name], ['email' => $email]);
    }

    private function sendDocuments(Proposal $proposal, BankContact $bank): void
    {
        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue a documentação.',
                'recipients'   => [['bank_name' => $bank->bank_name, 'email' => $bank->email]],
                'document_ids' => [$this->makeDocument($proposal)->id],
            ])
            ->assertRedirect();
    }

    /** What the cadence reads: a send to $bank, $daysAgo days ago. */
    private function logOldSend(Proposal $proposal, BankContact $bank, int $daysAgo = 2): void
    {
        $at = now()->subDays($daysAgo);
        DB::table('proposal_email_logs')->insert([
            'proposal_id'     => $proposal->id,
            'email_type_key'  => 'documents_sent_to_bank',
            'recipient_email' => $bank->email,
            'recipient_name'  => $bank->bank_name,
            'bank_contact_id' => $bank->id,
            'subject'         => 'Processo de crédito — Documentação',
            'sent_at'         => $at,
            'created_at'      => $at,
            'updated_at'      => $at,
        ]);
    }

    private function detailProps(Proposal $proposal): array
    {
        $this->withoutVite();
        $proposal->forceFill(['stage' => 'Simulação banco'])->save();

        $response = $this->actingAs($this->creditManager)->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    private function armReminders(Proposal $proposal): void
    {
        $proposal->forceFill([
            'stage'                        => 'Simulação banco',
            'banks_daily_reminder_time'    => '09:00',
            'banks_auto_reminders_enabled' => true,
            'banks_first_sent_at'          => now()->subDays(3),
        ])->save();
    }

    public function test_a_send_records_which_bank_it_went_to(): void
    {
        Mail::fake();
        $bank = $this->bank();
        $proposal = $this->makeProcess();

        $this->sendDocuments($proposal, $bank);

        $this->assertDatabaseHas('proposal_email_logs', [
            'proposal_id'     => $proposal->id,
            'email_type_key'  => 'documents_sent_to_bank',
            'recipient_name'  => 'BPI',
            'bank_contact_id' => $bank->id,
        ]);
    }

    /** The card's own test: rename between two sends, no second request. */
    public function test_a_send_after_the_bank_was_renamed_does_not_ask_for_the_simulations_again(): void
    {
        Mail::fake();
        $bank = $this->bank();
        $proposal = $this->makeProcess();

        $this->sendDocuments($proposal, $bank);
        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($m) => $m->asksForSimulations);

        $bank->update(['bank_name' => 'Banco BPI']);
        Mail::fake();
        $this->sendDocuments($proposal, $bank->fresh());

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($m) => $m->hasTo('gestor@bpi-teste.pt') && !$m->asksForSimulations);
    }

    /** Grid default selection and «X de Y» counter both read these props. */
    public function test_the_box_still_counts_a_renamed_bank_as_contacted(): void
    {
        Mail::fake();
        $bank = $this->bank();
        $proposal = $this->makeProcess();
        $this->sendDocuments($proposal, $bank);

        $bank->update(['bank_name' => 'Banco BPI']);
        $props = $this->detailProps($proposal->fresh());

        $log = collect($props['bankEmailLogs'])->firstWhere('has_documents', true);
        // The history line keeps what the send wrote…
        $this->assertSame('BPI', $log['bank_name']);
        // …and the grid matches it to the bank under today's name.
        $this->assertSame('Banco BPI', $log['current_bank_name']);
        $this->assertContains('Banco BPI', collect($props['bankContacts'])->pluck('bank_name')->all());
    }

    public function test_a_reply_marked_before_the_rename_still_silences_the_bank_in_the_box(): void
    {
        Mail::fake();
        $bank = $this->bank();
        $proposal = $this->makeProcess();
        $this->sendDocuments($proposal, $bank);
        ProposalBankResponse::create(['proposal_id' => $proposal->id, 'bank_name' => 'BPI', 'responded_at' => now()]);

        $bank->update(['bank_name' => 'Banco BPI']);
        $props = $this->detailProps($proposal->fresh());

        $this->assertTrue($props['bankResponses']['Banco BPI']['responded'] ?? false);
    }

    public function test_marking_the_reply_after_the_rename_reuses_the_same_row_and_can_be_undone(): void
    {
        Mail::fake();
        $bank = $this->bank();
        $proposal = $this->makeProcess();
        $this->sendDocuments($proposal, $bank);
        ProposalBankResponse::create(['proposal_id' => $proposal->id, 'bank_name' => 'BPI', 'reminders_muted_at' => now()]);

        $bank->update(['bank_name' => 'Banco BPI']);

        $this->actingAs($this->creditManager)
            ->post(route('process.bank-responded', ['id' => $proposal->id]), ['bank_name' => 'Banco BPI', 'responded' => true])
            ->assertSessionHas('success', fn ($msg) => str_contains($msg, 'Já responderam todos'));

        $rows = ProposalBankResponse::where('proposal_id', $proposal->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Banco BPI', $rows[0]->bank_name);
        $this->assertNotNull($rows[0]->responded_at);
        $this->assertNotNull($rows[0]->reminders_muted_at);

        $this->actingAs($this->creditManager)
            ->post(route('process.bank-responded', ['id' => $proposal->id]), ['bank_name' => 'Banco BPI', 'responded' => false]);
        $this->assertNull($rows[0]->fresh()->responded_at);
    }

    public function test_the_daily_cadence_still_reminds_a_renamed_bank_under_its_new_name(): void
    {
        Carbon::setTestNow(Carbon::parse('next tuesday')->setTime(9, 30));
        $bank = $this->bank();
        $proposal = $this->makeProcess();
        $this->armReminders($proposal);
        $this->logOldSend($proposal, $bank);

        $bank->update(['bank_name' => 'Banco BPI', 'email' => 'novo@bpi-teste.pt']);
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($m) => $m->isReminder
            && $m->hasTo('novo@bpi-teste.pt')
            && $m->bankName === 'Banco BPI');
        $this->assertDatabaseHas('proposal_email_logs', [
            'proposal_id'     => $proposal->id,
            'recipient_name'  => 'Banco BPI',
            'bank_contact_id' => $bank->id,
            'recipient_email' => 'novo@bpi-teste.pt',
        ]);

        Carbon::setTestNow();
    }

    /**
     * The direction nobody notices: the reply is marked from the grid, under
     * the NEW name, while the history holds the OLD one. Before, the cadence
     * kept chasing a bank that had already answered.
     */
    public function test_a_reply_marked_under_the_new_name_stops_the_cadence(): void
    {
        Carbon::setTestNow(Carbon::parse('next tuesday')->setTime(9, 30));
        $bank = $this->bank();
        $proposal = $this->makeProcess();
        $this->armReminders($proposal);
        $this->logOldSend($proposal, $bank);

        $bank->update(['bank_name' => 'Banco BPI']);
        $this->actingAs($this->creditManager)
            ->post(route('process.bank-responded', ['id' => $proposal->id]), ['bank_name' => 'Banco BPI', 'responded' => true]);

        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertNothingSent();

        Carbon::setTestNow();
    }

    public function test_a_bank_with_rows_under_both_names_is_reminded_once(): void
    {
        Carbon::setTestNow(Carbon::parse('next tuesday')->setTime(9, 30));
        $bank = $this->bank();
        $proposal = $this->makeProcess();
        $this->armReminders($proposal);
        $this->logOldSend($proposal, $bank, 3);
        $bank->update(['bank_name' => 'Banco BPI']);
        $this->logOldSend($proposal, $bank->fresh(), 2);

        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);

        Carbon::setTestNow();
    }

    /** Rename through Bancos Mutuantes, the way the GC does it. */
    private function renameInRegistry(BankContact $bank, string $newName): void
    {
        $this->actingAs($this->creditManager)
            ->patch(route('bancos-mutuantes.update', $bank), ['bank_name' => $newName, 'email' => $bank->email])
            ->assertRedirect(route('bancos-mutuantes.index'));
    }

    /**
     * A bank later created under the OLD name must not inherit the reply of the
     * bank that was renamed — that bank already answered and stays quiet.
     */
    public function test_a_new_bank_under_the_old_name_does_not_take_the_renamed_banks_reply(): void
    {
        Carbon::setTestNow(Carbon::parse('next tuesday')->setTime(9, 30));
        $bank = $this->bank('CA', 'gestor@ca-teste.pt');
        $proposal = $this->makeProcess();
        $this->armReminders($proposal);
        $this->logOldSend($proposal, $bank);
        ProposalBankResponse::create(['proposal_id' => $proposal->id, 'bank_name' => 'CA', 'responded_at' => now()->subDay()]);

        $this->renameInRegistry($bank, 'Crédito Agrícola');
        BankContact::create(['bank_name' => 'CA', 'email' => 'outro@outro-teste.pt']);

        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertNothingSent();

        $props = $this->detailProps($proposal->fresh());
        $this->assertTrue($props['bankResponses']['Crédito Agrícola']['responded'] ?? false);
        $this->assertArrayNotHasKey('CA', $props['bankResponses']);

        Carbon::setTestNow();
    }

    /** The manager contact the GC set on THIS process follows the rename too. */
    public function test_renaming_keeps_the_process_own_bank_manager_in_the_grid(): void
    {
        $bank = $this->bank('CA', 'geral@ca-teste.pt');
        $proposal = $this->makeProcess();
        \App\Models\ProposalBankManager::create([
            'proposal_id' => $proposal->id,
            'bank_name'   => 'CA',
            'gestor_nome' => 'Gestora do Processo',
            'email'       => 'gestora.processo@ca-teste.pt',
        ]);

        $this->renameInRegistry($bank, 'Crédito Agrícola');

        $contact = collect($this->detailProps($proposal->fresh())['bankContacts'])->firstWhere('bank_name', 'Crédito Agrícola');
        $this->assertSame('gestora.processo@ca-teste.pt', $contact['email']);
        $this->assertSame('Gestora do Processo', $contact['gestor_nome']);
    }

    /**
     * LF-1570: a process the GC never sent to a bank, but where a reply was
     * marked, used to crash the client-email modal (getKey() on string).
     */
    public function test_email_recipients_list_a_replying_bank_with_no_send_logged(): void
    {
        $this->bank('BPI', 'gestor@bpi-teste.pt');
        $proposal = $this->makeProcess();
        ProposalBankResponse::create(['proposal_id' => $proposal->id, 'bank_name' => 'BPI', 'responded_at' => now()]);

        $recipients = (new \App\Http\Controllers\ProcessManagementController())->processBankRecipients($proposal);

        $this->assertSame(['gestor@bpi-teste.pt'], array_column($recipients, 'email'));
    }

    public function test_the_backfill_links_existing_rows_by_name_and_is_idempotent(): void
    {
        $bpi = $this->bank('BPI');
        $cgd = $this->bank('CGD', 'gestor@cgd-teste.pt');
        $proposal = $this->makeProcess();

        $insert = function (string $name, string $type = 'documents_sent_to_bank') use ($proposal) {
            return DB::table('proposal_email_logs')->insertGetId([
                'proposal_id'     => $proposal->id,
                'email_type_key'  => $type,
                'recipient_email' => 'x@banco-teste.pt',
                'recipient_name'  => $name,
                'sent_at'         => now(),
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);
        };
        $exact = $insert('BPI');
        $loose = $insert(' cgd ');
        $failed = $insert('CGD', 'bank_email_failed');
        $unknown = $insert('Banco Desaparecido');
        $client = $insert('BPI', 'client_report_sent');

        $migration = require database_path('migrations/2026_10_22_120000_add_bank_contact_id_to_proposal_email_logs.php');
        $migration->up();
        $migration->up();

        $ids = DB::table('proposal_email_logs')->pluck('bank_contact_id', 'id');
        $this->assertSame($bpi->id, (int) $ids[$exact]);
        $this->assertSame($cgd->id, (int) $ids[$loose]);
        $this->assertSame($cgd->id, (int) $ids[$failed]);
        $this->assertNull($ids[$unknown]);
        $this->assertNull($ids[$client], 'only bank emails are linked');
    }
}
