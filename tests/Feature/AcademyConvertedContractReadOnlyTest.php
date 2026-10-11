<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyConsultantContract;
use App\Models\AcademyTrainee;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\User;
use App\Notifications\AcademyContractValidatedNotification;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1161 — quem é validado tem de conseguir ler que a cópia do BI/CC foi apagada.
 *
 * Validar a assinatura converte o formando a consultor, e a área do formando era
 * só do papel Trainee: o titular dos dados nunca via o aviso de eliminação. A
 * página do contrato fica aberta, em LEITURA, a quem já foi formando e foi
 * convertido — o seu contrato, o contrato assinado, o registo da eliminação — e
 * a mais ninguém. O email de validação confirma a eliminação.
 */
class AcademyConvertedContractReadOnlyTest extends TestCase
{
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Notification::fake();

        foreach (['AcademyDirector', 'Trainee', 'Consultant', 'CEO'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->seed(EmailNotificationTypesSeeder::class);

        $type = EmailNotificationType::where('key', 'academy_contract_validated')->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => true]);

        $this->director = User::factory()->create();
        $this->director->assignRole('AcademyDirector');
    }

    private function makeTrainee(): AcademyTrainee
    {
        $user = User::factory()->create();
        $user->assignRole('Trainee');

        $candidate = AcademyCandidate::create([
            'nome_completo' => $user->name,
            'email' => $user->email,
            'contacto' => '910000000',
            'cargo_pretendido' => 'Consultor',
            'status' => 'registered',
        ]);

        $class = AcademyClass::create(['nome' => 'Turma A', 'tipo' => 'consultor', 'status' => 'in_progress']);

        return AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $user->id,
            'class_id' => $class->id,
            'registration_date' => now()->toDateString(),
            'status' => 'in_training',
        ]);
    }

    private function makeSubmittedContract(AcademyTrainee $trainee): AcademyConsultantContract
    {
        $dir = "academy/contracts/{$trainee->id}";

        Storage::disk('private')->put("{$dir}/minuta.pdf", '%PDF-1.4 minuta');
        Storage::disk('private')->put("{$dir}/assinado.pdf", '%PDF-1.4 assinado');
        Storage::disk('private')->put("{$dir}/bi.png", 'png-do-bi');

        return AcademyConsultantContract::create([
            'trainee_id' => $trainee->id,
            'status' => 'submitted',
            'contract_path' => "{$dir}/minuta.pdf",
            'generated_at' => now(),
            'signed_contract_path' => "{$dir}/assinado.pdf",
            'signed_contract_mime' => 'application/pdf',
            'id_document_path' => "{$dir}/bi.png",
            'id_document_mime' => 'image/png',
            'submitted_at' => now(),
        ]);
    }

    /** Formando com entrega completa, validado pela Academia → passa a Consultant. */
    private function convertedViaValidation(string $agentCode = '6100'): AcademyTrainee
    {
        $trainee = $this->makeTrainee();
        $this->makeSubmittedContract($trainee);

        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['target_role' => 'Consultant', 'agent_code' => $agentCode])
            ->assertSessionDoesntHaveErrors();

        $user = $trainee->user->fresh();
        $this->assertTrue($user->hasRole('Consultant'));
        $this->assertFalse($user->hasRole('Trainee'));

        return $trainee->fresh();
    }

    public function test_the_converted_consultant_reads_his_contract_and_the_deletion_record(): void
    {
        $trainee = $this->convertedViaValidation();

        $props = $this->actingAs($trainee->user->fresh())
            ->get(route('academy.trainee.contract'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Academy/Trainee/Contract'))
            ->viewData('page')['props'];

        $this->assertTrue($props['readOnly']);
        $this->assertSame(AcademyConsultantContract::where('trainee_id', $trainee->id)->value('id'), $props['contract']['id']);
        $this->assertSame('validated', $props['contract']['status']);
        $this->assertNotNull($props['contract']['id_document_purged_at']);
        $this->assertSame(AcademyConsultantContract::PURGE_VALIDATED, $props['contract']['id_document_purge_reason']);
        $this->assertFalse($props['contract']['has_id_document']);
        $this->assertTrue($props['contract']['has_signed_contract']);
        $this->assertSame($this->director->name, $props['contract']['validator']['name']);
        $this->assertStringNotContainsString('academy/contracts', json_encode($props));
    }

    public function test_the_converted_consultant_opens_only_the_signed_contract_and_cannot_deliver(): void
    {
        $trainee = $this->convertedViaValidation();
        $user = $trainee->user->fresh();
        $contract = AcademyConsultantContract::where('trainee_id', $trainee->id)->firstOrFail();

        $this->actingAs($user)
            ->get(route('academy.trainee.contract.file', 'assinado'))
            ->assertOk();

        // A minuta já não tem uso e a cópia do BI/CC foi eliminada: nada para abrir.
        $this->actingAs($user)
            ->get(route('academy.trainee.contract.file', 'minuta'))
            ->assertNotFound();
        $this->actingAs($user)
            ->get(route('academy.trainee.contract.file', 'identificacao'))
            ->assertNotFound();

        // Entregar continua a ser só do formando (middleware de papel na rota).
        $this->actingAs($user)
            ->post(route('academy.trainee.contract.submit'))
            ->assertRedirect(route('homepage'));

        $this->assertSame($contract->signed_contract_path, $contract->fresh()->signed_contract_path);
        $this->assertSame('validated', $contract->fresh()->status);
    }

    public function test_another_consultant_never_sees_someone_elses_contract(): void
    {
        $this->convertedViaValidation('6101');

        // Consultor que nunca foi formando: o mesmo de antes — volta à homepage.
        $outsider = User::factory()->create();
        $outsider->assignRole('Consultant');

        $this->actingAs($outsider)
            ->get(route('academy.trainee.contract'))
            ->assertRedirect(route('homepage'));
        foreach (['assinado', 'minuta', 'identificacao'] as $kind) {
            $this->actingAs($outsider)
                ->get(route('academy.trainee.contract.file', $kind))
                ->assertRedirect(route('homepage'));
        }

        // Outro convertido vê o SEU contrato, não o do primeiro.
        $other = $this->convertedViaValidation('6102');
        $props = $this->actingAs($other->user->fresh())
            ->get(route('academy.trainee.contract'))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertSame(
            AcademyConsultantContract::where('trainee_id', $other->id)->value('id'),
            $props['contract']['id']
        );
    }

    public function test_a_management_role_gains_no_access_to_the_trainee_contract_page(): void
    {
        $this->convertedViaValidation('6103');

        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $this->actingAs($ceo)
            ->get(route('academy.trainee.contract'))
            ->assertRedirect(route('homepage'));
        $this->actingAs($ceo)
            ->get(route('academy.trainee.contract.file', 'assinado'))
            ->assertRedirect(route('homepage'));
    }

    public function test_a_consultant_whose_trainee_record_is_not_completed_is_not_let_in(): void
    {
        // Registo de formando por concluir mas papel já trocado à mão: não houve
        // conversão, por isso não há histórico de contrato para lhe abrir.
        $trainee = $this->makeTrainee();
        $this->makeSubmittedContract($trainee);
        $trainee->user->syncRoles(['Consultant']);

        $this->actingAs($trainee->user->fresh())
            ->get(route('academy.trainee.contract'))
            ->assertRedirect(route('homepage'));
        $this->actingAs($trainee->user->fresh())
            ->get(route('academy.trainee.contract.file', 'identificacao'))
            ->assertRedirect(route('homepage'));
    }

    public function test_the_trainee_flow_is_unchanged(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeSubmittedContract($trainee);

        $props = $this->actingAs($trainee->user)
            ->get(route('academy.trainee.contract'))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertFalse($props['readOnly']);
        $this->assertSame('submitted', $props['contract']['status']);

        foreach (['minuta', 'assinado', 'identificacao'] as $kind) {
            $this->actingAs($trainee->user)
                ->get(route('academy.trainee.contract.file', $kind))
                ->assertOk();
        }

        // Formando sem registo de formando: a página abre com "ainda não há contrato".
        $fresh = User::factory()->create();
        $fresh->assignRole('Trainee');
        $props = $this->actingAs($fresh)
            ->get(route('academy.trainee.contract'))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertNull($props['contract']);
        $this->assertFalse($props['readOnly']);
        $this->actingAs($fresh)
            ->get(route('academy.trainee.contract.file', 'minuta'))
            ->assertNotFound();
    }

    public function test_guests_go_to_login(): void
    {
        $this->get(route('academy.trainee.contract'))->assertRedirect(route('login'));
        $this->get(route('academy.trainee.contract.file', 'assinado'))->assertRedirect(route('login'));
    }

    public function test_the_validation_email_confirms_the_deletion_and_links_the_contract(): void
    {
        $trainee = $this->convertedViaValidation('6104');
        $purgedOn = AcademyConsultantContract::where('trainee_id', $trainee->id)->firstOrFail()
            ->id_document_purged_at->format('d/m/Y');

        $sent = null;
        Notification::assertSentOnDemand(AcademyContractValidatedNotification::class, function ($n) use (&$sent) {
            $sent = $n->logData();

            return true;
        });

        $this->assertSame($purgedOn, $sent['id_document_purged_on']);
        $this->assertSame(route('academy.trainee.contract'), $sent['contract_url']);

        $html = view('emails.notifications.academy-contract-validated', ['data' => $sent])->render();
        $this->assertStringContainsString("A cópia do seu BI/CC foi eliminada em {$purgedOn}", $html);
        $this->assertStringContainsString(route('academy.trainee.contract'), $html);

        // Sem purga (falhou e fica para a corrida seguinte), o email não afirma nada.
        $html = view('emails.notifications.academy-contract-validated', ['data' => array_merge($sent, ['id_document_purged_on' => null])])->render();
        $this->assertStringNotContainsString('foi eliminada', $html);
    }
}
