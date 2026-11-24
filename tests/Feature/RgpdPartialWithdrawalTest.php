<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Funding;
use App\Models\FundingProposal;
use App\Models\MarketingConsent;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Notifications\RgpdConsentExpiredNotification;
use App\Notifications\RgpdWithdrawalBankNoticeNotification;
use App\Services\Mida\MidaFragmentStore;
use App\Services\EmailNotificationService;
use App\Services\RgpdConsentWithdrawalService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-252 — a retirada do consentimento num crédito ESCRITURADO (decisão do
 * André, 26/10): os dados ficam por obrigação legal, mas o marketing, o
 * WhatsApp e a Mida param e o pedido fica registado. E, na retirada completa,
 * o aviso aos bancos que receberam o dossier, só com o tipo ligado.
 */
class RgpdPartialWithdrawalTest extends TestCase
{
    use RefreshDatabase;

    private const NIF = '245678913';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        Role::findOrCreate('CreditManager', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(EmailNotificationTypesSeeder::class);
        $this->confirmRgpdWithdrawalWithNif();
        Notification::fake();
    }

    // -- retirada parcial ---------------------------------------------------

    public function test_a_funded_process_withdrawal_stops_marketing_whatsapp_and_mida_and_keeps_the_data(): void
    {
        [$proposal, $consent, $holder] = $this->makeProcess(funded: true);
        $marketing = MarketingConsent::create([
            'email' => 'joana@teste.pt', 'source' => MarketingConsent::SOURCE_CREDIT_PROCESS,
            'consented' => true, 'consented_at' => now()->subDay(), 'confirmed_at' => now()->subDay(),
            'consent_text' => MarketingConsent::CONSENT_TEXT,
        ]);
        $other = MarketingConsent::create([
            'email' => 'outra@teste.pt', 'source' => MarketingConsent::SOURCE_CONTACT,
            'consented' => true, 'consented_at' => now()->subDay(), 'confirmed_at' => now()->subDay(),
            'consent_text' => MarketingConsent::CONSENT_TEXT,
        ]);

        $this->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF])
            ->assertRedirect(route('public.rgpd.show', $consent->token));

        // Nada apagado, nada mudado de etapa.
        $consent->refresh();
        $this->assertNull($consent->rejected_at);
        $this->assertSame(self::NIF, $consent->client_nif);
        $this->assertSame('Joana Martins', $consent->client_name);
        $this->assertSame('Escriturado', $proposal->fresh()->stage);
        $this->assertFalse(RgpdConsentWithdrawalService::hasPendingErasure($proposal->id));

        // O que dependia só do consentimento parou.
        $this->assertNotNull($marketing->fresh()->withdrawn_at);
        $this->assertNull($other->fresh()->withdrawn_at, 'só o marketing do titular que retirou');
        $this->assertFalse((bool) $holder->fresh()->whatsapp_opt_in);
        $this->assertNull($holder->fresh()->whatsapp_opt_in_at, 'sem prova de uma autorização que já não existe');
        $this->assertSame([$proposal->id], RgpdConsentWithdrawalService::partiallyWithdrawnProposalIds());
        $this->assertSame([$proposal->id], app(MidaFragmentStore::class)->withdrawnProcessIds([$proposal->id]));

        // O registo: sem dados da pessoa.
        $row = DB::table('rgpd_withdrawal_requests')->sole();
        $this->assertSame(RgpdConsentWithdrawalService::PARTIAL_KIND_CREDIT, $row->kind);
        $this->assertSame($consent->id, (int) $row->consent_id);
        $this->assertSame(['marketing', 'whatsapp', 'mida'], json_decode($row->stopped, true));
        $this->assertSame(1, ProposalStatusHistory::where('proposal_id', $proposal->id)->where('description', 'like', '%retirou o consentimento%')->count());

        Notification::assertSentTimes(RgpdConsentExpiredNotification::class, 1);

        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->component('Public/RgpdConsent')
            ->where('state', 'withdrawal_partial')
            ->where('partialWithdrawnAt', fn ($v) => $v !== null));
    }

    public function test_the_partial_withdrawal_is_idempotent(): void
    {
        [$proposal, $consent] = $this->makeProcess(funded: true);

        $this->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF]);
        $this->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF])
            ->assertRedirect(route('public.rgpd.show', $consent->token));

        $this->assertSame(1, DB::table('rgpd_withdrawal_requests')->count());
        $this->assertSame(1, ProposalStatusHistory::where('proposal_id', $proposal->id)->where('description', 'like', '%retirou o consentimento%')->count());
        Notification::assertSentTimes(RgpdConsentExpiredNotification::class, 1);
    }

    public function test_a_wrong_nif_on_a_funded_process_records_nothing(): void
    {
        [$proposal, $consent, $holder] = $this->makeProcess(funded: true);

        $this->from('/x')->post(route('public.rgpd.reject', $consent->token), ['nif' => '999999999'])
            ->assertSessionHasErrors(['nif' => 'NIF não confere com o titular deste consentimento.']);

        $this->assertSame(0, DB::table('rgpd_withdrawal_requests')->count());
        $this->assertTrue((bool) $holder->fresh()->whatsapp_opt_in);
        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page->where('state', 'withdrawal_blocked'));
    }

    public function test_staff_cannot_switch_whatsapp_back_on_after_a_partial_withdrawal(): void
    {
        [, $consent, $holder] = $this->makeProcess(funded: true);
        $this->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF]);

        $holder = $holder->fresh();
        $holder->recordWhatsAppOptIn(true, AccountHolder::WHATSAPP_SOURCE_STAFF, AccountHolder::WHATSAPP_CONSENT_TEXT_STAFF, 1);
        $this->assertFalse((bool) $holder->whatsapp_opt_in);

        // Um titular SEM retirada continua a poder ser marcado pela equipa.
        [, , $otherHolder] = $this->makeProcess(funded: true, number: '9302', email: 'rui@teste.pt');
        $otherHolder->forceFill(['whatsapp_opt_in' => false])->save();
        $otherHolder->recordWhatsAppOptIn(true, AccountHolder::WHATSAPP_SOURCE_STAFF, AccountHolder::WHATSAPP_CONSENT_TEXT_STAFF, 1);
        $this->assertTrue((bool) $otherHolder->whatsapp_opt_in);
    }

    public function test_an_unfunded_process_still_gets_the_full_withdrawal(): void
    {
        [$proposal, $consent] = $this->makeProcess(funded: false);

        $this->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF]);

        $this->assertNotNull($consent->fresh()->rejected_at);
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
        $this->assertSame(0, DB::table('rgpd_withdrawal_requests')->count());
    }

    // -- aviso aos bancos -----------------------------------------------------

    public function test_the_bank_notice_is_on_by_default(): void
    {
        // LF-1598: ligado de origem (seeder / migração).
        $this->assertTrue((bool) EmailNotificationType::where('key', 'rgpd_withdrawal_bank_notice')->sole()->setting->is_enabled);
    }

    public function test_with_the_bank_notice_switched_off_nothing_is_sent_and_the_client_is_told_to_ask(): void
    {
        EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', 'rgpd_withdrawal_bank_notice'))
            ->update(['is_enabled' => false]);

        [, $consent] = $this->makeProcess(funded: false, sentToBank: true);
        $this->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF]);

        Notification::assertSentOnDemandTimes(RgpdWithdrawalBankNoticeNotification::class, 0);
    }

    public function test_with_the_type_on_each_bank_that_got_the_dossier_is_told_once(): void
    {
        $this->enableBankNotice();
        [$proposal, $consent] = $this->makeProcess(funded: false, sentToBank: true);

        $this->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF]);

        $sent = [];
        Notification::assertSentOnDemand(RgpdWithdrawalBankNoticeNotification::class, function ($n, $channels, $notifiable) use (&$sent) {
            $sent[] = $notifiable->routes['mail'];
            $data = (fn () => $this->data)->call($n);
            $this->assertSame('Joana Martins', $data['client_name'], 'o banco identifica o cliente pelo nome que recebeu');
            $this->assertSame(self::NIF, $data['client_nif']);

            return true;
        });
        sort($sent);
        $this->assertSame(['gestor@banco-a.pt', 'gestor@banco-b.pt'], $sent, 'um email por banco; o envio falhado não conta');

        // No histórico do processo, sem o nome do titular.
        $logs = DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)->where('email_type_key', 'rgpd_withdrawal_bank_notice')->get();
        $this->assertCount(2, $logs);
        foreach ($logs as $log) {
            $this->assertStringNotContainsString('Joana', (string) $log->subject.(string) $log->context);
        }
    }

    public function test_a_funded_partial_withdrawal_never_writes_to_the_banks(): void
    {
        $this->enableBankNotice();
        [, $consent] = $this->makeProcess(funded: true, sentToBank: true);

        $this->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF]);

        Notification::assertSentOnDemandTimes(RgpdWithdrawalBankNoticeNotification::class, 0);
    }

    // -- link de retirada nos emails do crédito ------------------------------

    public function test_a_credit_client_email_without_the_link_gets_the_titulars_own_link(): void
    {
        [$proposal, $consent] = $this->makeProcess(funded: false);
        $url = route('public.rgpd.show', ['token' => $consent->token]);

        EmailNotificationService::send('funding_deeded_client', ['client_name' => 'Joana Martins', 'proposal_number' => $proposal->number], $proposal, 'joana@teste.pt');

        Notification::assertSentOnDemand(\App\Notifications\FundingDeededClientNotification::class, function ($n, $channels, $to) use ($url) {
            return $to->routes['mail'] === 'joana@teste.pt' && ($n->logData()['rgpd_withdraw_url'] ?? null) === $url;
        });

        $html = (string) (new \App\Notifications\FundingDeededClientNotification(['client_name' => 'Joana', 'rgpd_withdraw_url' => $url], $proposal))
            ->toMail(new \Illuminate\Notifications\AnonymousNotifiable)->render();
        $this->assertStringContainsString($url, $html);
    }

    /** #819 review (HIGH): the co-holder used to get the 1st titular's page. */
    public function test_each_titular_gets_his_own_link_and_never_the_other_ones(): void
    {
        [$proposal, $first] = $this->makeProcess(funded: false);
        $second = $this->addHolder($proposal, 'rui@teste.pt', '245678914');

        foreach (['joana@teste.pt', 'rui@teste.pt', 'estranho@teste.pt'] as $to) {
            EmailNotificationService::send('funding_cancelled_client', ['client_name' => 'X', 'new_stage' => 'Cancelado'], $proposal, $to);
        }

        $links = [];
        Notification::assertSentOnDemand(\App\Notifications\FundingCancelledClientNotification::class, function ($n, $channels, $to) use (&$links) {
            $links[$to->routes['mail']] = $n->logData()['rgpd_withdraw_url'] ?? null;

            return true;
        });
        $this->assertSame(route('public.rgpd.show', ['token' => $first->token]), $links['joana@teste.pt']);
        $this->assertSame(route('public.rgpd.show', ['token' => $second->token]), $links['rui@teste.pt'], 'o co-titular recebe o SEU link');
        $this->assertArrayHasKey('estranho@teste.pt', $links);
        $this->assertNull($links['estranho@teste.pt'], 'um endereço que não é de nenhum titular não leva link');
    }

    public function test_an_address_shared_by_two_titulares_gets_no_link(): void
    {
        [$proposal, $first] = $this->makeProcess(funded: false);
        $second = $this->addHolder($proposal, 'joana@teste.pt', '245678914');

        EmailNotificationService::send('funding_cancelled_client', ['client_name' => 'X', 'new_stage' => 'Cancelado'], $proposal, 'Joana@Teste.pt');

        Notification::assertSentOnDemand(\App\Notifications\FundingCancelledClientNotification::class, fn ($n) => ($n->logData()['rgpd_withdraw_url'] ?? null) === null);
        // The GC free email and the client report resolve per holder: same rule.
        $this->assertNull(ProposalRgpdConsent::withdrawUrlForHolder($proposal, $first->account_holder_id));
        $this->assertNull(ProposalRgpdConsent::withdrawUrlForHolder($proposal, $second->account_holder_id));
    }

    /** #819 re-review LOW 1: a holder with no consent row still shares the mailbox. */
    public function test_an_address_shared_with_a_holder_who_has_no_consent_gets_no_link(): void
    {
        [$proposal, $first] = $this->makeProcess(funded: false);
        (new AccountHolder())->forceFill([
            'funding_proposal_id' => FundingProposal::where('proposal_id', $proposal->id)->value('id'),
            'name' => 'Rui Martins', 'email' => 'JOANA@teste.pt', 'phone_number' => '913 000 000', 'first_holder' => false,
        ])->save();

        EmailNotificationService::send('funding_cancelled_client', ['client_name' => 'X', 'new_stage' => 'Cancelado'], $proposal, 'joana@teste.pt');

        Notification::assertSentOnDemand(\App\Notifications\FundingCancelledClientNotification::class, fn ($n) => ($n->logData()['rgpd_withdraw_url'] ?? null) === null);
        $this->assertNull(ProposalRgpdConsent::withdrawUrlForHolder($proposal, $first->account_holder_id));
        $this->assertNull(ProposalRgpdConsent::withdrawUrlForProposal($proposal));
    }

    /** #819 re-review LOW 2: no flagged 1st titular must not fall back to the 2nd's page. */
    public function test_the_first_holder_link_fails_closed_without_a_flagged_first_holder(): void
    {
        [$proposal, $first] = $this->makeProcess(funded: false);
        AccountHolder::whereKey($first->account_holder_id)->update(['first_holder' => false]);

        // Only one titular: still his link.
        $this->assertSame(route('public.rgpd.show', ['token' => $first->token]), ProposalRgpdConsent::withdrawUrlForProposal($proposal));

        // Two titulares, none flagged, the 2nd's consent is the latest: no link.
        $this->addHolder($proposal, 'rui@teste.pt', '245678914');
        $this->assertNull(ProposalRgpdConsent::withdrawUrlForProposal($proposal));

        // Flagged again: the 1st titular's own link, never the 2nd's.
        AccountHolder::whereKey($first->account_holder_id)->update(['first_holder' => true]);
        $this->assertSame(route('public.rgpd.show', ['token' => $first->token]), ProposalRgpdConsent::withdrawUrlForProposal($proposal));
    }

    public function test_the_gc_free_email_and_the_report_carry_the_link_only_in_the_clients_copy(): void
    {
        $url = 'https://lf.test/publico/rgpd/abc';
        $client = new \App\Mail\ProcessClientEmailMail('Assunto', 'Corpo', 'LFS.11.001', [['email' => 'joana@teste.pt', 'name' => 'Joana']], rgpdWithdrawUrl: $url);
        $copy = new \App\Mail\ProcessClientEmailMail('Assunto', 'Corpo', 'LFS.11.001', [['email' => 'gc@lf.pt', 'name' => 'GC']], copyFor: 'Joana', rgpdWithdrawUrl: $url);
        $this->assertStringContainsString('retirar o seu consentimento RGPD', $client->render());
        $this->assertStringContainsString($url, $client->render());
        $this->assertStringNotContainsString($url, $copy->render());

        $report = new \App\Mail\ClientReportMail('Corpo', 'LFS.11.001', 'Joana', [], 'Joana', 'client', rgpdWithdrawUrl: $url);
        $internal = new \App\Mail\ClientReportMail('Corpo', 'LFS.11.001', 'Joana', [], 'GC', 'internal', rgpdWithdrawUrl: $url);
        $this->assertStringContainsString($url, $report->render());
        $this->assertStringNotContainsString($url, $internal->render());
    }

    // -- fixtures -------------------------------------------------------------

    /** A signed 2nd titular on the same process. */
    private function addHolder(Proposal $proposal, string $email, string $nif): ProposalRgpdConsent
    {
        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => FundingProposal::where('proposal_id', $proposal->id)->value('id'),
            'name' => 'Rui Martins',
            'email' => $email,
            'phone_number' => '913 000 000',
            'first_holder' => false,
        ])->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_name' => 'Rui Martins',
            'client_email' => $email,
            'client_nif' => $nif,
            'token' => bin2hex(random_bytes(32)),
            'sent_at' => now()->subDays(3),
            'signed_at' => now()->subDays(2),
        ])->save();

        return $consent->fresh();
    }

    private function enableBankNotice(): void
    {
        EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', 'rgpd_withdrawal_bank_notice'))
            ->update(['is_enabled' => true]);
    }

    /** @return array{0: Proposal, 1: ProposalRgpdConsent, 2: AccountHolder} */
    private function makeProcess(bool $funded, string $number = '9301', string $email = 'joana@teste.pt', bool $sentToBank = false): array
    {
        foreach ([['funding-pending-validation', 'Pendente de Validação'], ['funding-rgpd-rejected', 'Recusado RGPD']] as [$slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 2])->save();
            }
        }
        $creator = User::factory()->create();
        $creator->assignRole('CreditManager');
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'creator_id' => $creator->id,
            'stage' => $funded ? 'Escriturado' : 'Simulação banco',
            'priority' => 'media',
            'number' => $number,
        ]);
        $details = FundingProposal::create(['proposal_id' => $proposal->id, 'financing_type' => 'Crédito Pessoal', 'requested_capital' => 100000]);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'Joana Martins',
            'email' => $email,
            'phone_number' => '912 345 678',
            'whatsapp_opt_in' => true,
            'whatsapp_opt_in_at' => now()->subDay(),
            'whatsapp_opt_in_source' => AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE,
            'whatsapp_opt_in_text' => AccountHolder::WHATSAPP_CONSENT_TEXT,
            'first_holder' => true,
        ])->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'consultant_id' => $creator->id,
            'client_name' => 'Joana Martins',
            'client_email' => $email,
            'client_nif' => self::NIF,
            'token' => bin2hex(random_bytes(32)),
            'sent_at' => now()->subDays(3),
            'signed_at' => now()->subDays(2),
        ])->save();

        if ($funded) {
            Funding::create(['number' => 'F-'.$number, 'deed_date' => now()->subDay()->toDateString(), 'deed_amount' => 100000, 'proposal_id' => $proposal->id]);
        }
        if ($sentToBank) {
            foreach ([['gestor@banco-a.pt', 'Banco A', []], ['gestor@banco-b.pt', 'Banco B', []], ['falhou@banco-c.pt', 'Banco C', ['failed' => true]], ['gestor@banco-a.pt', 'Banco A', []]] as [$to, $bank, $ctx]) {
                DB::table('proposal_email_logs')->insert([
                    'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
                    'recipient_email' => $to, 'recipient_name' => $bank, 'subject' => 'Processo Joana Martins '.self::NIF,
                    'context' => json_encode(['bank_name' => $bank] + $ctx), 'sent_at' => now()->subDay(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        return [$proposal->fresh(), $consent->fresh(), $holder->fresh()];
    }
}
