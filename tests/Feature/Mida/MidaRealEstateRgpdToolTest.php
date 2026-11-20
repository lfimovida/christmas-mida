<?php

namespace Tests\Feature\Mida;

use App\Models\RealEstateProcess;
use App\Models\RealEstateRgpdConsent;
use App\Models\User;
use App\Notifications\RealEstateRgpdConsentRequestNotification;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1831 (LF-1825, imobiliário) — send_real_estate_rgpd: «Enviar RGPD» do
 * processo de Imobiliário, com o âmbito da página (visibleTo), a regra da
 * própria ação (sendRgpd → canEdit 'rgpd'), o email válido do proprietário,
 * e recusa onde o ecrã diria «enviado» sem enviar (já assinado; recusado num
 * processo fechado), tudo antes da pré-visualização.
 */
class MidaRealEstateRgpdToolTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Notification::fake();
        $this->consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        $this->process = $this->makeProcess($this->consultant);
    }

    /** @return array{0: bool, 1: array} */
    private function tool(User $user, array $args): array
    {
        $this->actingAs($user);
        $result = app(MidaToolRegistry::class)->execute('send_real_estate_rgpd', $args, $user);

        return [$result['ok'], json_decode($result['content'], true) ?? []];
    }

    private function offered(User $user): bool
    {
        $names = array_map(fn ($d) => $d['function']['name'] ?? $d['name'] ?? null, app(MidaToolRegistry::class)->definitionsForUser($user));

        return in_array('send_real_estate_rgpd', $names, true);
    }

    private function args(bool $dry, ?RealEstateProcess $process = null): array
    {
        $process ??= $this->process;

        return ['process' => (string) ($process->number ?? $process->id), 'dry_run' => $dry];
    }

    public function test_offered_only_to_whoever_opens_the_real_estate_processes(): void
    {
        $this->assertTrue($this->offered($this->consultant));
        $this->assertTrue($this->offered($this->userWithRole('RealEstateManager')));
        $this->assertFalse($this->offered($this->userWithRole('CreditManager')), 'CreditManager does not open /imobiliario/processos');
        $this->assertTrue(app(MidaToolRegistry::class)->isWriteTool('send_real_estate_rgpd'));
    }

    public function test_dry_run_previews_the_recipient_and_sends_nothing(): void
    {
        [$ok, $data] = $this->tool($this->consultant, $this->args(true));

        $this->assertTrue($ok, json_encode($data));
        $this->assertTrue($data['dry_run']);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('maria.proprietaria@example.test', $json);
        $this->assertStringContainsString('ENVIAR por email', $json);
        $this->assertSame(0, RealEstateRgpdConsent::count());
        Notification::assertNothingSent();
    }

    public function test_confirmed_write_sends_the_request_like_the_screen(): void
    {
        [$ok, $data] = $this->tool($this->consultant, $this->args(false));

        $this->assertTrue($ok, json_encode($data));
        $consent = RealEstateRgpdConsent::sole();
        $this->assertNotNull($consent->sent_at);
        $this->assertTrue($consent->isPending());
        $this->assertSame($this->consultant->id, (int) $consent->consultant_id);
        $this->assertStringContainsString('Pedido RGPD enviado', $data['message'] ?? '');
        Notification::assertSentOnDemand(RealEstateRgpdConsentRequestNotification::class,
            fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'maria.proprietaria@example.test');
    }

    public function test_by_id_works_too(): void
    {
        [$ok, $data] = $this->tool($this->consultant, ['process' => (string) $this->process->id, 'dry_run' => false]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame(1, RealEstateRgpdConsent::count());
    }

    public function test_a_pending_request_is_previewed_as_a_resend_and_keeps_its_link(): void
    {
        $pending = $this->sendPendingRgpd($this->process);

        [$ok, $data] = $this->tool($this->consultant, $this->args(true));
        $this->assertTrue($ok, json_encode($data));
        $this->assertStringContainsString('REENVIAR', json_encode($data, JSON_UNESCAPED_UNICODE));

        [$ok, $data] = $this->tool($this->consultant, $this->args(false));
        $this->assertTrue($ok, json_encode($data));
        $this->assertSame(1, RealEstateRgpdConsent::count());
        $this->assertSame($pending->token, RealEstateRgpdConsent::sole()->token);
        $this->assertTrue(RealEstateRgpdConsent::sole()->sent_at->isToday());
    }

    public function test_a_process_the_person_does_not_see_is_not_found_and_not_named(): void
    {
        $other = $this->userWithRole('Consultant');

        foreach ([$this->process->number, (string) $this->process->id] as $ref) {
            foreach ([true, false] as $dry) {
                [$ok, $data] = $this->tool($other, ['process' => (string) $ref, 'dry_run' => $dry]);
                $this->assertFalse($ok);
                $this->assertSame('Processo de Imobiliário não encontrado ou sem acesso.', $data['error'] ?? null);
            }
        }
        $this->assertSame(0, RealEstateRgpdConsent::count());
        Notification::assertNothingSent();
    }

    public function test_a_role_that_sees_but_may_not_send_is_refused_like_the_screen(): void
    {
        // The Financial Director sees every process (SEE_ALL_ROLES) but canEdit refuses her.
        $director = $this->userWithRole('FinancialDirector');
        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($director, $this->args($dry));
            $this->assertFalse($ok);
            $this->assertSame('Não tem permissão para enviar o pedido RGPD neste processo de Imobiliário.', $data['error'] ?? null);
        }
        $this->actingAs($director)->post(route('real-estate.process.send-rgpd', ['id' => $this->process->id]))->assertForbidden();
        $this->assertSame(0, RealEstateRgpdConsent::count());
        Notification::assertNothingSent();
    }

    public function test_an_already_signed_rgpd_is_refused_instead_of_claiming_it_was_sent(): void
    {
        $this->signRgpd($this->process);

        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($this->consultant, $this->args($dry));
            $this->assertFalse($ok);
            $this->assertSame('O proprietário já assinou o RGPD deste processo; não há nada a enviar.', $data['error'] ?? null);
        }
        Notification::assertNothingSent();
    }

    public function test_a_rejection_on_a_closed_process_is_refused_even_for_whoever_may_close(): void
    {
        $this->process->rgpdConsents()->create([
            'consultant_id' => $this->consultant->id,
            'client_email' => $this->process->owner_email,
            'client_name' => $this->process->owner_name,
            'sent_at' => now()->subDays(2),
            'rejected_at' => now()->subDay(),
        ]);
        $this->process->forceFill(['stage' => 'Recusado'])->save();

        [$ok, $data] = $this->tool($this->userWithRole('RealEstateManager'), $this->args(false));

        $this->assertFalse($ok);
        $this->assertStringContainsString('recusou o RGPD e o processo está fechado', $data['error'] ?? '');
        Notification::assertNothingSent();
    }

    public function test_without_a_valid_owner_email_the_screens_sentence_refuses_before_the_preview(): void
    {
        $this->process->forceFill(['owner_email' => 'nao-e-email'])->save();

        [$ok, $data] = $this->tool($this->consultant, $this->args(true));

        $this->assertFalse($ok);
        $this->assertSame('Indica um email válido do proprietário antes de enviar o pedido RGPD.', $data['error'] ?? null);
        $this->assertSame(0, RealEstateRgpdConsent::count());
    }
}
