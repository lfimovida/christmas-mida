<?php

namespace Tests\Feature;

use App\Mail\ProcessDocumentsToBanksMail;
use App\Models\AccountHolder;
use App\Models\BankContact;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalBankManager;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100449, passo 1 — um processo NUNCA escreve em bank_contacts.
 *
 * O contacto do gestor de cada banco vivia num só registo partilhado e o envio
 * aos bancos (imediato e agendado) escrevia lá o que a gestora tinha na grelha:
 * a correção de uma mudava o contacto nos processos de todas as outras, e os
 * lembretes diários (que leem o mesmo registo) podiam ir para o gestor errado.
 * Agora tudo o que se escreve a partir de um processo fica em
 * proposal_bank_managers; só a página Bancos Mutuantes escreve o registo
 * partilhado.
 *
 * Os valores partilhados e os do processo são todos diferentes entre si, para
 * que uma escrita no sítio errado seja visível em qualquer das duas tabelas.
 */
class BankContactsProcessScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;
    private User $bruno;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        // Os interruptores de email dos bancos (idempotente: com migrate:fresh já existem).
        $this->seed(\Database\Seeders\EmailNotificationTypesSeeder::class);
        foreach (['CEO', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->ana = User::factory()->create();
        $this->ana->assignRole('CreditManager');
        $this->bruno = User::factory()->create();
        $this->bruno->assignRole('CreditManager');

        BankContact::updateOrCreate(['bank_name' => 'BPI'], [
            'email' => 'partilhado@bpi.pt',
            'gestor_nome' => 'Partilhado BPI',
            'gestor_contacto' => '210000001',
        ]);
        BankContact::updateOrCreate(['bank_name' => 'CGD'], [
            'email' => 'partilhado@cgd.pt',
            'gestor_nome' => 'Partilhado CGD',
            'gestor_contacto' => '210000002',
        ]);
    }

    private function makeProcess(User $creator): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $creator->id,
            'stage' => 'Documentos Aprovados',
            'rgpd_consent_flow_exempt' => true,
            'priority' => 'media',
            'number' => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id' => $proposal->id,
            'financing_type' => 'Nova Aquisição',
            'requested_capital' => 100000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'João Silva',
            'email' => 'joao@teste.pt',
            'phone_number' => '912345678',
            'first_holder' => true,
        ])->save();

        return $proposal->fresh();
    }

    /** O estado completo do registo partilhado, para provar que não mexeu. */
    private function sharedSnapshot(): array
    {
        return BankContact::orderBy('bank_name')
            ->get(['bank_name', 'email', 'gestor_nome', 'gestor_contacto'])->toArray();
    }

    private function bankContactsProp(User $user, Proposal $proposal): array
    {
        $response = $this->actingAs($user)->get(route('process.detail', ['processId' => $proposal->id]));
        $response->assertOk();
        $rows = json_decode(json_encode($response->viewData('page')['props']['bankContacts']), true);

        return collect($rows)->keyBy('bank_name')->all();
    }

    private function send(User $user, Proposal $proposal, array $recipients, string $route = 'process.send-documents-to-banks'): void
    {
        $payload = ['note' => 'Nota', 'recipients' => $recipients, 'document_ids' => []];
        if ($route === 'process.schedule-bank-send') {
            $payload['scheduled_at'] = now()->addDay()->format('Y-m-d H:i:s');
        }

        $this->actingAs($user)
            ->post(route($route, ['id' => $proposal->id]), $payload)
            ->assertSessionHasNoErrors();
    }

    // -- A edição no processo ---------------------------------------------

    public function test_two_gestoras_editing_the_same_bank_never_see_each_others_change(): void
    {
        $anaProcess = $this->makeProcess($this->ana);
        $brunoProcess = $this->makeProcess($this->bruno);
        $before = $this->sharedSnapshot();

        $this->actingAs($this->ana)->patch(route('process.update-bank-manager', ['id' => $anaProcess->id]), [
            'bank_name' => 'BPI', 'email' => 'ana@bpi.pt', 'gestor_nome' => 'Ana Agência',
        ])->assertRedirect();

        // Âncora: a Ana vê a sua alteração no seu processo.
        $anaRows = $this->bankContactsProp($this->ana, $anaProcess);
        $this->assertSame('ana@bpi.pt', $anaRows['BPI']['email']);
        $this->assertSame('Ana Agência', $anaRows['BPI']['gestor_nome']);

        // O Bruno, no processo dele, continua a ver o padrão partilhado.
        $brunoRows = $this->bankContactsProp($this->bruno, $brunoProcess);
        $this->assertSame('partilhado@bpi.pt', $brunoRows['BPI']['email']);
        $this->assertSame('Partilhado BPI', $brunoRows['BPI']['gestor_nome']);

        $this->actingAs($this->bruno)->patch(route('process.update-bank-manager', ['id' => $brunoProcess->id]), [
            'bank_name' => 'BPI', 'email' => 'bruno@bpi.pt',
        ])->assertRedirect();

        $this->assertSame('ana@bpi.pt', $this->bankContactsProp($this->ana, $anaProcess)['BPI']['email']);
        $this->assertSame('bruno@bpi.pt', $this->bankContactsProp($this->bruno, $brunoProcess)['BPI']['email']);
        $this->assertSame($before, $this->sharedSnapshot());
    }

    // -- Os dois envios ----------------------------------------------------

    public function test_sending_now_writes_only_the_process_layer(): void
    {
        $proposal = $this->makeProcess($this->ana);
        $before = $this->sharedSnapshot();
        Mail::fake();

        $this->send($this->ana, $proposal, [[
            'bank_name' => 'BPI', 'email' => 'ana@bpi.pt', 'gestor_nome' => 'Ana Agência', 'gestor_contacto' => '939999999',
        ]]);

        // Âncora: o email saiu para o endereço escrito, e ficou no processo.
        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($m) => $m->hasTo('ana@bpi.pt'));
        $this->assertDatabaseHas('proposal_bank_managers', [
            'proposal_id' => $proposal->id, 'bank_name' => 'BPI',
            'email' => 'ana@bpi.pt', 'gestor_nome' => 'Ana Agência', 'gestor_contacto' => '939999999',
        ]);
        $this->assertSame($before, $this->sharedSnapshot());
    }

    public function test_scheduling_writes_only_the_process_layer(): void
    {
        $proposal = $this->makeProcess($this->ana);
        $before = $this->sharedSnapshot();

        $this->send($this->ana, $proposal, [[
            'bank_name' => 'CGD', 'email' => 'ana@cgd.pt', 'gestor_nome' => 'Ana CGD', 'gestor_contacto' => '938888888',
        ]], 'process.schedule-bank-send');

        $this->assertDatabaseCount('scheduled_bank_sends', 1);
        $this->assertDatabaseHas('proposal_bank_managers', [
            'proposal_id' => $proposal->id, 'bank_name' => 'CGD', 'email' => 'ana@cgd.pt',
        ]);
        $this->assertSame($before, $this->sharedSnapshot());
    }

    /** C5b do QA: um destinatário pontual com o nome de um banco não toca no email partilhado. */
    public function test_a_one_off_recipient_does_not_overwrite_the_shared_bank_email(): void
    {
        $proposal = $this->makeProcess($this->ana);
        $other = $this->makeProcess($this->bruno);
        Mail::fake();

        $this->send($this->ana, $proposal, [[
            'bank_name' => 'CGD', 'email' => 'pontual@exemplo.pt',
        ]]);

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($m) => $m->hasTo('pontual@exemplo.pt'));
        $this->assertSame('partilhado@cgd.pt', BankContact::where('bank_name', 'CGD')->value('email'));
        // E o processo do Bruno continua a resolver para o email partilhado.
        $this->assertSame('partilhado@cgd.pt', $this->bankContactsProp($this->bruno, $other)['CGD']['email']);
    }

    /** Enviar sem alterar nada não congela no processo valores que o padrão partilhado ainda pode corrigir. */
    public function test_an_unchanged_send_does_not_freeze_the_shared_values_into_the_process(): void
    {
        $proposal = $this->makeProcess($this->ana);
        Mail::fake();

        $this->send($this->ana, $proposal, [[
            'bank_name' => 'BPI', 'email' => 'partilhado@bpi.pt', 'gestor_nome' => 'Partilhado BPI', 'gestor_contacto' => '210000001',
        ]]);

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($m) => $m->hasTo('partilhado@bpi.pt'));
        $this->assertSame(0, ProposalBankManager::where('proposal_id', $proposal->id)->count());
    }

    // -- Os leitores ---------------------------------------------------------

    public function test_the_process_contact_card_and_send_modal_read_the_resolved_contact(): void
    {
        $proposal = $this->makeProcess($this->ana);
        // LF-1102: a camada do processo guarda o contacto inteiro (os escritores
        // completam-no com a camada de baixo); só o email difere do partilhado.
        ProposalBankManager::create([
            'proposal_id' => $proposal->id, 'bank_name' => 'BPI', 'email' => 'ana@bpi.pt',
            'gestor_nome' => 'Partilhado BPI', 'gestor_contacto' => '210000001',
        ]);

        $rows = $this->bankContactsProp($this->ana, $proposal);

        $this->assertSame('ana@bpi.pt', $rows['BPI']['email']);
        $this->assertTrue($rows['BPI']['overrides']['email']);
        $this->assertSame('process', $rows['BPI']['contact_source']);
        // Campo igual à camada de baixo: não marcado.
        $this->assertSame('Partilhado BPI', $rows['BPI']['gestor_nome']);
        $this->assertFalse($rows['BPI']['overrides']['gestor_nome']);
        // Outro banco do mesmo processo: tudo partilhado.
        $this->assertSame('partilhado@cgd.pt', $rows['CGD']['email']);
    }

    public function test_the_daily_reminder_goes_to_the_process_contact_and_other_processes_keep_the_shared_one(): void
    {
        $monday = Carbon::parse('next monday');
        $mine = $this->makeProcess($this->ana);
        $other = $this->makeProcess($this->bruno);
        foreach ([$mine, $other] as $p) {
            $p->forceFill([
                'stage' => 'Simulação banco',
                'banks_daily_reminder_time' => '09:00',
                'banks_auto_reminders_enabled' => true,
                'banks_first_sent_at' => $monday->copy()->subDays(3),
            ])->save();
            DB::table('proposal_email_logs')->insert([
                'proposal_id' => $p->id,
                'email_type_key' => 'documents_sent_to_bank',
                'recipient_email' => 'original@bpi.pt',
                'recipient_name' => 'BPI',
                'subject' => 'Processo de crédito — Documentação',
                'sent_at' => $monday->copy()->subDays(3),
                'created_at' => $monday->copy()->subDays(3),
                'updated_at' => $monday->copy()->subDays(3),
            ]);
        }
        ProposalBankManager::create(['proposal_id' => $mine->id, 'bank_name' => 'BPI', 'email' => 'ana@bpi.pt']);

        Carbon::setTestNow($monday->copy()->setTime(9, 30));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Carbon::setTestNow();

        $this->assertSame(1, Mail::sent(ProcessDocumentsToBanksMail::class)->filter(fn ($m) => $m->hasTo('ana@bpi.pt'))->count());
        $this->assertSame(1, Mail::sent(ProcessDocumentsToBanksMail::class)->filter(fn ($m) => $m->hasTo('partilhado@bpi.pt'))->count());
        $this->assertSame(0, Mail::sent(ProcessDocumentsToBanksMail::class)->filter(fn ($m) => $m->hasTo('original@bpi.pt'))->count());
    }

    // -- O único escritor do padrão partilhado -------------------------------

    public function test_the_bancos_mutuantes_page_still_edits_the_shared_record(): void
    {
        $proposal = $this->makeProcess($this->ana);
        $bpi = BankContact::where('bank_name', 'BPI')->first();

        // A Ana é Super Gestora (CreditManager): edita as predefinições da
        // empresa. (A antiga rota `update-gestor` saiu no LF-1102.)
        $this->actingAs($this->ana)
            ->patch(route('bancos-mutuantes.update', ['banco' => $bpi->id]), [
                'bank_name' => 'BPI', 'email' => 'novo-padrao@bpi.pt',
                'gestor_nome' => 'Partilhado BPI', 'gestor_contacto' => '210000001',
            ])
            ->assertRedirect();

        $this->assertSame('novo-padrao@bpi.pt', $bpi->fresh()->email);
        // E um processo sem override passa a ver o novo padrão.
        $this->assertSame('novo-padrao@bpi.pt', $this->bankContactsProp($this->ana, $proposal)['BPI']['email']);
    }

    /**
     * LF-1102 (passo 2 do LF-100449): o contacto de uma camada vale por inteiro.
     * Uma linha de processo só com o nome já não sai com o email partilhado ao
     * lado (o nome de uma agência com o email de outra). As linhas parciais
     * antigas foram completadas pela migração com o que mostravam.
     */
    public function test_a_partial_process_override_no_longer_mixes_fields_with_the_shared_contact(): void
    {
        $proposal = $this->makeProcess($this->ana);
        ProposalBankManager::create(['proposal_id' => $proposal->id, 'bank_name' => 'BPI', 'gestor_nome' => 'Ana Agência']);

        $row = $this->bankContactsProp($this->ana, $proposal)['BPI'];

        $this->assertSame('Ana Agência', $row['gestor_nome']);
        $this->assertSame('', $row['email']);
    }
}
