<?php

namespace Tests\Feature\Mida;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\RealEstateProcess;
use App\Models\RealEstatePropertyDocsRequest;
use App\Models\User;
use App\Notifications\RealEstatePropertyDocumentsRequestNotification;
use App\Services\Mida\MidaToolRegistry;
use App\Services\RealEstateStageAutoAdvance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1832 (LF-1825, imobiliário) — request_real_estate_property_documents:
 * «Reenviar pedido de documentos» do processo de Imobiliário, com o âmbito da
 * página (visibleTo), a regra da própria ação (canEdit 'property_documents'),
 * a etapa, o email do proprietário e uma lista não vazia, tudo antes da
 * pré-visualização; e um envio que não saiu nunca é dado como enviado.
 */
class MidaRealEstatePropertyDocsToolTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private const TOOL = 'request_real_estate_property_documents';

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Notification::fake();
        $this->consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        $this->process = $this->makeProcess($this->consultant, ['stage' => 'Angariação do Imóvel']);
        $this->signRgpd($this->process);
        $this->registerContract($this->process);
        // Enters the documents stage the way production does (and emails the first request).
        RealEstateStageAutoAdvance::evaluate($this->process->fresh());
        $this->process = $this->process->fresh();
        $this->assertSame(RealEstatePropertyDocsRequest::STAGE, $this->process->stage);
    }

    /** @return array{0: bool, 1: array} */
    private function tool(User $user, array $args): array
    {
        $this->actingAs($user);
        $result = app(MidaToolRegistry::class)->execute(self::TOOL, $args, $user);

        return [$result['ok'], json_decode($result['content'], true) ?? []];
    }

    private function offered(User $user): bool
    {
        $names = array_map(fn ($d) => $d['function']['name'] ?? $d['name'] ?? null, app(MidaToolRegistry::class)->definitionsForUser($user));

        return in_array(self::TOOL, $names, true);
    }

    private function args(bool $dry): array
    {
        return ['process' => (string) ($this->process->number ?? $this->process->id), 'dry_run' => $dry];
    }

    public function test_offered_only_to_whoever_opens_the_real_estate_processes(): void
    {
        $this->assertTrue($this->offered($this->consultant));
        $this->assertTrue($this->offered($this->userWithRole('RealEstateManager')));
        $this->assertFalse($this->offered($this->userWithRole('CreditManager')), 'CreditManager does not open /imobiliario/processos');
        $this->assertTrue(app(MidaToolRegistry::class)->isWriteTool(self::TOOL));
    }

    public function test_dry_run_previews_recipient_and_documents_and_sends_nothing(): void
    {
        Notification::fake(); // forget the stage-entry email

        [$ok, $data] = $this->tool($this->consultant, $this->args(true));

        $this->assertTrue($ok, json_encode($data));
        $this->assertTrue($data['dry_run']);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('maria.proprietaria@example.test', $json);
        $this->assertStringContainsString('REENVIAR', $json, 'the stage entry already sent the first request');
        $this->assertStringContainsString('Caderneta Predial', $json);
        Notification::assertNothingSent();
    }

    public function test_confirmed_write_resends_the_same_link_like_the_screen(): void
    {
        $token = RealEstatePropertyDocsRequest::activeFor($this->process)->token;
        Notification::fake();

        [$ok, $data] = $this->tool($this->consultant, $this->args(false));

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame('Pedido de documentos enviado ao proprietário.', $data['message'] ?? null);
        Notification::assertSentOnDemandTimes(RealEstatePropertyDocumentsRequestNotification::class, 1);
        Notification::assertSentOnDemand(RealEstatePropertyDocumentsRequestNotification::class,
            fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'maria.proprietaria@example.test'
                && in_array('Caderneta Predial', $n->logData()['documents'], true));
        $this->assertSame(1, RealEstatePropertyDocsRequest::count());
        $this->assertSame($token, RealEstatePropertyDocsRequest::activeFor($this->process)->token);
    }

    public function test_by_id_works_too(): void
    {
        Notification::fake();
        [$ok, $data] = $this->tool($this->consultant, ['process' => (string) $this->process->id, 'dry_run' => false]);

        $this->assertTrue($ok, json_encode($data));
        Notification::assertSentOnDemandTimes(RealEstatePropertyDocumentsRequestNotification::class, 1);
    }

    public function test_an_email_switched_off_in_email_settings_is_reported_as_not_sent(): void
    {
        $type = EmailNotificationType::where('key', 'real_estate_property_documents_request')->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => false]);
        Notification::fake();

        [$ok, $data] = $this->tool($this->consultant, $this->args(false));

        $this->assertFalse($ok);
        $this->assertSame('O pedido não saiu. Confirme o email do proprietário e tente de novo.', $data['error'] ?? null);
        Notification::assertNothingSent();
        $this->assertNull(RealEstatePropertyDocsRequest::activeFor($this->process)->sent_at);
    }

    public function test_a_process_the_person_does_not_see_is_not_found_and_not_named(): void
    {
        $other = $this->userWithRole('Consultant');
        Notification::fake();

        foreach ([$this->process->number, (string) $this->process->id] as $ref) {
            foreach ([true, false] as $dry) {
                [$ok, $data] = $this->tool($other, ['process' => (string) $ref, 'dry_run' => $dry]);
                $this->assertFalse($ok);
                $this->assertSame('Processo de Imobiliário não encontrado ou sem acesso.', $data['error'] ?? null);
            }
        }
        Notification::assertNothingSent();
    }

    public function test_a_role_that_sees_but_may_not_request_is_refused_like_the_screen(): void
    {
        // The Financial Director sees every process (SEE_ALL_ROLES) but canEdit refuses her.
        $director = $this->userWithRole('FinancialDirector');
        Notification::fake();
        foreach ([true, false] as $dry) {
            [$ok, $data] = $this->tool($director, $this->args($dry));
            $this->assertFalse($ok);
            $this->assertSame('Não tem permissão para pedir os documentos do imóvel neste processo de Imobiliário.', $data['error'] ?? null);
        }
        $this->actingAs($director)->post(route('real-estate.process.request-property-documents', ['id' => $this->process->id]))->assertForbidden();
        Notification::assertNothingSent();
    }

    public function test_outside_the_documents_stage_the_screens_sentence_refuses_before_the_preview(): void
    {
        $early = $this->makeProcess($this->consultant); // «Novo»

        [$ok, $data] = $this->tool($this->consultant, ['process' => (string) $early->id, 'dry_run' => true]);

        $this->assertFalse($ok);
        $this->assertSame('Os documentos só se pedem ao proprietário na etapa «' . RealEstatePropertyDocsRequest::STAGE . '».', $data['error'] ?? null);
    }

    public function test_without_a_valid_owner_email_it_refuses_before_the_preview(): void
    {
        $this->process->forceFill(['owner_email' => 'nao-e-email'])->save();
        Notification::fake();

        [$ok, $data] = $this->tool($this->consultant, $this->args(true));

        $this->assertFalse($ok);
        $this->assertSame('Indica um email válido do proprietário antes de pedir os documentos do imóvel.', $data['error'] ?? null);
        Notification::assertNothingSent();
    }

    public function test_when_the_owner_owes_nothing_no_empty_list_is_emailed(): void
    {
        // Every row the owner owes is already in and approved (filed by the team).
        foreach ($this->process->propertyDocumentsOwedByOwner() as $row) {
            \App\Models\Document::create([
                'name' => 'doc-'.$row['id'].'.pdf', 'path' => 'x/doc-'.$this->process->id.'-'.$row['id'].'.pdf', 'size' => 1, 'url' => null,
                'is_public' => false, 'real_estate_process_id' => $this->process->id,
                'property_required_document_id' => $row['id'], 'created_by' => $this->consultant->id,
            ])->forceFill(['review_status' => 'approved', 'reviewed_at' => now()])->save();
        }
        $this->assertSame([], $this->process->fresh()->propertyDocumentsOwedByOwner());
        Notification::fake();

        [$ok, $data] = $this->tool($this->consultant, $this->args(true));

        $this->assertFalse($ok);
        $this->assertStringContainsString('não tem documentos do imóvel em falta', $data['error'] ?? '');
        Notification::assertNothingSent();
    }
}
