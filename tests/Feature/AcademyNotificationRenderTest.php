<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\AcademyAbsenceAdvancedNotification;
use App\Notifications\AcademyContractReadyNotification;
use App\Notifications\AcademyContractReceivedNotification;
use App\Notifications\AcademyContractRejectedNotification;
use App\Notifications\AcademyContractValidatedNotification;
use App\Notifications\AcademyDayDocumentIssuedNotification;
use App\Notifications\TestSubmittedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Package DD — the three new emails must actually render (blade + BaseNotification wiring). */
class AcademyNotificationRenderTest extends TestCase
{
    use RefreshDatabase;

    public static function cases(): array
    {
        return [
            'test_submitted' => [TestSubmittedNotification::class, [
                'trainee_name' => 'Ana', 'quiz_title' => 'Teste 1', 'module_name' => 'M1',
                'attempt_url' => 'http://localhost/x', 'date' => '23/08/2026',
            ]],
            'day_document' => [AcademyDayDocumentIssuedNotification::class, [
                'trainee_name' => 'Ana', 'trainee_user_id' => 1, 'document_name' => 'D.pdf',
                'module_name' => 'M1', 'document_url' => 'http://localhost/y', 'date' => '23/08/2026',
            ]],
            'absence_advanced' => [AcademyAbsenceAdvancedNotification::class, [
                'trainee_name' => 'Ana', 'trainee_user_id' => 1, 'module_name' => 'M1',
                'missed_title' => 'Aula A', 'next_title' => 'Aula B',
                'next_date' => '01/09/2026 09:00', 'schedule_url' => 'http://localhost/z',
            ]],
            // LF-100170 — Academia → Consultor
            'contract_ready' => [AcademyContractReadyNotification::class, [
                'trainee_name' => 'Ana', 'trainee_user_id' => 1, 'cargo' => 'Consultor',
                'contract_url' => 'http://localhost/c', 'date' => '02/09/2026',
            ]],
            'contract_received' => [AcademyContractReceivedNotification::class, [
                'trainee_name' => 'Ana', 'trainee_id' => 1, 'review_url' => 'http://localhost/r', 'date' => '02/09/2026',
            ]],
            'contract_validated' => [AcademyContractValidatedNotification::class, [
                'trainee_name' => 'Ana', 'trainee_user_id' => 1, 'target_role' => 'Consultant',
                'validated_by' => 'Diretor', 'login_url' => 'http://localhost/login', 'date' => '02/09/2026',
            ]],
            'contract_rejected' => [AcademyContractRejectedNotification::class, [
                'trainee_name' => 'Ana', 'trainee_user_id' => 1, 'reason' => 'Assinatura ilegível',
                'contract_url' => 'http://localhost/c', 'date' => '02/09/2026',
            ]],
        ];
    }

    /** @dataProvider cases */
    public function test_renders(string $class, array $data): void
    {
        $u = User::factory()->create();
        $n = new $class($data, null);
        $mail = $n->toMail($u);
        $html = (string) $mail->render();
        $this->assertNotEmpty($mail->subject);
        $this->assertGreaterThan(200, strlen($html));
    }
}
