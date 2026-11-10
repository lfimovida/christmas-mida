<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyConsultantContract;
use App\Models\AcademyTrainee;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100185 — retenção da cópia do BI/CC do formando.
 *
 * A cópia do documento de identificação existe para UM fim: conferir a
 * assinatura do contrato de consultor. Assim que a Academia decide (validar ou
 * rejeitar), o ficheiro sai do disco e fica só a marca de que foi conferido —
 * quando, por quem e porquê é que desapareceu. Quem entrega e nunca é decidido
 * cai na janela de retenção do comando agendado. Apagar a linha (ou o formando,
 * o candidato, a conta) leva os ficheiros com ela.
 */
class AcademyContractIdRetentionTest extends TestCase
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

        $this->director = User::factory()->create();
        $this->director->assignRole('AcademyDirector');
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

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

    /** Contrato entregue: minuta + contrato assinado + cópia do BI/CC no disco. */
    private function makeSubmittedContract(AcademyTrainee $trainee, ?string $submittedAt = null): AcademyConsultantContract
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
            'submitted_at' => $submittedAt ?? now(),
        ]);
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'contrato-assinado.pdf',
            "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n"
        );
    }

    // ------------------------------------------------------------------
    // 1. Decisão → o BI/CC sai do disco
    // ------------------------------------------------------------------

    public function test_validating_the_signature_deletes_the_id_document_and_keeps_the_record_of_who_checked_it(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeSubmittedContract($trainee);
        $idPath = $contract->id_document_path;

        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'target_role' => 'Consultant', 'agent_code' => '5100'])
            ->assertSessionDoesntHaveErrors();

        $contract->refresh();

        // O ficheiro deixou de existir.
        Storage::disk('private')->assertMissing($idPath);
        $this->assertNull($contract->id_document_path);
        $this->assertFalse($contract->has_id_document);

        // Fica a marca: quando foi eliminado, porquê, e quem conferiu.
        $this->assertNotNull($contract->id_document_purged_at);
        $this->assertSame(AcademyConsultantContract::PURGE_VALIDATED, $contract->id_document_purge_reason);
        $this->assertSame($this->director->id, $contract->validated_by);
        $this->assertNotNull($contract->validated_at);
        $this->assertTrue($contract->idDocumentPurged());

        // O contrato assinado e a minuta ficam — só o documento de identificação sai.
        Storage::disk('private')->assertExists($contract->signed_contract_path);
        Storage::disk('private')->assertExists($contract->contract_path);
        $this->assertCount(2, Storage::disk('private')->allFiles("academy/contracts/{$trainee->id}"));

        // A conversão aconteceu na mesma.
        $this->assertTrue($trainee->user->fresh()->hasRole('Consultant'));
    }

    public function test_the_download_route_of_a_purged_id_document_is_gone(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeSubmittedContract($trainee);

        // Antes da decisão abre normalmente.
        $this->actingAs($this->director)
            ->get(route('academy.trainees.contract.file', [$trainee->id, 'identificacao']))
            ->assertOk();

        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'target_role' => 'Consultant', 'agent_code' => '5101'])
            ->assertSessionDoesntHaveErrors();

        // Depois: 410 Gone — o recurso deixou de existir de propósito.
        $this->actingAs($this->director)
            ->get(route('academy.trainees.contract.file', [$trainee->id, 'identificacao']))
            ->assertStatus(410);

        // O contrato assinado continua a abrir.
        $this->actingAs($this->director)
            ->get(route('academy.trainees.contract.file', [$trainee->id, 'assinado']))
            ->assertOk();
    }

    public function test_rejecting_the_delivery_also_deletes_the_id_document(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeSubmittedContract($trainee);
        $idPath = $contract->id_document_path;

        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.reject', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'reason' => 'A assinatura não corresponde ao BI.'])
            ->assertSessionDoesntHaveErrors();

        $contract->refresh();

        Storage::disk('private')->assertMissing($idPath);
        $this->assertNull($contract->id_document_path);
        $this->assertNotNull($contract->id_document_purged_at);
        $this->assertSame(AcademyConsultantContract::PURGE_REJECTED, $contract->id_document_purge_reason);
        $this->assertSame($this->director->id, $contract->rejected_by);

        $this->actingAs($trainee->user)
            ->get(route('academy.trainee.contract.file', 'identificacao'))
            ->assertStatus(410);

        // E o formando pode voltar a entregar: a nova cópia limpa a marca.
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => $this->pdf(),
                'id_document' => UploadedFile::fake()->image('bi.png'),
            ])
            ->assertSessionDoesntHaveErrors();

        $contract->refresh();
        $this->assertSame('submitted', $contract->status);
        $this->assertNotNull($contract->id_document_path);
        $this->assertNull($contract->id_document_purged_at);
        $this->assertNull($contract->id_document_purge_reason);
        Storage::disk('private')->assertExists($contract->id_document_path);
        $this->actingAs($trainee->user)->get(route('academy.trainee.contract.file', 'identificacao'))->assertOk();
    }

    // ------------------------------------------------------------------
    // 2. Janela de retenção para quem nunca é decidido
    // ------------------------------------------------------------------

    public function test_the_scheduled_purge_clears_old_undecided_deliveries_and_leaves_recent_ones(): void
    {
        config(['academy.contract_id_document_retention_days' => 30]);

        $old = $this->makeTrainee();
        $oldContract = $this->makeSubmittedContract($old, now()->subDays(45)->toDateTimeString());
        $oldId = $oldContract->id_document_path;

        $recent = $this->makeTrainee();
        $recentContract = $this->makeSubmittedContract($recent, now()->subDays(5)->toDateTimeString());
        $recentId = $recentContract->id_document_path;

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        $oldContract->refresh();
        Storage::disk('private')->assertMissing($oldId);
        $this->assertNull($oldContract->id_document_path);
        $this->assertNotNull($oldContract->id_document_purged_at);
        $this->assertSame(AcademyConsultantContract::PURGE_EXPIRED, $oldContract->id_document_purge_reason);
        // O contrato assinado do abandonado fica (finalidade contratual).
        Storage::disk('private')->assertExists($oldContract->signed_contract_path);

        $recentContract->refresh();
        Storage::disk('private')->assertExists($recentId);
        $this->assertSame($recentId, $recentContract->id_document_path);
        $this->assertNull($recentContract->id_document_purged_at);
    }

    public function test_the_retention_window_comes_from_config_and_dry_run_deletes_nothing(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeSubmittedContract($trainee, now()->subDays(45)->toDateTimeString());

        // Com a janela a 90 dias, uma entrega de 45 dias ainda está dentro do prazo.
        config(['academy.contract_id_document_retention_days' => 90]);
        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);
        Storage::disk('private')->assertExists($contract->id_document_path);
        $this->assertNull($contract->fresh()->id_document_purged_at);

        // Com 30 dias já está fora — mas --dry-run só relata.
        config(['academy.contract_id_document_retention_days' => 30]);
        $this->artisan('academy:purge-contract-id-documents', ['--dry-run' => true])->assertExitCode(0);
        Storage::disk('private')->assertExists($contract->id_document_path);
        $this->assertNull($contract->fresh()->id_document_purged_at);

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);
        $this->assertNull($contract->fresh()->id_document_path);
    }

    // ------------------------------------------------------------------
    // 3. Apagar a linha / o formando / a conta apaga os ficheiros
    // ------------------------------------------------------------------

    public function test_deleting_the_contract_row_deletes_its_files(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeSubmittedContract($trainee);
        $paths = [$contract->contract_path, $contract->signed_contract_path, $contract->id_document_path];

        $contract->delete();

        foreach ($paths as $path) {
            Storage::disk('private')->assertMissing($path);
        }
        $this->assertEmpty(Storage::disk('private')->allFiles("academy/contracts/{$trainee->id}"));
    }

    public function test_deleting_the_trainee_or_the_candidate_takes_the_files_with_it(): void
    {
        // Formando apagado diretamente.
        $trainee = $this->makeTrainee();
        $contract = $this->makeSubmittedContract($trainee);
        $traineePaths = [$contract->contract_path, $contract->signed_contract_path, $contract->id_document_path];

        $trainee->delete();

        foreach ($traineePaths as $path) {
            Storage::disk('private')->assertMissing($path);
        }
        $this->assertDatabaseMissing('academy_consultant_contracts', ['trainee_id' => $trainee->id]);

        // Candidato apagado: a cascata da base de dados levaria a linha do
        // formando e do contrato sem correr eventos — o modelo trata disso.
        $other = $this->makeTrainee();
        $otherContract = $this->makeSubmittedContract($other);
        $otherPaths = [$otherContract->contract_path, $otherContract->signed_contract_path, $otherContract->id_document_path];

        $other->candidate->delete();

        foreach ($otherPaths as $path) {
            Storage::disk('private')->assertMissing($path);
        }
        $this->assertDatabaseMissing('academy_trainees', ['id' => $other->id]);
        $this->assertDatabaseMissing('academy_consultant_contracts', ['trainee_id' => $other->id]);
    }

    public function test_deleting_the_user_purges_the_id_document_and_keeps_the_signed_contract(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeSubmittedContract($trainee);
        $idPath = $contract->id_document_path;

        $trainee->user->delete();

        $contract->refresh();
        Storage::disk('private')->assertMissing($idPath);
        $this->assertNull($contract->id_document_path);
        $this->assertNotNull($contract->id_document_purged_at);
        $this->assertSame(AcademyConsultantContract::PURGE_USER_DELETED, $contract->id_document_purge_reason);
        Storage::disk('private')->assertExists($contract->signed_contract_path);
    }

    // ------------------------------------------------------------------
    // 4. O que a interface mostra
    // ------------------------------------------------------------------

    public function test_the_props_show_the_purge_to_the_validator_and_to_the_trainee_without_any_path(): void
    {
        // Lado da Academia, depois de validar.
        $trainee = $this->makeTrainee();
        $this->makeSubmittedContract($trainee);

        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'target_role' => 'Consultant', 'agent_code' => '5102'])
            ->assertSessionDoesntHaveErrors();

        $props = $this->actingAs($this->director)
            ->get(route('academy.trainees.show', $trainee->id))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame('validated', $props['contract']['status']);
        $this->assertFalse($props['contract']['has_id_document']);
        $this->assertNotNull($props['contract']['id_document_purged_at']);
        $this->assertSame('validated', $props['contract']['id_document_purge_reason']);
        // Quem conferiu continua à vista.
        $this->assertSame($this->director->name, $props['contract']['validator']['name']);
        $this->assertNotNull($props['contract']['validated_at']);
        // E o contrato assinado ainda lá está para abrir.
        $this->assertTrue($props['contract']['has_signed_contract']);
        foreach (['contract_path', 'signed_contract_path', 'id_document_path'] as $key) {
            $this->assertArrayNotHasKey($key, $props['contract']);
        }
        $this->assertStringNotContainsString('academy/contracts', json_encode($props));

        // Lado do formando, depois de uma rejeição (continua Trainee).
        $rejected = $this->makeTrainee();
        $this->makeSubmittedContract($rejected);
        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.reject', $rejected->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $rejected->id)->first()->reviewToken(), 'reason' => 'Cópia do BI ilegível.'])
            ->assertSessionDoesntHaveErrors();

        $props = $this->actingAs($rejected->user)
            ->get(route('academy.trainee.contract'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertFalse($props['contract']['has_id_document']);
        $this->assertNotNull($props['contract']['id_document_purged_at']);
        $this->assertSame('rejected', $props['contract']['id_document_purge_reason']);
        $this->assertTrue($props['contract']['has_signed_contract']);
        $this->assertStringNotContainsString('academy/contracts', json_encode($props));
    }
}
