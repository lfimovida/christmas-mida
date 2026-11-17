<?php

namespace Tests\Feature;

use App\Mail\ProcessDocumentsToBanksMail;
use App\Models\AccountHolder;
use App\Models\BankContact;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\RgpdWithdrawalBankNoticeNotification;
use App\Services\BankEmailCorrelation;
use App\Services\Mida\MidaToolRegistry;
use App\Support\BankInternalNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1755 — L&F's own (intermediary) number at each bank. Filled in once per
 * bank in «Bancos Mutuantes»; every email the platform sends to that bank
 * about a process quotes it (subject, right after the [LF-n] token, and one
 * line in the body); the process's bank block shows it; Mida answers it for
 * the roles that open «Bancos Mutuantes». No number = nothing changes.
 */
class BankInternalNumberTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'AdministrativeCoordinator', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    private function makeProcess(): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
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
            'creator_id' => $this->creditManager->id,
            'stage' => 'Documentos Aprovados',
            'rgpd_consent_flow_exempt' => true,
            'priority' => 'media',
            'number' => 'TST-'.uniqid(),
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

    // -- The subject -------------------------------------------------------

    public function test_the_subject_quotes_the_number_right_after_the_token_and_the_token_still_parses(): void
    {
        $proposal = $this->makeProcess();
        $token = BankEmailCorrelation::token($proposal);

        $subject = BankEmailCorrelation::subject($proposal, 'Documentação do processo', null, '4711-A');

        $this->assertStringStartsWith($token.' Nº L&F 4711-A — ', $subject);
        $this->assertStringContainsString('Documentação do processo', $subject);
        $this->assertSame(
            BankEmailCorrelation::processReference($proposal),
            BankEmailCorrelation::processReferenceFromSubject($subject)
        );
    }

    public function test_no_number_leaves_the_subject_exactly_as_before(): void
    {
        $proposal = $this->makeProcess();

        $this->assertSame(
            BankEmailCorrelation::subject($proposal, 'Documentação do processo'),
            BankEmailCorrelation::subject($proposal, 'Documentação do processo', null, '  ')
        );
        $this->assertStringNotContainsString('Nº L&F', BankEmailCorrelation::subject($proposal, 'Documentação do processo'));
    }

    public function test_a_long_subject_keeps_the_number_because_it_sits_at_the_front(): void
    {
        $proposal = $this->makeProcess();

        $subject = BankEmailCorrelation::subject($proposal, '', str_repeat('palavra ', 60), '99887766');

        $this->assertLessThanOrEqual(240, mb_strlen($subject));
        $this->assertStringContainsString('Nº L&F 99887766', $subject);
    }

    // -- The lookup --------------------------------------------------------

    public function test_the_number_is_found_by_registry_id_first_then_by_name(): void
    {
        $bpi = BankContact::updateOrCreate(['bank_name' => 'BPI'], ['lf_internal_number' => ' 111 ']);
        BankContact::updateOrCreate(['bank_name' => 'CGD'], []);

        $this->assertSame('111', BankInternalNumber::for($bpi->id, 'nome antigo'));
        $this->assertSame('111', BankInternalNumber::for(null, ' bpi '));
        $this->assertNull(BankInternalNumber::for(null, 'CGD'), 'empty = none');
        $this->assertNull(BankInternalNumber::for(null, 'Banco que não existe'));
        $this->assertNull(BankInternalNumber::for(null, null));
    }

    // -- Documents / custom email to the banks ----------------------------

    public function test_each_bank_gets_its_own_number_and_a_bank_without_one_gets_none(): void
    {
        BankContact::updateOrCreate(['bank_name' => 'BPI'], ['email' => 'gestor@bpi-teste.pt', 'lf_internal_number' => 'BPI-555']);
        BankContact::updateOrCreate(['bank_name' => 'CGD'], ['email' => 'gestor@cgd-teste.pt']);
        $proposal = $this->makeProcess();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note' => 'Bom dia, segue informação.',
                'recipients' => [
                    ['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt', 'gestor_nome' => 'Gestor BPI', 'gestor_contacto' => '210000000'],
                    ['bank_name' => 'CGD', 'email' => 'gestor@cgd-teste.pt', 'gestor_nome' => 'Gestor CGD', 'gestor_contacto' => '210000001'],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $token = BankEmailCorrelation::token($proposal);

        Mail::assertSent(ProcessDocumentsToBanksMail::class, function ($mail) use ($token) {
            if (! $mail->hasTo('gestor@bpi-teste.pt')) {
                return false;
            }
            $html = $mail->render();

            return str_starts_with($mail->envelope()->subject, $token.' Nº L&F BPI-555')
                && str_contains($html, 'Nº interno L&amp;F neste banco')
                && str_contains($html, 'BPI-555');
        });
        Mail::assertSent(ProcessDocumentsToBanksMail::class, function ($mail) {
            return $mail->hasTo('gestor@cgd-teste.pt')
                && ! str_contains($mail->envelope()->subject, 'Nº L&F')
                && ! str_contains($mail->render(), 'Nº interno L&amp;F');
        });

        // The history row keeps the subject that actually went to that bank.
        $this->assertStringContainsString('Nº L&F BPI-555', DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)->where('recipient_email', 'gestor@bpi-teste.pt')->value('subject'));
        $this->assertStringNotContainsString('Nº L&F', DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)->where('recipient_email', 'gestor@cgd-teste.pt')->value('subject'));
    }

    // -- Daily reminder ----------------------------------------------------

    public function test_the_daily_reminder_quotes_the_banks_number(): void
    {
        $bpi = BankContact::updateOrCreate(['bank_name' => 'BPI'], ['email' => 'gestor@bpi-teste.pt', 'lf_internal_number' => '8080']);
        $proposal = $this->makeProcess();
        $monday = \Illuminate\Support\Carbon::parse('next monday');
        $proposal->forceFill([
            'stage' => 'Simulação banco',
            'banks_daily_reminder_time' => '09:00',
            'banks_auto_reminders_enabled' => true,
            'banks_first_sent_at' => $monday->copy()->subDays(3),
        ])->save();
        DB::table('proposal_email_logs')->insert([
            'proposal_id' => $proposal->id,
            'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'gestor@bpi-teste.pt',
            'recipient_name' => 'BPI',
            'bank_contact_id' => $bpi->id,
            'subject' => 'Documentação',
            'context' => json_encode(['bank_name' => 'BPI', 'has_documents' => true]),
            'sent_at' => $monday->copy()->subDays(3),
            'created_at' => $monday->copy()->subDays(3),
            'updated_at' => $monday->copy()->subDays(3),
        ]);

        \Illuminate\Support\Carbon::setTestNow($monday->copy()->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo('gestor@bpi-teste.pt')
            && $mail->isReminder
            && str_contains($mail->envelope()->subject, 'Nº L&F 8080')
            && str_contains($mail->render(), '8080'));

        \Illuminate\Support\Carbon::setTestNow();
    }

    // -- RGPD withdrawal notice to a bank ---------------------------------

    public function test_the_rgpd_notice_to_a_bank_quotes_its_number(): void
    {
        BankContact::updateOrCreate(['bank_name' => 'BPI'], ['email' => 'gestor@bpi-teste.pt', 'lf_internal_number' => 'R-12']);
        BankContact::updateOrCreate(['bank_name' => 'CGD'], ['email' => 'gestor@cgd-teste.pt']);
        $proposal = $this->makeProcess();

        Notification::fake();

        $notify = new \ReflectionMethod(\App\Services\RgpdConsentWithdrawalService::class, 'notifyBanks');
        $notify->setAccessible(true);
        $notify->invoke(null, $proposal, [
            'client_name' => 'João Silva',
            'bank_recipients' => [
                ['email' => 'gestor@bpi-teste.pt', 'bank_name' => 'BPI'],
                ['email' => 'gestor@cgd-teste.pt', 'bank_name' => 'CGD'],
            ],
        ]);

        Notification::assertSentOnDemand(RgpdWithdrawalBankNoticeNotification::class, function ($n, $channels, $notifiable) {
            if (($notifiable->routes['mail'] ?? null) !== 'gestor@bpi-teste.pt') {
                return false;
            }
            $mail = $n->toMail($notifiable);

            return str_contains($mail->subject, 'Nº L&F R-12')
                && str_contains((string) $mail->render(), 'R-12');
        });
        Notification::assertSentOnDemand(RgpdWithdrawalBankNoticeNotification::class, function ($n, $channels, $notifiable) {
            if (($notifiable->routes['mail'] ?? null) !== 'gestor@cgd-teste.pt') {
                return false;
            }

            return ! str_contains($n->toMail($notifiable)->subject, 'Nº L&F');
        });
    }

    // -- Bancos Mutuantes admin -------------------------------------------

    public function test_a_company_editor_sets_and_clears_the_number_and_the_page_shows_it(): void
    {
        $bank = BankContact::updateOrCreate(['bank_name' => 'BPI'], []);

        $this->actingAs($this->creditManager)
            ->patch(route('bancos-mutuantes.update', $bank), ['bank_name' => 'BPI', 'lf_internal_number' => '  12345  '])
            ->assertRedirect();
        $this->assertSame('12345', $bank->fresh()->lf_internal_number);

        $this->withoutVite();
        $banks = $this->actingAs($this->creditManager)->get(route('bancos-mutuantes.index'))
            ->assertOk()->viewData('page')['props']['banks'];
        $this->assertSame('12345', collect($banks)->firstWhere('bank_name', 'BPI')['lf_internal_number']);

        // A save from a form that does not send the field keeps it.
        $this->actingAs($this->creditManager)
            ->patch(route('bancos-mutuantes.update', $bank), ['bank_name' => 'BPI'])
            ->assertRedirect();
        $this->assertSame('12345', $bank->fresh()->lf_internal_number);

        // Sent empty = cleared.
        $this->actingAs($this->creditManager)
            ->patch(route('bancos-mutuantes.update', $bank), ['bank_name' => 'BPI', 'lf_internal_number' => ''])
            ->assertRedirect();
        $this->assertNull($bank->fresh()->lf_internal_number);
    }

    public function test_the_number_is_validated_and_set_on_create(): void
    {
        $this->actingAs($this->creditManager)
            ->post(route('bancos-mutuantes.store'), ['bank_name' => 'Banco Novo', 'lf_internal_number' => str_repeat('9', 65)])
            ->assertSessionHasErrors('lf_internal_number');

        // Only letters, digits, space and . / _ - (t44 LOW 1): it lands in the subject.
        foreach (['[LF-999]', "12\r\nBcc: x@y.z", 'ab<script>'] as $bad) {
            $this->actingAs($this->creditManager)
                ->post(route('bancos-mutuantes.store'), ['bank_name' => 'Banco Novo', 'lf_internal_number' => $bad])
                ->assertSessionHasErrors('lf_internal_number');
        }
        $this->assertFalse(BankContact::where('bank_name', 'Banco Novo')->exists());

        // #1075 validation: the message says which characters are allowed, in pt-PT,
        // on create and on edit (it read «O campo "lf internal number" …»).
        $allowed = 'O número interno só pode ter letras, números, espaços e os sinais . / _ -';
        $this->actingAs($this->creditManager)
            ->post(route('bancos-mutuantes.store'), ['bank_name' => 'Banco Novo', 'lf_internal_number' => '[LF-1]'])
            ->assertSessionHasErrors(['lf_internal_number' => $allowed]);
        $bpi = BankContact::updateOrCreate(['bank_name' => 'BPI'], ['email' => 'gestor@bpi-teste.pt']);
        $this->actingAs($this->creditManager)
            ->patch(route('bancos-mutuantes.update', $bpi), ['bank_name' => 'BPI', 'lf_internal_number' => '[LF-1]'])
            ->assertSessionHasErrors(['lf_internal_number' => $allowed]);
        $this->actingAs($this->creditManager)
            ->post(route('bancos-mutuantes.store'), ['bank_name' => 'Banco Novo', 'lf_internal_number' => str_repeat('9', 65)])
            ->assertSessionHasErrors(['lf_internal_number' => 'O campo "número interno L&F" não pode ser superior a 64 caracteres.']);

        $this->actingAs($this->creditManager)
            ->post(route('bancos-mutuantes.store'), ['bank_name' => 'Banco Novo', 'lf_internal_number' => 'BN-1'])
            ->assertRedirect();
        $this->assertSame('BN-1', BankContact::where('bank_name', 'Banco Novo')->value('lf_internal_number'));
    }

    public function test_a_credit_team_manager_cannot_change_the_number(): void
    {
        $bank = BankContact::updateOrCreate(['bank_name' => 'BPI'], ['lf_internal_number' => '1']);
        $gestora = User::factory()->create();
        $gestora->assignRole('CreditTeamManager');

        $this->actingAs($gestora)
            ->patch(route('bancos-mutuantes.update', $bank), ['bank_name' => 'BPI', 'lf_internal_number' => '2'])
            // The role middleware refuses with a redirect home, not a 403.
            ->assertSessionMissing('success');
        $this->assertSame('1', $bank->fresh()->lf_internal_number);
    }

    // -- The process page -------------------------------------------------

    public function test_the_process_bank_block_receives_each_banks_number(): void
    {
        BankContact::updateOrCreate(['bank_name' => 'BPI'], ['email' => 'gestor@bpi-teste.pt', 'lf_internal_number' => 'P-9']);
        BankContact::updateOrCreate(['bank_name' => 'CGD'], ['email' => 'gestor@cgd-teste.pt']);
        $proposal = $this->makeProcess();
        $proposal->forceFill(['stage' => 'Simulação banco'])->save();
        $this->withoutVite();

        $props = $this->actingAs($this->creditManager)->get("/processos/detalhe/{$proposal->id}")
            ->assertOk()->viewData('page')['props'];

        $banks = collect($props['bankContacts'])->keyBy('bank_name');
        $this->assertSame('P-9', $banks['BPI']['lf_internal_number']);
        $this->assertNull($banks['CGD']['lf_internal_number']);

        // The «Bancos Mutuantes» block of the process renders processBankManagers,
        // not bankContacts (#1075 validation: the row showed «—» for every bank).
        $managers = collect($props['processBankManagers'])->keyBy('bank_name');
        $this->assertSame('P-9', $managers['BPI']['lf_internal_number']);
        $this->assertNull($managers['CGD']['lf_internal_number']);
    }

    // -- Mida --------------------------------------------------------------

    public function test_mida_answers_the_number_for_the_roles_that_open_bancos_mutuantes(): void
    {
        BankContact::updateOrCreate(['bank_name' => 'BPI'], ['lf_internal_number' => 'M-77']);
        BankContact::updateOrCreate(['bank_name' => 'CGD'], []);
        $registry = app(MidaToolRegistry::class);

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'AdministrativeCoordinator'] as $role) {
            $user = User::factory()->create();
            $user->assignRole($role);
            $this->assertContains('lender_bank_numbers', array_map(
                fn ($d) => $d['function']['name'], $registry->definitionsForUser($user)
            ), $role);

            $result = $registry->execute('lender_bank_numbers', ['bank' => 'bpi'], $user);
            $this->assertTrue($result['ok'], $role);
            $payload = json_decode($result['content'], true);
            $this->assertSame([['bank' => 'BPI', 'lf_internal_number' => 'M-77']], $payload['banks'], $role);
        }

        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $all = json_decode($registry->execute('lender_bank_numbers', [], $ceo)['content'], true);
        $byBank = collect($all['banks'])->keyBy('bank');
        $this->assertSame('M-77', $byBank['BPI']['lf_internal_number']);
        $this->assertNull($byBank['CGD']['lf_internal_number']);
    }

    public function test_mida_does_not_offer_the_number_to_other_roles(): void
    {
        BankContact::updateOrCreate(['bank_name' => 'BPI'], ['lf_internal_number' => 'M-77']);
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');
        $registry = app(MidaToolRegistry::class);

        $this->assertNotContains('lender_bank_numbers', array_map(
            fn ($d) => $d['function']['name'], $registry->definitionsForUser($consultant)
        ));
        $result = $registry->execute('lender_bank_numbers', ['bank' => 'BPI'], $consultant);
        $this->assertFalse($result['ok']);
        $this->assertStringNotContainsString('M-77', $result['content']);
    }
}
