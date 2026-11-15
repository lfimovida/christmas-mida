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
use App\Models\UserBankContact;
use App\Services\ProcessEmail\ProcessEmailMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1102 — contactos dos bancos em três camadas: processo > padrão da gestora
 * atribuída ao processo > predefinições da empresa. O contacto vale por inteiro.
 *
 * Personagens: Ana e Bruno são Gestoras de Crédito (CreditTeamManager), cada uma
 * com o seu padrão para o BPI; Sara é Super Gestora (CreditManager); Dora é
 * Administrativa. Os valores das três camadas são todos diferentes, para que
 * uma leitura ou escrita na camada errada se veja.
 */
class BankContactLayersTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;
    private User $bruno;
    private User $sara;
    private User $dora;
    private BankContact $bpi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $this->seed(\Database\Seeders\EmailNotificationTypesSeeder::class);
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'AdministrativeCoordinator'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->ana = $this->userWith('CreditTeamManager');
        $this->bruno = $this->userWith('CreditTeamManager');
        $this->sara = $this->userWith('CreditManager');
        $this->dora = $this->userWith('AdministrativeCoordinator');

        $this->bpi = BankContact::updateOrCreate(['bank_name' => 'BPI'], [
            'email' => 'empresa@bpi.pt',
            'gestor_nome' => 'Empresa BPI',
            'gestor_contacto' => '210000001',
        ]);
        BankContact::updateOrCreate(['bank_name' => 'CGD'], [
            'email' => 'empresa@cgd.pt',
            'gestor_nome' => 'Empresa CGD',
            'gestor_contacto' => '210000002',
        ]);

        UserBankContact::create([
            'user_id' => $this->ana->id, 'bank_contact_id' => $this->bpi->id,
            'gestor_nome' => 'Ana Padrão', 'email' => 'ana-padrao@bpi.pt', 'gestor_contacto' => '930000001',
        ]);
        UserBankContact::create([
            'user_id' => $this->bruno->id, 'bank_contact_id' => $this->bpi->id,
            'gestor_nome' => 'Bruno Padrão', 'email' => 'bruno-padrao@bancobpi.pt', 'gestor_contacto' => '930000002',
        ]);
    }

    private function userWith(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function makeProcess(?User $gc): Proposal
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
            'creator_id' => $this->sara->id,
            'credit_manager_id' => $gc?->id,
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

    private function prop(User $user, Proposal $proposal, string $prop = 'bankContacts'): array
    {
        $response = $this->actingAs($user)->get(route('process.detail', ['processId' => $proposal->id]));
        $response->assertOk();
        $rows = json_decode(json_encode($response->viewData('page')['props'][$prop]), true);

        return collect($rows)->keyBy('bank_name')->all();
    }

    private function contact(array $row): array
    {
        return [$row['gestor_nome'], $row['email'], $row['gestor_contacto']];
    }

    /** Tudo o que não pode mudar quando se escreve num processo. */
    private function upperLayers(): array
    {
        return [
            BankContact::orderBy('id')->get(['bank_name', 'email', 'gestor_nome', 'gestor_contacto'])->toArray(),
            UserBankContact::orderBy('id')->get(['user_id', 'bank_contact_id', 'email', 'gestor_nome', 'gestor_contacto'])->toArray(),
        ];
    }

    // -- Resolução ---------------------------------------------------------

    public function test_each_process_resolves_its_assigned_gcs_default_and_falls_back_to_the_company(): void
    {
        $anas = $this->makeProcess($this->ana);
        $brunos = $this->makeProcess($this->bruno);
        $unassigned = $this->makeProcess(null);

        $this->assertSame(['Ana Padrão', 'ana-padrao@bpi.pt', '930000001'], $this->contact($this->prop($this->ana, $anas)['BPI']));
        $this->assertSame(['Bruno Padrão', 'bruno-padrao@bancobpi.pt', '930000002'], $this->contact($this->prop($this->bruno, $brunos)['BPI']));
        // Sem gestora atribuída: a empresa.
        $this->assertSame(['Empresa BPI', 'empresa@bpi.pt', '210000001'], $this->contact($this->prop($this->sara, $unassigned)['BPI']));
        // Banco sem padrão da gestora: a empresa.
        $this->assertSame(['Empresa CGD', 'empresa@cgd.pt', '210000002'], $this->contact($this->prop($this->ana, $anas)['CGD']));

        // A matriz do mapa lê o mesmo, com a origem.
        $matrix = $this->prop($this->ana, $anas, 'processBankManagers');
        $this->assertSame('gc', $matrix['BPI']['source']);
        $this->assertSame('company', $matrix['CGD']['source']);
        $this->assertSame(['Ana Padrão', 'ana-padrao@bpi.pt', '930000001'], $this->contact($matrix['BPI']));
    }

    /** O padrão é o da gestora ATRIBUÍDA, não o de quem abre o processo. */
    public function test_a_super_gestora_opening_a_gcs_process_sees_that_gcs_default_not_her_own(): void
    {
        UserBankContact::create([
            'user_id' => $this->sara->id, 'bank_contact_id' => $this->bpi->id,
            'gestor_nome' => 'Sara Padrão', 'email' => 'sara@bpi.pt', 'gestor_contacto' => '930000009',
        ]);
        $anas = $this->makeProcess($this->ana);

        $this->assertSame('ana-padrao@bpi.pt', $this->prop($this->sara, $anas)['BPI']['email']);
    }

    public function test_the_process_contact_wins_over_the_gc_default(): void
    {
        $anas = $this->makeProcess($this->ana);
        ProposalBankManager::create([
            'proposal_id' => $anas->id, 'bank_name' => 'BPI',
            'gestor_nome' => 'Processo BPI', 'email' => 'processo@bpi.pt', 'gestor_contacto' => '939999999',
        ]);

        $row = $this->prop($this->ana, $anas)['BPI'];
        $this->assertSame(['Processo BPI', 'processo@bpi.pt', '939999999'], $this->contact($row));
        $this->assertSame('process', $row['contact_source']);
    }

    // -- Escritas a partir do processo ------------------------------------

    public function test_an_inline_edit_starts_from_the_gc_default_and_stays_on_the_process(): void
    {
        $anas = $this->makeProcess($this->ana);
        $other = $this->makeProcess($this->ana);
        $before = $this->upperLayers();

        $this->actingAs($this->ana)->patch(route('process.update-bank-manager', ['id' => $anas->id]), [
            'bank_name' => 'BPI', 'email' => 'agencia@bpi.pt',
        ])->assertRedirect();

        // O contacto inteiro do processo: o email novo + o resto do padrão da Ana.
        $row = $this->prop($this->ana, $anas, 'processBankManagers')['BPI'];
        $this->assertSame(['Ana Padrão', 'agencia@bpi.pt', '930000001'], $this->contact($row));
        $this->assertSame(['gestor_nome' => false, 'email' => true, 'gestor_contacto' => false], $row['overrides']);
        // Nem a empresa nem os padrões mudaram; outro processo da mesma gestora não vê.
        $this->assertSame($before, $this->upperLayers());
        $this->assertSame('ana-padrao@bpi.pt', $this->prop($this->ana, $other)['BPI']['email']);

        // Limpar o campo devolve-lhe o valor da camada de baixo: o processo volta a seguir o padrão.
        $this->actingAs($this->ana)->patch(route('process.update-bank-manager', ['id' => $anas->id]), [
            'bank_name' => 'BPI', 'email' => null,
        ])->assertRedirect();
        $row = $this->prop($this->ana, $anas, 'processBankManagers')['BPI'];
        $this->assertSame('gc', $row['source']);
        $this->assertSame('ana-padrao@bpi.pt', $row['email']);
    }

    public function test_reset_restores_the_whole_contact_from_the_layer_below(): void
    {
        $anas = $this->makeProcess($this->ana);
        ProposalBankManager::create([
            'proposal_id' => $anas->id, 'bank_name' => 'BPI',
            'gestor_nome' => 'Processo BPI', 'email' => 'processo@bpi.pt', 'gestor_contacto' => '939999999',
        ]);

        $this->actingAs($this->ana)->patch(route('process.update-bank-manager', ['id' => $anas->id]), [
            'bank_name' => 'BPI', 'reset' => true,
        ])->assertRedirect();

        $this->assertSame(['Ana Padrão', 'ana-padrao@bpi.pt', '930000001'], $this->contact($this->prop($this->ana, $anas)['BPI']));
    }

    public function test_sending_goes_to_the_gc_default_and_an_edit_in_the_send_grid_stays_on_the_process(): void
    {
        $anas = $this->makeProcess($this->ana);
        $before = $this->upperLayers();
        Mail::fake();

        // Envio sem alterações: segue para o padrão da Ana e não congela nada no processo.
        $this->actingAs($this->ana)->post(route('process.send-documents-to-banks', ['id' => $anas->id]), [
            'note' => 'Nota', 'document_ids' => [],
            'recipients' => [['bank_name' => 'BPI', 'email' => 'ana-padrao@bpi.pt', 'gestor_nome' => 'Ana Padrão', 'gestor_contacto' => '930000001']],
        ])->assertSessionHasNoErrors();
        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($m) => $m->hasTo('ana-padrao@bpi.pt'));
        $this->assertSame(0, ProposalBankManager::where('proposal_id', $anas->id)->whereNotNull('email')->count());

        // Envio com o email corrigido na grelha: fica no processo, inteiro.
        $this->actingAs($this->ana)->post(route('process.send-documents-to-banks', ['id' => $anas->id]), [
            'note' => 'Nota', 'document_ids' => [],
            'recipients' => [['bank_name' => 'BPI', 'email' => 'corrigido@bpi.pt']],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('proposal_bank_managers', [
            'proposal_id' => $anas->id, 'bank_name' => 'BPI',
            'email' => 'corrigido@bpi.pt', 'gestor_nome' => 'Ana Padrão', 'gestor_contacto' => '930000001',
        ]);
        $this->assertSame($before, $this->upperLayers());
    }

    public function test_the_daily_reminder_goes_to_the_assigned_gcs_default(): void
    {
        $monday = Carbon::parse('next monday');
        $anas = $this->makeProcess($this->ana);
        $unassigned = $this->makeProcess(null);
        foreach ([$anas, $unassigned] as $p) {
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

        Carbon::setTestNow($monday->copy()->setTime(9, 30));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Carbon::setTestNow();

        $to = fn (string $email) => Mail::sent(ProcessDocumentsToBanksMail::class)->filter(fn ($m) => $m->hasTo($email))->count();
        $this->assertSame(1, $to('ana-padrao@bpi.pt'));
        $this->assertSame(1, $to('empresa@bpi.pt'));
        $this->assertSame(0, $to('original@bpi.pt'));
        $this->assertSame(0, $to('bruno-padrao@bancobpi.pt'));
    }

    /** Uma resposta do domínio do padrão da gestora é reconhecida como do banco. */
    public function test_an_incoming_email_from_the_gc_default_domain_matches_the_bank(): void
    {
        $brunos = $this->makeProcess($this->bruno);
        DB::table('proposal_email_logs')->insert([
            'proposal_id' => $brunos->id,
            'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'outro@exemplo-agencia.pt',
            'recipient_name' => 'BPI',
            'subject' => 'Processo de crédito — Documentação',
            'sent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $matcher = app(ProcessEmailMatcher::class);
        $this->assertSame('BPI', $matcher->bankFor($brunos, 'resposta@bancobpi.pt'));
        // Âncora: o domínio da empresa continua a casar.
        $this->assertSame('BPI', $matcher->bankFor($brunos, 'resposta@bpi.pt'));
    }

    // -- Autorização: a camada da empresa -----------------------------------

    public function test_a_gc_can_no_longer_edit_the_company_defaults(): void
    {
        $before = $this->upperLayers();

        // A guarda de papel (RoleMiddleware) recusa um pedido de página com um
        // redirect para a página inicial, e um pedido JSON com 403.
        $home = route('homepage');
        $this->actingAs($this->ana)->patch(route('bancos-mutuantes.update', ['banco' => $this->bpi->id]), [
            'bank_name' => 'BPI', 'email' => 'ana-tentou@bpi.pt',
        ])->assertRedirect($home);
        $this->actingAs($this->ana)->post(route('bancos-mutuantes.store'), ['bank_name' => 'Banco Novo'])->assertRedirect($home);
        $this->actingAs($this->ana)->delete(route('bancos-mutuantes.destroy', ['banco' => $this->bpi->id]))->assertRedirect($home);
        $this->actingAs($this->ana)->patchJson(route('bancos-mutuantes.update', ['banco' => $this->bpi->id]), [
            'bank_name' => 'BPI', 'email' => 'ana-tentou@bpi.pt',
        ])->assertForbidden();

        $this->assertSame(0, BankContact::where('bank_name', 'Banco Novo')->count());
        $this->assertSame($before, $this->upperLayers());
        // Mas continua a abrir a página (o seu contacto vive lá).
        $this->actingAs($this->ana)->get(route('bancos-mutuantes.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('canEditCompany', false)->where('hasPersonalLayer', true));
    }

    public function test_the_administrative_coordinator_edits_the_company_defaults(): void
    {
        $this->actingAs($this->dora)->get(route('bancos-mutuantes.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('canEditCompany', true)->where('hasPersonalLayer', false));

        $this->actingAs($this->dora)->patch(route('bancos-mutuantes.update', ['banco' => $this->bpi->id]), [
            'bank_name' => 'BPI', 'email' => 'novo@bpi.pt', 'gestor_nome' => 'Novo BPI',
        ])->assertRedirect(route('bancos-mutuantes.index'));

        $this->assertSame('novo@bpi.pt', $this->bpi->fresh()->email);
        // Uma gestora sem padrão no BPI passa a ver a empresa nova; a Ana mantém o seu.
        UserBankContact::where('user_id', $this->bruno->id)->delete();
        $this->assertSame('novo@bpi.pt', $this->prop($this->bruno, $this->makeProcess($this->bruno))['BPI']['email']);
        $this->assertSame('ana-padrao@bpi.pt', $this->prop($this->ana, $this->makeProcess($this->ana))['BPI']['email']);
    }

    // -- Autorização: o padrão da gestora (IDOR) ---------------------------

    public function test_the_page_only_shows_the_users_own_default(): void
    {
        $this->actingAs($this->ana)->get(route('bancos-mutuantes.index'))->assertOk()
            ->assertInertia(function ($page) {
                $bpi = collect($page->toArray()['props']['banks'])->firstWhere('bank_name', 'BPI');
                $this->assertSame('ana-padrao@bpi.pt', $bpi['mine']['email']);
                $this->assertStringNotContainsString('bruno-padrao', json_encode($page->toArray()['props']));
            });

        // A Dora não tem padrão: nenhuma linha de gestora viaja para ela.
        $this->actingAs($this->dora)->get(route('bancos-mutuantes.index'))->assertOk()
            ->assertInertia(function ($page) {
                $json = json_encode($page->toArray()['props']);
                $this->assertStringNotContainsString('ana-padrao', $json);
                $this->assertStringNotContainsString('bruno-padrao', $json);
            });
    }

    public function test_a_gc_writes_only_her_own_default_even_when_naming_another_user(): void
    {
        $this->actingAs($this->ana)->patch(route('bancos-mutuantes.update-mine', ['banco' => $this->bpi->id]), [
            'user_id' => $this->bruno->id,
            'gestor_nome' => 'Ana Nova', 'email' => 'ana-nova@bpi.pt', 'gestor_contacto' => '930000011',
        ])->assertRedirect(route('bancos-mutuantes.index'));

        $this->assertSame('ana-nova@bpi.pt', UserBankContact::where('user_id', $this->ana->id)->value('email'));
        $this->assertSame('bruno-padrao@bancobpi.pt', UserBankContact::where('user_id', $this->bruno->id)->value('email'));
        $this->assertSame('empresa@bpi.pt', $this->bpi->fresh()->email);
    }

    public function test_saving_the_company_values_or_nothing_removes_the_default(): void
    {
        $this->actingAs($this->ana)->patch(route('bancos-mutuantes.update-mine', ['banco' => $this->bpi->id]), [
            'gestor_nome' => 'Empresa BPI', 'email' => 'empresa@bpi.pt', 'gestor_contacto' => '210000001',
        ])->assertRedirect();
        $this->assertNull(UserBankContact::where('user_id', $this->ana->id)->first());

        $this->actingAs($this->bruno)->patch(route('bancos-mutuantes.update-mine', ['banco' => $this->bpi->id]), [
            'gestor_nome' => '', 'email' => '', 'gestor_contacto' => '',
        ])->assertRedirect();
        $this->assertNull(UserBankContact::where('user_id', $this->bruno->id)->first());
    }

    public function test_a_gc_cannot_write_the_process_layer_of_another_gcs_process(): void
    {
        $brunos = $this->makeProcess($this->bruno);

        $this->actingAs($this->ana)->patch(route('process.update-bank-manager', ['id' => $brunos->id]), [
            'bank_name' => 'BPI', 'email' => 'ana-intrusa@bpi.pt',
        ])->assertForbidden();

        $this->assertSame(0, ProposalBankManager::where('proposal_id', $brunos->id)->count());
    }

    public function test_a_gc_cannot_open_another_gcs_process_to_read_her_default(): void
    {
        $brunos = $this->makeProcess($this->bruno);

        $response = $this->actingAs($this->ana)->get(route('process.detail', ['processId' => $brunos->id]));

        $this->assertNotSame(200, $response->status());
        $this->assertStringNotContainsString('bruno-padrao', (string) $response->getContent());
    }

    public function test_removing_a_bank_removes_every_gcs_default_for_it(): void
    {
        $this->actingAs($this->dora)->delete(route('bancos-mutuantes.destroy', ['banco' => $this->bpi->id]))
            ->assertRedirect(route('bancos-mutuantes.index'));

        $this->assertSame(0, UserBankContact::where('bank_contact_id', $this->bpi->id)->count());
    }

    // -- Migração ------------------------------------------------------------

    /** Linhas de processo parciais de antes ficam completas com o que mostravam. */
    public function test_the_migration_completes_partial_process_rows_with_what_they_showed(): void
    {
        $p = $this->makeProcess(null);
        ProposalBankManager::create(['proposal_id' => $p->id, 'bank_name' => 'BPI', 'email' => 'antigo@bpi.pt']);
        ProposalBankManager::create(['proposal_id' => $p->id, 'bank_name' => 'Banco Livre', 'gestor_nome' => 'Livre']);
        ProposalBankManager::create(['proposal_id' => $p->id, 'bank_name' => 'CGD']);

        (require database_path('migrations/2026_11_01_100000_create_user_bank_contacts_table.php'))->up();

        $rows = ProposalBankManager::where('proposal_id', $p->id)->get()->keyBy('bank_name');
        $this->assertSame(['Empresa BPI', 'antigo@bpi.pt', '210000001'],
            [$rows['BPI']->gestor_nome, $rows['BPI']->email, $rows['BPI']->gestor_contacto]);
        // Fora do cadastro: nada a completar. Vazia: continua sem contacto (cai na empresa).
        $this->assertNull($rows['Banco Livre']->email);
        $this->assertNull($rows['CGD']->email);
        $this->assertSame(['Empresa BPI', 'antigo@bpi.pt', '210000001'], $this->contact($this->prop($this->sara, $p)['BPI']));
    }
}
