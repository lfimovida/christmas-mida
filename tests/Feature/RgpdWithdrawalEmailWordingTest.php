<?php

namespace Tests\Feature;

use App\Notifications\RgpdConsentExpiredNotification;
use App\Notifications\RgpdConsentRejectedNotification;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Notifications\AnonymousNotifiable;
use Tests\TestCase;

/**
 * LF-100469 — cada motivo dos emails de RGPD tem o seu texto. A retirada de
 * consentimento (`client_withdrew_post_acceptance`) caía no ramo final e dizia
 * ao cliente «não recebemos o teu consentimento nos 7 dias» e à equipa
 * «expirado».
 */
class RgpdWithdrawalEmailWordingTest extends TestCase
{
    use RefreshDatabase;

    private const REASONS = ['expired', 'client_explicit', 'late_addition_explicit', 'client_withdrew_post_acceptance'];

    private function render(string $class, string $reason, array $extra = []): array
    {
        $notification = new $class($extra + [
            'client_name' => 'Joana Teste', 'client_email' => 'joana@invalid.example', 'proposal_id' => 1,
            'proposal_number' => 'LFS.01.001', 'sent_at' => '2026-10-01 10:00', 'rejected_at' => '2026-10-02 10:00',
            'reason' => $reason === 'expired' ? null : $reason,
        ]);
        $mail = $notification->toMail(new AnonymousNotifiable());

        return [$mail->subject, strip_tags((string) $mail->render())];
    }

    public function test_the_withdrawal_tells_the_client_what_actually_happened(): void
    {
        [$expiredSubject, $expiredBody] = $this->render(RgpdConsentRejectedNotification::class, 'expired');
        $this->assertStringContainsString('7 dias', $expiredBody, 'âncora: o ramo do prazo continua a dizer 7 dias');
        $this->assertStringContainsString('não recebido', $expiredSubject);

        [$subject, $body] = $this->render(RgpdConsentRejectedNotification::class, 'client_withdrew_post_acceptance');

        $this->assertStringContainsString('retirado', $subject);
        $this->assertStringContainsString('retiraste o consentimento', $body);
        $this->assertStringNotContainsString('7 dias', $body);
        $this->assertStringNotContainsString('não recebido', $subject);
    }

    public function test_the_withdrawal_tells_the_staff_it_was_withdrawn_not_expired(): void
    {
        [$expiredSubject, $expiredBody] = $this->render(RgpdConsentExpiredNotification::class, 'expired');
        $this->assertStringContainsString('expirado', $expiredSubject, 'âncora: o ramo do prazo continua a dizer expirado');
        $this->assertStringContainsString('7 dias', $expiredBody);

        [$subject, $body] = $this->render(RgpdConsentExpiredNotification::class, 'client_withdrew_post_acceptance');

        $this->assertStringContainsString('retirou', $subject);
        $this->assertStringContainsString('Retirado', $body);
        $this->assertStringNotContainsString('xpirad', $subject . $body);
        $this->assertStringNotContainsString('7 dias', $body);
    }

