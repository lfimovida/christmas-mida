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
use Illuminate\Notifications\AnonymousNotifiable;
use App\Support\ConsultantContractAccess;
use Illuminate\Support\Facades\DB;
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
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'target_role' => 'Consultant', 'agent_code' => $agentCode])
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
        $traineeUser = $trainee->user->fresh();
        $purgedOn = AcademyConsultantContract::where('trainee_id', $trainee->id)->firstOrFail()
            ->id_document_purged_at->format('d/m/Y');

        $sent = null;
        Notification::assertSentOnDemand(AcademyContractValidatedNotification::class, function ($n) use (&$sent) {
            $sent = $n;

            return true;
        });

        $this->assertSame($purgedOn, $sent->logData()['id_document_purged_on']);
        $this->assertSame(route('academy.trainee.contract'), $sent->logData()['contract_url']);

        $render = fn ($notifiable) => (string) $sent->toMail($notifiable)->render();
        $sentence = "A cópia do seu BI/CC foi eliminada em {$purgedOn}";

        // Ao titular (a rota de email do envio real, e como utilizador): a frase e o link.
        $html = $render((new AnonymousNotifiable())->route('mail', strtoupper($traineeUser->email)));
        $this->assertStringContainsString($sentence, $html);
        $this->assertStringContainsString(route('academy.trainee.contract'), $html);
        $this->assertStringContainsString($sentence, $render($traineeUser));

        // A um destinatário que um administrador acrescentou nas Definições de
        // Email (email fixo ou papel): a frase dirigida ao titular não vai.
        $this->assertStringNotContainsString('foi eliminada', $render((new AnonymousNotifiable())->route('mail', 'academia@example.test')));
        $this->assertStringNotContainsString('foi eliminada', $render($this->director));

        // Sem purga (falhou e fica para a corrida seguinte), o email não afirma nada.
        $html = view('emails.notifications.academy-contract-validated', [
            'data' => array_merge($sent->logData(), ['id_document_purged_on' => null]),
            'toTheDataSubject' => true,
        ])->render();
        $this->assertStringNotContainsString('foi eliminada', $html);
    }

    public function test_a_completed_trainee_record_without_a_signed_contract_is_refused(): void
    {
        // Convertido (registo 'completed', já não é Trainee) mas sem contrato.
        $withoutContract = $this->makeTrainee();
        $withoutContract->update(['status' => 'completed']);
        $withoutContract->user->syncRoles(['Consultant']);

        // Convertido pela via manual com a minuta gerada e nunca devolvida.
        $neverDelivered = $this->makeTrainee();
        Storage::disk('private')->put("academy/contracts/{$neverDelivered->id}/minuta.pdf", '%PDF-1.4 minuta');
        AcademyConsultantContract::create([
            'trainee_id' => $neverDelivered->id,
            'status' => 'generated',
            'contract_path' => "academy/contracts/{$neverDelivered->id}/minuta.pdf",
            'generated_at' => now(),
        ]);
        $neverDelivered->update(['status' => 'completed']);
        $neverDelivered->user->syncRoles(['Consultant']);

        foreach ([$withoutContract, $neverDelivered] as $trainee) {
            $user = $trainee->user->fresh();
            $this->actingAs($user)
                ->get(route('academy.trainee.contract'))
                ->assertRedirect(route('homepage'));
            $this->actingAs($user)
                ->get(route('academy.trainee.contract.file', 'minuta'))
                ->assertRedirect(route('homepage'));
            $this->assertFalse($this->myContractOnHomepage($user));
        }
    }

    /** O `routeAccess.myContract` que a homepage entrega (o cartão «O Meu Contrato»). */
    private function myContractOnHomepage(User $user): bool
    {
        $props = $this->actingAs($user)->get(route('homepage'))->assertOk()->viewData('page')['props'];

        return $props['routeAccess']['myContract'];
    }

    public function test_the_homepage_offers_the_contract_card_only_to_the_converted_person(): void
    {
        Role::findOrCreate('TeamDirector', 'web');
        Role::findOrCreate('JuniorDistrictDirector', 'web');

        // Convertido a Consultor e a Diretor de Equipa: o cartão aparece.
        $consultant = $this->convertedViaValidation('6105');
        $this->assertTrue($this->myContractOnHomepage($consultant->user->fresh()));

        $director = $this->makeTrainee();
        $this->makeSubmittedContract($director);
        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $director->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $director->id)->first()->reviewToken(), 'target_role' => 'TeamDirector', 'agent_code' => '6106'])
            ->assertSessionDoesntHaveErrors();
        $this->assertTrue($this->myContractOnHomepage($director->user->fresh()));

        // Quem nunca foi formando, no mesmo papel: não.
        foreach (['Consultant', 'TeamDirector', 'JuniorDistrictDirector'] as $role) {
            $outsider = User::factory()->create();
            $outsider->assignRole($role);
            $this->assertFalse($this->myContractOnHomepage($outsider), $role);
        }
    }

    /** Consultas feitas por routeAccess.myContract para este utilizador (papéis já carregados). */
    private function queriesFor(User $user): int
    {
        $user->load('roles');
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        ConsultantContractAccess::allows($user);

        return $count;
    }

    public function test_the_shared_flag_costs_no_query_for_anyone(): void
    {
        // Corre em cada pedido Inertia e lê só a linha do utilizador, que o
        // pedido já carregou (users.academy_contract_id): 0 consultas para todos.
        Role::findOrCreate('Coordinator', 'web');

        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');
        $trainee = $this->makeTrainee()->user;
        $converted = $this->convertedViaValidation('6108')->user;
        $promoted = $this->convertedViaValidation('6109')->user;
        $promoted->syncRoles(['Coordinator']);

        foreach ([
            'CEO' => [$ceo, false],
            'consultor que nunca foi formando' => [$consultant, false],
            'formando' => [$trainee, true],
            'convertido' => [$converted, true],
            'convertido e promovido' => [$promoted, true],
        ] as $who => [$user, $expected]) {
            $user = User::findOrFail($user->id);
            $this->assertSame(0, $this->queriesFor($user), $who);
            $this->assertSame($expected, ConsultantContractAccess::allows($user), $who);
        }
    }

    private function column(AcademyTrainee $trainee): ?int
    {
        $id = DB::table('users')->where('id', $trainee->user_id)->value('academy_contract_id');

        return $id === null ? null : (int) $id;
    }

    private function signedPdf(): \Illuminate\Http\UploadedFile
    {
        return \Illuminate\Http\UploadedFile::fake()->createWithContent('contrato-assinado.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    }

    public function test_the_flag_flips_at_conversion_by_validation_and_by_role_change(): void
    {
        // Validação da Academia (AcademyTraineeConversionService::convert).
        $trainee = $this->makeTrainee();
        $contract = $this->makeSubmittedContract($trainee);
        $this->assertNull($this->column($trainee), 'formando ainda não convertido');
        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'target_role' => 'Consultant', 'agent_code' => '6110'])
            ->assertSessionDoesntHaveErrors();
        $this->assertSame($contract->id, $this->column($trainee));

        // Mudança de cargo em /equipa e o backfill (markCompletedDueToRoleChange).
        $other = $this->makeTrainee();
        $otherContract = $this->makeSubmittedContract($other);
        $this->assertNull($this->column($other));
        $other->markCompletedDueToRoleChange();
        $this->assertSame($otherContract->id, $this->column($other));

        // O registo deixa de estar concluído ou é apagado: o cartão sai.
        $other->update(['status' => 'failed']);
        $this->assertNull($this->column($other));
        $this->assertSame($contract->id, $this->column($trainee));
        $trainee->delete();
        $this->assertNull($this->column($trainee));
    }

    public function test_the_flag_follows_the_signed_contract_submit_purge_and_reset(): void
    {
        $service = app(\App\Services\Academy\AcademyConsultantContractService::class);

        // Convertido pela via manual com a minuta por devolver: nada para ler.
        $trainee = $this->makeTrainee();
        Storage::disk('private')->put("academy/contracts/{$trainee->id}/minuta.pdf", '%PDF-1.4 minuta');
        $contract = AcademyConsultantContract::create([
            'trainee_id' => $trainee->id,
            'status' => 'generated',
            'contract_path' => "academy/contracts/{$trainee->id}/minuta.pdf",
            'generated_at' => now(),
        ]);
        $trainee->update(['status' => 'completed']);
        $this->assertNull($this->column($trainee));

        // Entrega (submit): a devolução assinada passa a existir.
        $service->submit($contract->fresh(), $this->signedPdf(), \Illuminate\Http\UploadedFile::fake()->image('bi.png'));
        $this->assertSame($contract->id, $this->column($trainee));

        // Purga do contrato (a varredura dos 180 dias): o assinado sai.
        $this->assertTrue($service->purgeContractFiles($contract->fresh(), AcademyConsultantContract::PURGE_UNCONVERTED));
        $this->assertNull($this->column($trainee));

        // Recomeço com minuta nova (reset) e nova entrega: volta.
        $fresh = $service->generateContract($trainee->fresh());
        $this->assertNull($this->column($trainee));
        $service->submit($fresh->fresh(), $this->signedPdf(), \Illuminate\Http\UploadedFile::fake()->image('bi.png'));
        $this->assertSame($contract->id, $this->column($trainee));

        // A purga da cópia do BI/CC não mexe no assinado: o cartão fica.
        $service->purgeIdDocument($contract->fresh(), AcademyConsultantContract::PURGE_CONVERTED);
        $this->assertSame($contract->id, $this->column($trainee));

        // Apagar o contrato tira-o.
        $contract->fresh()->delete();
        $this->assertNull($this->column($trainee));
    }

    public function test_the_migration_backfills_people_converted_before_it(): void
    {
        $converted = $this->convertedViaValidation('6111');
        $contractId = AcademyConsultantContract::where('trainee_id', $converted->id)->value('id');
        $pending = $this->makeTrainee();
        $this->makeSubmittedContract($pending);

        DB::table('users')->update(['academy_contract_id' => null]);
        (require base_path('database/migrations/2026_10_11_120000_add_academy_contract_id_to_users.php'))->up();

        $this->assertSame($contractId, $this->column($converted));
        $this->assertNull($this->column($pending));
        $this->assertSame(1, DB::table('users')->whereNotNull('academy_contract_id')->count());
    }

    public function test_a_converted_person_later_promoted_keeps_the_page_and_the_card(): void
    {
        // LF-1161 r4 — o acesso segue o percurso da pessoa, não a lista de
        // cargos: convertido a Consultor e depois promovido a um cargo fora dos
        // destinos da conversão (Coordenador; não há «DistrictDirector» no
        // RolesSeeder) continua a ler o seu contrato e o registo da eliminação.
        Role::findOrCreate('Coordinator', 'web');
        $trainee = $this->convertedViaValidation('6107');
        $user = $trainee->user->fresh();
        $user->syncRoles(['Coordinator']);
        $user = $user->fresh();

        $props = $this->actingAs($user)
            ->get(route('academy.trainee.contract'))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertTrue($props['readOnly']);
        $this->assertNotNull($props['contract']['id_document_purged_at']);
        $this->actingAs($user)
            ->get(route('academy.trainee.contract.file', 'assinado'))
            ->assertOk();
        $this->assertTrue($this->myContractOnHomepage($user));
    }
}
