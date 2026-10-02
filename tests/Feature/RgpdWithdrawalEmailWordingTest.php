<?php

namespace Tests\Feature;

use App\Notifications\RgpdConsentExpiredNotification;
use App\Notifications\RgpdConsentRejectedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
