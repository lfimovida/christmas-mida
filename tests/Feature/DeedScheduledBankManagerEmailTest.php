<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BankContact;
use App\Models\BusinessSector;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalBankManager;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\FundingDeedScheduledClientNotification;
use App\Notifications\FundingDeedScheduledConsultantNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1112 (André, 21/10): quando o processo passa a «Escrituras Agendada», o
 * cliente e o consultor recebem os contactos do gestor do banco escolhido —
 * dois tipos com interruptor próprio em Definições de Email. Sem gestor
 * registado, nada sai e a GC é avisada. Conduzido pelas duas rotas reais de
 * mudança de etapa (o bloco de notificações está duplicado entre elas).
 */
class DeedScheduledBankManagerEmailTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_EMAIL = 'cliente.escritura@example.invalid';

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CreditManager', 'CEO', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->consultant = User::factory()->create(['email' => 'consultor.escritura@example.invalid']);
        $this->consultant->assignRole('Consultant');

        BankContact::updateOrCreate(['bank_name' => 'BPI'], [
            'gestor_nome'     => 'Rita Gestora',
            'email'           => 'rita@bpi.example.invalid',
            'gestor_contacto' => '210000111',
        ]);

        // Ship OFF (see the first test); the behaviour tests switch them on,
        // as an admin would in Definições de Email.
        $this->setEnabled('funding_deed_scheduled_client', true);
        $this->setEnabled('funding_deed_scheduled_consultant', true);
    }

    private function makeProposal(string $stage = 'Crédito Aprovado', ?string $selectedBank = 'BPI'): Proposal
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
            'stage'              => $stage,
            'priority'           => 'media',
            'creator_id'         => $this->consultant->id,
        ]);
        $proposal->forceFill(['selected_bank_name' => $selectedBank])->save();

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'requested_capital' => 150000,
        ]);

        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Cliente Escritura',
            'email'               => self::CLIENT_EMAIL,
            'phone_number'        => '910000000',
            'first_holder'        => true,
        ]);
        $holder->save();

        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => self::CLIENT_EMAIL,
            'client_name'       => 'Cliente Escritura',
            'token'             => Str::random(48),
            'sent_at'           => now()->subDays(2),
            'signed_at'         => now()->subDay(),
        ])->save();

        return $proposal->fresh();
    }

    private function creditManager(): User
    {
        $user = User::factory()->create();
        $user->assignRole('CreditManager');

        return $user;
    }

    private function move(Proposal $proposal, string $stage, string $route = 'process.update-stage')
    {
        return $this->actingAs($this->creditManager())
            ->patch(route($route, ['id' => $proposal->id]), ['stage' => $stage]);
    }

    private function setEnabled(string $key, bool $enabled): void
    {
        EmailNotificationType::where('key', $key)->firstOrFail()->setting->update(['is_enabled' => $enabled]);
    }

    private function clientGot(callable $check = null): void
    {
        Notification::assertSentOnDemand(
            FundingDeedScheduledClientNotification::class,
            function ($notification, $channels, $notifiable) use ($check) {
                return $notifiable->routes['mail'] === self::CLIENT_EMAIL
                    && ($check === null || $check($this->dataOf($notification)));
            }
        );
    }

    private function dataOf($notification): array
    {
        return (fn () => $this->data)->call($notification);
    }

    public function test_the_types_ship_switched_off_in_email_settings(): void
    {
        // The migration's own row, before setUp switched them on.
        $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_11_01_120000_add_deed_scheduled_notification_types.php']);
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_01_120000_add_deed_scheduled_notification_types.php']);

        foreach (['funding_deed_scheduled_client' => 'form_email', 'funding_deed_scheduled_consultant' => 'creator_id'] as $key => $field) {
            $type = EmailNotificationType::where('key', $key)->first();
            $this->assertNotNull($type, "{$key} tem de existir em Definições de Email");
            $this->assertFalse($type->setting->is_enabled, "{$key} sai DESLIGADO: liga-se depois de a L&F aprovar o texto");
            $this->assertSame($field, $type->setting->user_related_field);
        }
        $this->assertContains('funding_deed_scheduled_client', EmailNotificationType::CLIENT_FACING_KEYS);
    }

    public function test_client_and_consultant_get_the_bank_managers_contacts(): void
    {
        Notification::fake();
        $proposal = $this->makeProposal();

        $this->move($proposal, 'Escrituras Agendada')->assertSuccessful()->assertJsonPath('warning', null);

        $this->assertSame('Escrituras Agendada', $proposal->fresh()->stage);
        $this->clientGot(fn ($d) => $d['bank_name'] === 'BPI'
            && $d['bank_manager_name'] === 'Rita Gestora'
            && $d['bank_manager_phone'] === '210000111'
            && $d['bank_manager_email'] === 'rita@bpi.example.invalid');
        Notification::assertSentTo($this->consultant, FundingDeedScheduledConsultantNotification::class);
    }

    public function test_the_detail_page_route_sends_it_too(): void
    {
        Notification::fake();
        $proposal = $this->makeProposal();

        $this->move($proposal, 'Escrituras Agendada', 'process.update-stage-detail')->assertRedirect();

        $this->clientGot();
        Notification::assertSentTo($this->consultant, FundingDeedScheduledConsultantNotification::class);
    }

    public function test_the_processs_own_manager_wins_over_the_bank_registry(): void
    {
        Notification::fake();
        $proposal = $this->makeProposal();
        ProposalBankManager::create([
            'proposal_id'     => $proposal->id,
            'bank_name'       => 'BPI',
            'gestor_nome'     => 'Balcão Tomar — Nuno',
            'email'           => 'nuno@bpi-tomar.example.invalid',
            'gestor_contacto' => '249000000',
        ]);

        $this->move($proposal, 'Escrituras Agendada')->assertSuccessful();

        $this->clientGot(fn ($d) => $d['bank_manager_name'] === 'Balcão Tomar — Nuno'
            && $d['bank_manager_phone'] === '249000000'
            && $d['bank_manager_email'] === 'nuno@bpi-tomar.example.invalid');
    }

    /**
     * LF-1102 (#818): the process's contact wins as a WHOLE, never field by
     * field — a process contact without an email must not borrow the
     * registry's email (it would pair Nuno's name with Rita's address).
     */
    public function test_a_process_contact_without_email_does_not_borrow_the_registrys_email(): void
    {
        Notification::fake();
        $proposal = $this->makeProposal();
        ProposalBankManager::create([
            'proposal_id'     => $proposal->id,
            'bank_name'       => 'BPI',
            'gestor_nome'     => 'Balcão Tomar — Nuno',
            'gestor_contacto' => '249000000',
        ]);

        $this->move($proposal, 'Escrituras Agendada')->assertSuccessful();

        $this->clientGot(fn ($d) => $d['bank_manager_name'] === 'Balcão Tomar — Nuno'
            && $d['bank_manager_phone'] === '249000000'
            && $d['bank_manager_email'] === null);
        Notification::assertNotSentTo(
            Notification::route('mail', self::CLIENT_EMAIL),
            FundingDeedScheduledClientNotification::class,
            fn ($notification) => $this->dataOf($notification)['bank_manager_email'] === 'rita@bpi.example.invalid'
        );
    }

    public function test_without_a_manager_nothing_is_sent_and_the_gc_is_warned(): void
    {
        Notification::fake();
        BankContact::where('bank_name', 'BPI')->update(['gestor_nome' => null, 'email' => null, 'gestor_contacto' => null]);
        $proposal = $this->makeProposal();

        $response = $this->move($proposal, 'Escrituras Agendada')->assertSuccessful();

        $this->assertSame('Escrituras Agendada', $proposal->fresh()->stage, 'a etapa muda na mesma');
        $this->assertStringContainsString('NÃO foram enviados', (string) $response->json('warning'));
        $this->assertStringContainsString('o nome do gestor', (string) $response->json('warning'));
        Notification::assertNotSentTo(Notification::route('mail', self::CLIENT_EMAIL), FundingDeedScheduledClientNotification::class);
        Notification::assertNotSentTo($this->consultant, FundingDeedScheduledConsultantNotification::class);
        $this->assertTrue(
            DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)
                ->where('description', 'like', '%contactos do gestor do banco NÃO foram enviados%')->exists(),
            'fica uma linha no histórico do processo'
        );
    }

    public function test_without_a_chosen_bank_nothing_is_sent_and_the_gc_is_warned(): void
    {
        Notification::fake();
        $proposal = $this->makeProposal('Crédito Aprovado', null);

        $response = $this->move($proposal, 'Escrituras Agendada')->assertSuccessful();

        $this->assertStringContainsString('não tem banco escolhido', (string) $response->json('warning'));
        Notification::assertNothingSent();
    }

    public function test_a_name_and_a_phone_without_email_is_enough(): void
    {
        Notification::fake();
        BankContact::where('bank_name', 'BPI')->update(['email' => null]);
        $proposal = $this->makeProposal();

        $this->move($proposal, 'Escrituras Agendada')->assertSuccessful()->assertJsonPath('warning', null);

        $this->clientGot(fn ($d) => $d['bank_manager_email'] === null && $d['bank_manager_phone'] === '210000111');
    }

    public function test_each_switch_holds_its_own_recipient(): void
    {
        Notification::fake();
        $this->setEnabled('funding_deed_scheduled_client', false);
        $proposal = $this->makeProposal();
        $this->move($proposal, 'Escrituras Agendada')->assertSuccessful();
        Notification::assertNotSentTo(Notification::route('mail', self::CLIENT_EMAIL), FundingDeedScheduledClientNotification::class);
        Notification::assertSentTo($this->consultant, FundingDeedScheduledConsultantNotification::class);

        Notification::fake();
        $this->setEnabled('funding_deed_scheduled_client', true);
        $this->setEnabled('funding_deed_scheduled_consultant', false);
        $other = $this->makeProposal();
        $this->move($other, 'Escrituras Agendada')->assertSuccessful();
        $this->clientGot();
        Notification::assertNotSentTo($this->consultant, FundingDeedScheduledConsultantNotification::class);
    }

    public function test_with_both_switches_off_there_is_no_email_and_no_warning(): void
    {
        Notification::fake();
        $this->setEnabled('funding_deed_scheduled_client', false);
        $this->setEnabled('funding_deed_scheduled_consultant', false);
        BankContact::where('bank_name', 'BPI')->update(['gestor_nome' => null]);
        $proposal = $this->makeProposal();

        $this->move($proposal, 'Escrituras Agendada')->assertSuccessful()->assertJsonPath('warning', null);

        Notification::assertNotSentTo(Notification::route('mail', self::CLIENT_EMAIL), FundingDeedScheduledClientNotification::class);
        Notification::assertNotSentTo($this->consultant, FundingDeedScheduledConsultantNotification::class);
    }

    public function test_other_stages_do_not_send_it(): void
    {
        Notification::fake();
        $proposal = $this->makeProposal('Banco Selecionado');

        $this->move($proposal, 'Crédito Aprovado')->assertSuccessful();

        Notification::assertNotSentTo(Notification::route('mail', self::CLIENT_EMAIL), FundingDeedScheduledClientNotification::class);
        Notification::assertNotSentTo($this->consultant, FundingDeedScheduledConsultantNotification::class);
    }

    public function test_going_back_and_forward_does_not_email_the_client_twice(): void
    {
        $proposal = $this->makeProposal();
        $this->move($proposal, 'Escrituras Agendada')->assertSuccessful();
        $this->assertSame(1, DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)
            ->where('email_type_key', 'funding_deed_scheduled_client')->where('recipient_email', self::CLIENT_EMAIL)->count());

        $this->move($proposal, 'Crédito Aprovado')->assertSuccessful();
        Notification::fake();
        $this->move($proposal->fresh(), 'Escrituras Agendada')->assertSuccessful();

        Notification::assertNotSentTo(Notification::route('mail', self::CLIENT_EMAIL), FundingDeedScheduledClientNotification::class);
    }

    public function test_going_back_and_forward_does_not_email_the_consultant_twice(): void
    {
        $proposal = $this->makeProposal();
        $this->move($proposal, 'Escrituras Agendada')->assertSuccessful();
        $this->assertSame(1, DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)
            ->where('email_type_key', 'funding_deed_scheduled_consultant')->count(), 'o envio ao consultor fica no registo');

        $this->move($proposal, 'Crédito Aprovado')->assertSuccessful();
        Notification::fake();
        $this->move($proposal->fresh(), 'Escrituras Agendada')->assertSuccessful();

        Notification::assertNotSentTo($this->consultant, FundingDeedScheduledConsultantNotification::class);
        $this->assertTrue(
            DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)
                ->where('description', 'like', 'Email ao consultor não reenviado%')->exists()
        );
    }

    public function test_the_client_email_carries_the_rgpd_withdraw_link(): void
    {
        Notification::fake();
        $proposal = $this->makeProposal();

        $this->move($proposal, 'Escrituras Agendada')->assertSuccessful();

        $this->clientGot(fn ($d) => !empty($d['rgpd_withdraw_url']));
    }

    /**
     * The withdrawal link carries the CLIENT's consent token. It goes in the
     * client's send only: the consultant's notification is stored (bell row)
     * and rendered for staff, and must not hold it.
     */
    public function test_the_consultant_never_gets_the_clients_withdrawal_token(): void
    {
        $proposal = $this->makeProposal();
        $token = (string) ProposalRgpdConsent::where('proposal_id', $proposal->id)->value('token');
        $this->assertNotSame('', $token);

        // The stored bell row, from a real send.
        $other = $this->makeProposal();
        $otherToken = (string) ProposalRgpdConsent::where('proposal_id', $other->id)->value('token');
        $this->move($other, 'Escrituras Agendada')->assertSuccessful();
        $rows = DB::table('notifications')
            ->where('notifiable_id', $this->consultant->id)
            ->where('type', FundingDeedScheduledConsultantNotification::class)
            ->pluck('data');
        $this->assertNotEmpty($rows, 'the consultant bell row exists');
        foreach ($rows as $data) {
            $this->assertStringNotContainsString($otherToken, (string) $data);
            $this->assertStringNotContainsString('rgpd_withdraw_url', (string) $data);
        }

        // Payload, as handed to the notification.
        Notification::fake();
        $this->move($proposal, 'Escrituras Agendada')->assertSuccessful();
        $this->clientGot(fn ($d) => str_contains((string) ($d['rgpd_withdraw_url'] ?? ''), $token));
        $sent = Notification::sent($this->consultant, FundingDeedScheduledConsultantNotification::class);
        $this->assertCount(1, $sent);
        $payload = $this->dataOf($sent->first());
        $this->assertArrayNotHasKey('rgpd_withdraw_url', $payload);
        $this->assertStringNotContainsString($token, json_encode($payload));
        // The email the consultant reads.
        $html = (string) $sent->first()->toMail($this->consultant)->render();
        $this->assertStringNotContainsString($token, $html);
    }

    public function test_the_withdraw_footer_renders_with_and_without_the_link(): void
    {
        $proposal = $this->makeProposal();
        $base = [
            'client_name'        => 'Cliente Escritura',
            'bank_name'          => 'BPI',
            'bank_manager_name'  => 'Rita Gestora',
            'bank_manager_phone' => '210000111',
        ];
        $render = fn (array $data) => (string) (new FundingDeedScheduledClientNotification($data, $proposal))
            ->toMail(Notification::route('mail', self::CLIENT_EMAIL))->render();

        $with = $render($base + ['rgpd_withdraw_url' => 'https://lf.example.invalid/rgpd/abc']);
        $this->assertStringContainsString('retirar o teu consentimento RGPD', $with);
        $this->assertStringContainsString('https://lf.example.invalid/rgpd/abc', $with);

        $without = $render($base);
        $this->assertStringContainsString('Rita Gestora', $without);
        $this->assertStringNotContainsString('retirar o teu consentimento RGPD', $without);
    }

    public function test_the_client_email_renders_the_contacts(): void
    {
        $proposal = $this->makeProposal();
        $html = (new FundingDeedScheduledClientNotification([
            'client_name'        => 'Cliente Escritura',
            'proposal_number'    => '5123',
            'bank_name'          => 'BPI',
            'bank_manager_name'  => 'Rita Gestora',
            'bank_manager_phone' => '210000111',
            'bank_manager_email' => 'rita@bpi.example.invalid',
        ], $proposal))->toMail(Notification::route('mail', self::CLIENT_EMAIL))->render();

        foreach (['Rita Gestora', '210000111', 'rita@bpi.example.invalid', 'BPI', '5123'] as $needle) {
            $this->assertStringContainsString($needle, (string) $html);
        }

        $html = (new FundingDeedScheduledConsultantNotification([
            'client_name'         => 'Cliente Escritura',
            'proposal_number'     => '5123',
            'bank_name'           => 'BPI',
            'bank_manager_name'   => 'Rita Gestora',
            'bank_manager_phone'  => '210000111',
            'proposal_detail_url' => 'https://lf.example.invalid/processos/detalhe/5123',
        ], $proposal))->toMail($this->consultant)->render();

        foreach (['Rita Gestora', '210000111', 'Cliente Escritura', 'processos/detalhe/5123'] as $needle) {
            $this->assertStringContainsString($needle, (string) $html);
        }
    }

    /**
     * LF-100438 (revisão a2 do #702): a quarta etapa com email ao cliente segue
     * as outras três. Sem titular, a GC é avisada e fica a linha pendente; o
     * consultor recebe os contactos na mesma. Antes, `$clientOn && $firstHolder`
     * calava o caso.
     */
    public function test_without_a_titular_the_gc_is_warned_and_the_consultant_still_gets_it(): void
    {
        Notification::fake();
        $proposal = $this->makeProposal();
        $proposal->forceFill(['rgpd_consent_flow_exempt' => true])->save();
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->delete();
        AccountHolder::where('funding_proposal_id', FundingProposal::where('proposal_id', $proposal->id)->value('id'))->delete();

        $warning = $this->move($proposal, 'Escrituras Agendada')->assertSuccessful()->json('warning');

        $this->assertSame('Escrituras Agendada', $proposal->fresh()->stage);
        $this->assertIsString($warning);
        $this->assertStringContainsString('NÃO foi enviado', $warning);
        $this->assertStringContainsString('não tem titular', $warning);
        $this->assertSame(1, ProposalEmailLog::pendingFor($proposal)
            ->filter(fn ($row) => ($row->context['attempted_type_key'] ?? null) === 'funding_deed_scheduled_client')
            ->count());
        Notification::assertSentTo($this->consultant, FundingDeedScheduledConsultantNotification::class);
    }

    /**
     * LF-100438: só o tipo do cliente desligado (o do consultor ligado) — o
     * cliente não recebe, a GC é avisada com o motivo certo e fica a linha
     * «tipo desligado». Com os DOIS desligados continua tudo calado (teste
     * acima, decisão do LF-1112).
     */
    public function test_with_only_the_client_type_off_the_gc_is_told_why(): void
    {
        Notification::fake();
        $this->setEnabled('funding_deed_scheduled_client', false);
        $proposal = $this->makeProposal();

        $warning = $this->move($proposal, 'Escrituras Agendada')->assertSuccessful()->json('warning');

        $this->assertIsString($warning);
        $this->assertStringContainsString('email ao cliente NÃO foi enviado', $warning);
        $this->assertStringContainsString('desligado em Admin → Definições de Email', $warning);
        Notification::assertNotSentTo(Notification::route('mail', self::CLIENT_EMAIL), FundingDeedScheduledClientNotification::class);
        Notification::assertSentTo($this->consultant, FundingDeedScheduledConsultantNotification::class);
        $row = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)
            ->get()
            ->firstWhere(fn ($r) => ($r->context['attempted_type_key'] ?? null) === 'funding_deed_scheduled_client');
        $this->assertNotNull($row, 'linha persistente em «Emails enviados»');
        $this->assertSame(ProposalEmailLog::REASON_TYPE_OFF, $row->context['reason']);
    }
}