    public function test_every_reason_has_its_own_subject_for_both_audiences(): void
    {
        foreach ([RgpdConsentRejectedNotification::class, RgpdConsentExpiredNotification::class] as $class) {
            $subjects = [];
            foreach (self::REASONS as $reason) {
                $subjects[$reason] = $this->render($class, $reason)[0];
            }
            $this->assertCount(count(self::REASONS), array_unique($subjects), $class . ': dois motivos partilham o assunto: ' . json_encode($subjects, JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_the_late_addition_refusal_does_not_say_the_process_was_closed_to_the_staff(): void
    {
        [, $body] = $this->render(RgpdConsentExpiredNotification::class, 'late_addition_explicit');

        $this->assertStringContainsString('não foi encerrado', $body);
        $this->assertStringNotContainsString('7 dias', $body);
    }

    public function test_the_previews_do_not_contradict_the_subject(): void
    {
        [, $expired] = $this->render(RgpdConsentExpiredNotification::class, 'expired');
        $this->assertStringContainsString('não foi obtido', $expired, 'âncora: o preheader do prazo mantém-se');

        [, $withdrawn] = $this->render(RgpdConsentExpiredNotification::class, 'client_withdrew_post_acceptance');
        $this->assertStringNotContainsString('não foi obtido', $withdrawn);
        $this->assertStringContainsString('retirou o consentimento RGPD; os dados foram removidos', $withdrawn);

        [, $late] = $this->render(RgpdConsentRejectedNotification::class, 'late_addition_explicit');
        $this->assertStringNotContainsString('A tua proposta de financiamento foi recusada.', $late);
        $this->assertStringContainsString('não serás incluído', $late);

        [, $client] = $this->render(RgpdConsentRejectedNotification::class, 'expired');
        $this->assertStringContainsString('A tua proposta de financiamento foi recusada.', $client, 'âncora: o preheader do prazo mantém-se');
    }

    public function test_a_client_whose_simulations_went_to_banks_is_told_banks_may_keep_a_copy(): void
    {
        [, $without] = $this->render(RgpdConsentRejectedNotification::class, 'client_withdrew_post_acceptance', ['had_bank_simulations' => false]);
        [, $with] = $this->render(RgpdConsentRejectedNotification::class, 'client_withdrew_post_acceptance', ['had_bank_simulations' => true]);

        $this->assertStringContainsString('removidos da nossa plataforma', $without);
        $this->assertStringNotContainsString('podem ter guardado uma cópia', $without);
        $this->assertStringContainsString('podem ter guardado uma cópia', $with);
    }

    public function test_the_badges_follow_the_reason(): void
    {
        [, $withdrawn] = $this->render(RgpdConsentRejectedNotification::class, 'client_withdrew_post_acceptance');
        [, $late] = $this->render(RgpdConsentRejectedNotification::class, 'late_addition_explicit');
        [, $default] = $this->render(RgpdConsentRejectedNotification::class, 'expired');

        $this->assertStringContainsString('Encerrada', $withdrawn);
        $this->assertStringContainsString('Recusada', $default, 'âncora: o selo do prazo mantém-se');
        $this->assertStringNotContainsString('Recusada', $late);
        $this->assertStringContainsString('Recusado', $late);
        $this->assertStringContainsString('Consentimento', $late);
    }

    public function test_the_staff_is_told_when_banks_may_hold_a_copy(): void
    {
        [, $without] = $this->render(RgpdConsentExpiredNotification::class, 'client_withdrew_post_acceptance', ['had_bank_simulations' => false]);
        [, $with] = $this->render(RgpdConsentExpiredNotification::class, 'client_withdrew_post_acceptance', ['had_bank_simulations' => true]);

        $this->assertStringContainsString('Não há nada a recuperar', $without);
        $this->assertStringNotContainsString('bancos sobre este cliente', $without);
        $this->assertStringContainsString('bancos sobre este cliente', $with);
    }

    /**
     * LF-100375 — o aviso à equipa depois da purga trazia o nome e o email do
     * titular para `notifications` e para o log de emails: os dados apagados
     * reapareciam na caixa de notificações. Só o número do processo e ids.
     */
    public function test_the_staff_notice_after_a_purge_leaves_no_name_or_email_anywhere(): void
    {
        $consent = $this->consentedProcess('Confidencial Zyx', 'confidencial.zyx@teste.pt');
        $logged = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Log\Events\MessageLogged::class, function ($e) use (&$logged) {
            $logged[] = $e->message . json_encode($e->context);
        });

        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_OK,
            RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'))
        );

        $needles = ['Confidencial', 'Zyx', 'confidencial.zyx'];
        $notifications = DB::table('notifications')->get();
        $this->assertNotEmpty(
            $notifications->filter(fn ($n) => str_contains((string) $n->data, 'rgpd_consent_expired')),
            'âncora: o aviso à equipa foi criado'
        );
        $haystacks = [
            'notifications' => $notifications->pluck('data')->implode('|'),
            'proposal_email_logs' => json_encode(DB::table('proposal_email_logs')->get()),
            'log' => implode('|', $logged),
        ];
        foreach ($haystacks as $where => $text) {
            foreach ($needles as $needle) {
                $this->assertStringNotContainsStringIgnoringCase($needle, $text, "«{$needle}» ficou em {$where}");
            }
        }
        $this->assertStringContainsString('9002', $haystacks['notifications'], 'o aviso refere o número do processo');
    }

    /** Um processo de um titular com consentimento assinado, pronto a ser retirado. */
    private function consentedProcess(string $name = 'Joana Martins', string $email = 'joana@teste.pt'): ProposalRgpdConsent
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $this->seed(\Database\Seeders\EmailNotificationTypesSeeder::class);
        \App\Models\User::factory()->create()->assignRole('CreditManager');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        foreach ([['funding-pending-validation', 'Pendente de Validação'], ['funding-rgpd-rejected', 'Recusado RGPD']] as [$slug, $name]) {
            (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 2])->save();
        }
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'stage' => 'Simulação banco', 'priority' => 'media', 'number' => '9002',
        ]);
        $details = FundingProposal::create(['proposal_id' => $proposal->id, 'financing_type' => 'Crédito Pessoal', 'requested_capital' => 100000]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => $name, 'email' => $email,
            'phone_number' => '912345678', 'first_holder' => true,
        ]);
        $holder->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id, 'client_name' => $name,
            'client_email' => $email, 'client_nif' => '245678913', 'token' => \Illuminate\Support\Str::random(48),
            'sent_at' => now()->subDays(3), 'signed_at' => now()->subDays(2),
        ])->save();

        return $consent;
    }

    private function withdrawAndCollect(ProposalRgpdConsent $consent): array
    {
        Notification::fake();
        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_OK,
            RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'))
        );

        $flags = [];
        foreach ([RgpdConsentRejectedNotification::class, RgpdConsentExpiredNotification::class] as $class) {
            $found = [];
            foreach (Notification::sentNotifications() as $byNotifiable) {
                foreach ($byNotifiable as $byId) {
                    foreach ($byId[$class] ?? [] as $record) {
                        $data = (new \ReflectionProperty($record['notification'], 'data'));
                        $data->setAccessible(true);
                        $found[] = $data->getValue($record['notification']);
                    }
                }
            }
            $flags[$class] = $found;
        }

        return $flags;
    }

    public function test_the_withdrawal_tells_both_emails_whether_banks_hold_the_documents(): void
    {
        $plain = $this->withdrawAndCollect($this->consentedProcess());
        $this->assertNotEmpty($plain[RgpdConsentRejectedNotification::class], 'âncora: o email do cliente sai');
        $this->assertNotEmpty($plain[RgpdConsentExpiredNotification::class], 'âncora: o email da equipa sai');
        foreach ($plain as $list) {
            $this->assertFalse($list[0]['had_bank_simulations']);
        }

        // O dossier foi enviado a um banco (o envio não cria mapa de simulações).
        $consent = $this->consentedProcess2();
        DB::table('proposal_email_logs')->insert([
            'proposal_id' => $consent->proposal_id, 'email_type_key' => 'documents_sent_to_bank', 'recipient_email' => 'gestor@bpi-teste.pt',
            'recipient_name' => 'BPI', 'subject' => 'x', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $sent = $this->withdrawAndCollect($consent);
        foreach ($sent as $list) {
            $this->assertTrue($list[0]['had_bank_simulations']);
        }
    }

    private function consentedProcess2(): ProposalRgpdConsent
    {
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'stage' => 'Simulação banco', 'priority' => 'media', 'number' => '9003',
        ]);
        $details = FundingProposal::create(['proposal_id' => $proposal->id, 'financing_type' => 'Crédito Pessoal', 'requested_capital' => 100000]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Rui Martins', 'email' => 'rui@teste.pt',
            'phone_number' => '912345679', 'first_holder' => true,
        ]);
        $holder->save();
        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id, 'client_name' => 'Rui Martins',
            'client_email' => 'rui@teste.pt', 'client_nif' => '245678913', 'token' => \Illuminate\Support\Str::random(48),
            'sent_at' => now()->subDays(3), 'signed_at' => now()->subDays(2),
        ])->save();

        return $consent;
    }
}
