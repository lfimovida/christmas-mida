<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyConsultantContract;
use App\Models\AcademyTrainee;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100185 — revisão adversarial da retenção da cópia do BI/CC (PR #289).
 *
 * O PR prova que validar, rejeitar e a purga agendada apagam o ficheiro. Estes
 * testes atacam o resto: o que acontece quando o disco NÃO apaga, a via manual
 * de conversão que não passa pelo contrato, e uma janela de retenção mal
 * configurada.
 */
class AcademyContractIdRetentionReviewTest extends TestCase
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

    /**
     * Um disco que não apaga (permissões, montagem só de leitura, storage
     * remoto em baixo) não pode produzir uma linha que DIZ que a cópia foi
     * eliminada. Se isso acontecesse: o ficheiro continuava lá, o ponteiro
     * (id_document_path) desaparecia, e como a purga agendada procura
     * exatamente por id_document_path não nulo, nunca mais ninguém — nem o
     * comando, nem um humano — voltava a encontrar o ficheiro. E o formando
     * lia na sua área que a cópia do BI/CC tinha sido eliminada.
     */
    public function test_a_disk_that_refuses_to_delete_never_marks_the_copy_as_purged(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeSubmittedContract($trainee, now()->subDays(45)->toDateTimeString());
        $idPath = $contract->id_document_path;

        $real = Storage::disk('private');
        Storage::set('private', new class ($real) {
            public function __construct(private $inner)
            {
            }

            public function delete($paths)
            {
                return false; // apaga nada e não se queixa — o pior dos casos
            }

            public function __call($method, $args)
            {
                return $this->inner->{$method}(...$args);
            }
        });

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        Storage::set('private', $real);

        $contract->refresh();
        $this->assertSame($idPath, $contract->id_document_path, 'o ponteiro para o ficheiro não pode ser deitado fora');
        $this->assertNull($contract->id_document_purged_at, 'não se declara eliminado o que continua no disco');
        Storage::disk('private')->assertExists($idPath);

        // E o candidato à purga continua na lista: a corrida seguinte tenta outra vez.
        $this->assertTrue(
            app(\App\Services\Academy\AcademyConsultantContractService::class)
                ->contractsWithExpiredIdDocument()
                ->pluck('id')
                ->contains($contract->id)
        );
    }

    /**
     * "Concluir Formação" é a via manual de conversão (o botão desaparece
     * quando já existe contrato, mas o endpoint continua a existir e uma página
     * aberta antes de o contrato ser gerado ainda o mostra). Converter por aí
     * também é uma decisão: a cópia do BI/CC perdeu a finalidade e não pode
     * ficar legível para a Academia até a janela de retenção fechar.
     */
    public function test_the_manual_completion_path_also_deletes_the_id_document(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeSubmittedContract($trainee);
        $idPath = $contract->id_document_path;

        $this->actingAs($this->director)
            ->post(route('academy.trainees.complete', $trainee->id), [
                'target_role' => 'Consultant',
                'agent_code' => '5200',
            ])
            ->assertSessionDoesntHaveErrors();

        $contract->refresh();

        Storage::disk('private')->assertMissing($idPath);
        $this->assertNull($contract->id_document_path);
        $this->assertSame(AcademyConsultantContract::PURGE_CONVERTED, $contract->id_document_purge_reason);
        $this->assertNotNull($contract->id_document_purged_at);

        // O contrato assinado fica (finalidade contratual) e o BI já não abre.
        Storage::disk('private')->assertExists($contract->signed_contract_path);
        $this->actingAs($this->director)
            ->get(route('academy.trainees.contract.file', [$trainee->id, 'identificacao']))
            ->assertStatus(410);
        $this->actingAs($this->director)
            ->get(route('academy.trainees.contract.file', [$trainee->id, 'assinado']))
            ->assertOk();

        $this->assertTrue($trainee->user->fresh()->hasRole('Consultant'));
    }

    /**
     * ACADEMY_CONTRACT_ID_RETENTION_DAYS mal preenchido (0, negativo, ou texto
     * que o cast a int reduz a 0 — "noventa", "", "n/a") não pode passar a
     * significar "então usa 30": quem queria 90 ficava com uma purga três vezes
     * mais agressiva do que pediu, e sem um único aviso. O comando recusa-se a
     * correr e não apaga nada.
     */
    public function test_an_invalid_retention_window_stops_the_command_instead_of_purging_on_the_default(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeSubmittedContract($trainee, now()->subDays(45)->toDateTimeString());
        $idPath = $contract->id_document_path;

        foreach ([0, -1, (int) 'noventa', (int) ''] as $bad) {
            config(['academy.contract_id_document_retention_days' => $bad]);

            $this->artisan('academy:purge-contract-id-documents')->assertExitCode(1);

            Storage::disk('private')->assertExists($idPath);
            $this->assertNull($contract->fresh()->id_document_purged_at);
        }

        // Com a janela válida a purga corre como sempre.
        config(['academy.contract_id_document_retention_days' => 30]);
        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);
        Storage::disk('private')->assertMissing($idPath);
    }

    /**
     * O que o formando LÊ depois de a janela de retenção fechar sem decisão:
     * a entrega deixou de poder ser validada (awaitsDecision exige o
     * documento), por isso a página tem de o dizer e de reabrir a entrega —
     * senão fica à espera de uma validação que nunca chega.
     */
    public function test_an_expired_delivery_can_no_longer_be_decided_and_the_trainee_is_told_to_deliver_again(): void
    {
        config(['academy.contract_id_document_retention_days' => 30]);

        $trainee = $this->makeTrainee();
        $contract = $this->makeSubmittedContract($trainee, now()->subDays(45)->toDateTimeString());

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        $contract->refresh();
        $this->assertSame('submitted', $contract->status);
        $this->assertFalse($contract->awaitsDecision(), 'sem BI/CC não há decisão possível');

        // A Academia já não consegue validar nem rejeitar esta entrega.
        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 
                'target_role' => 'Consultant',
                'agent_code' => '5201',
            ])
            ->assertSessionHasErrors('error');

        // Os props que a página do formando recebe têm de chegar para lhe dizer
        // que a entrega morreu e que tem de voltar a entregar.
        $props = $this->actingAs($trainee->user)
            ->get(route('academy.trainee.contract'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame('submitted', $props['contract']['status']);
        $this->assertSame(AcademyConsultantContract::PURGE_EXPIRED, $props['contract']['id_document_purge_reason']);
        $this->assertNotNull($props['contract']['id_document_purged_at']);
        $this->assertFalse($props['contract']['has_id_document']);

        // E continua a poder entregar de novo (a entrega nova limpa a marca).
        $this->assertTrue($contract->acceptsSubmission());
    }

    /**
     * Validation of PR #289 (F1) — promoting a trainee from /equipa converts them
     * without going through the contract. The ID copy must leave the disk right
     * there, not linger readable until the window closes and then be stamped
     * "expired" about someone who is already a consultant.
     */
    public function test_a_role_change_in_the_team_page_also_deletes_the_id_document(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $trainee = $this->makeTrainee();
        $contract = $this->makeSubmittedContract($trainee);
        $idPath = $contract->id_document_path;

        $this->actingAs($ceo)
            ->patch(route('staff.update', $trainee->user_id), [
                'supervisor_confirmation' => true,
                'role' => (string) Role::findByName('Consultant', 'web')->id,
                'supervisor' => '',
            ])
            ->assertSessionDoesntHaveErrors();

        $this->assertTrue($trainee->user->fresh()->hasRole('Consultant'));
        $this->assertSame('completed', $trainee->fresh()->status);

        $contract->refresh();
        Storage::disk('private')->assertMissing($idPath);
        $this->assertNull($contract->id_document_path);
        $this->assertSame(AcademyConsultantContract::PURGE_CONVERTED, $contract->id_document_purge_reason);
        Storage::disk('private')->assertExists($contract->signed_contract_path);

        $this->actingAs($ceo)
            ->get(route('academy.trainees.contract.file', [$trainee->id, 'identificacao']))
            ->assertStatus(410);
    }

    /**
     * Validation of PR #289 (F4) — the sweep loads its whole list before looping.
     * A trainee who delivers again in between must keep the NEW ID copy: a purge
     * working on a stale copy of the row may not null a path it never saw.
     */
    public function test_a_purge_over_a_stale_copy_of_the_contract_never_overwrites_a_newer_delivery(): void
    {
        $trainee = $this->makeTrainee();
        $stale = $this->makeSubmittedContract($trainee, now()->subDays(45)->toDateTimeString());
        $oldIdPath = $stale->id_document_path;

        // The trainee delivers again after $stale was loaded.
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => \Illuminate\Http\UploadedFile::fake()->createWithContent(
                    'contrato-assinado.pdf',
                    "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n"
                ),
                'id_document' => \Illuminate\Http\UploadedFile::fake()->image('bi.png'),
            ])
            ->assertSessionDoesntHaveErrors();

        $newIdPath = $stale->fresh()->id_document_path;
        $this->assertNotSame($oldIdPath, $newIdPath);

        $purged = app(\App\Services\Academy\AcademyConsultantContractService::class)
            ->purgeIdDocument($stale, AcademyConsultantContract::PURGE_EXPIRED);

        $this->assertFalse($purged, 'a purge over a stale row must not report success');
        $fresh = $stale->fresh();
        $this->assertSame($newIdPath, $fresh->id_document_path, 'the new delivery keeps its ID copy');
        $this->assertNull($fresh->id_document_purged_at);
        Storage::disk('private')->assertExists($newIdPath);
    }

    /**
     * Validation of PR #289 (F4) — an already decided (or converted) contract only
     * reaches the sweep when its immediate purge failed on disk. It keeps the
     * reason of what really happened instead of "expired … sem decisão".
     */
    public function test_the_sweep_keeps_the_reason_of_a_decision_whose_immediate_purge_failed(): void
    {
        $validated = $this->makeSubmittedContract($this->makeTrainee(), now()->subDays(45)->toDateTimeString());
        $validated->update([
            'status' => AcademyConsultantContract::STATUS_VALIDATED,
            'validated_by' => $this->director->id,
            'validated_at' => now()->subDays(40),
        ]);

        $rejected = $this->makeSubmittedContract($this->makeTrainee(), now()->subDays(45)->toDateTimeString());
        $rejected->update([
            'status' => AcademyConsultantContract::STATUS_REJECTED,
            'rejected_by' => $this->director->id,
            'rejected_at' => now()->subDays(40),
            'rejection_reason' => 'Cópia ilegível.',
        ]);

        $convertedTrainee = $this->makeTrainee();
        $converted = $this->makeSubmittedContract($convertedTrainee, now()->subDays(45)->toDateTimeString());
        $convertedTrainee->update(['status' => 'completed']);

        $undecided = $this->makeSubmittedContract($this->makeTrainee(), now()->subDays(45)->toDateTimeString());

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        $this->assertSame(AcademyConsultantContract::PURGE_VALIDATED, $validated->fresh()->id_document_purge_reason);
        $this->assertSame(AcademyConsultantContract::PURGE_REJECTED, $rejected->fresh()->id_document_purge_reason);
        $this->assertSame(AcademyConsultantContract::PURGE_CONVERTED, $converted->fresh()->id_document_purge_reason);
        $this->assertSame(AcademyConsultantContract::PURGE_EXPIRED, $undecided->fresh()->id_document_purge_reason);
    }
}
