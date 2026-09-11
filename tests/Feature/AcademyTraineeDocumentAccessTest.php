<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyTrainee;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-271 / LF-100057 — âmbito do formando sobre os documentos da academia.
 *
 * As rotas `academy.trainee.documents.view` / `.download` estão atrás de
 * `role:Trainee` apenas; quem decide QUE documento um formando pode ler é o
 * controller, via `traineeCanAccessDocument()`. A cláusula
 * `candidate_id === null` desse método é o que separa a BIBLIOTECA da academia
 * (partilhada, para todos os formandos) do dossiê PESSOAL de um candidato ao
 * recrutamento — CV e Cartão de Cidadão incluídos.
 *
 * Por isso o teste tem sempre DOIS documentos: um de biblioteca (que deve
 * abrir) e um de OUTRO candidato (que tem de dar 403). Sem o segundo, remover
 * a cláusula do âmbito não faria falhar nada.
 */
class AcademyTraineeDocumentAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $trainee;
    private AcademyCandidate $otherCandidate;

    protected function setUp(): void
    {
        parent::setUp();

        // A listagem Inertia renderiza app.blade.php, que pede o manifesto do
        // Vite — não construímos assets nos testes.
        $this->withoutVite();

        Storage::fake('private');
        Storage::fake('public');

        Role::findOrCreate('Trainee', 'web');

        $this->trainee = User::factory()->create();
        $this->trainee->assignRole('Trainee');

        $ownCandidate = AcademyCandidate::create([
            'nome_completo'    => 'Joaquim Formando',
            'email'            => $this->trainee->email,
            'contacto'         => '910000000',
            'cargo_pretendido' => 'Consultor',
        ]);

        AcademyTrainee::create([
            'candidate_id'      => $ownCandidate->id,
            'user_id'           => $this->trainee->id,
            'registration_date' => now()->toDateString(),
            'status'            => 'in_training',
        ]);

        // Outro candidato ao recrutamento, sem qualquer relação com o formando.
        $this->otherCandidate = AcademyCandidate::create([
            'nome_completo'    => 'Maria Candidata',
            'email'            => 'maria.candidata@example.test',
            'contacto'         => '910000001',
            'cargo_pretendido' => 'Consultor',
        ]);
    }

    /**
     * Cria um documento da academia com ficheiro real no disco privado, para
     * que o `response()->file()` do controller tenha bytes para servir.
     */
    private function makeAcademyDocument(?int $candidateId, ?string $assignedRole, string $name): Document
    {
        $path = 'academy/' . \Illuminate\Support\Str::random(12) . '.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 teste');

        return Document::create([
            'name'             => $name,
            'path'             => $path,
            'size'             => Storage::disk('private')->size($path),
            'url'              => '',
            'academy_specific' => true,
            'assigned_role'    => $assignedRole,
            'candidate_id'     => $candidateId,
        ]);
    }

    // ---- Biblioteca da academia (candidate_id = null) --------------------

    public function test_trainee_can_view_a_library_document(): void
    {
        $document = $this->makeAcademyDocument(null, 'Trainee', 'Manual do Formando');

        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.documents.view', $document->id))
            ->assertOk();
    }

    public function test_trainee_can_download_a_library_document(): void
    {
        $document = $this->makeAcademyDocument(null, null, 'Regulamento Interno');

        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.documents.download', $document->id))
            ->assertOk();
    }

    // ---- Dossiê pessoal de outro candidato (candidate_id != null) --------

    public function test_trainee_cannot_view_another_candidates_personal_document(): void
    {
        // Um CV carregado no recrutamento de OUTRA pessoa. Sem âmbito, o
        // formando abria-o só por adivinhar o id.
        $document = $this->makeAcademyDocument($this->otherCandidate->id, 'Trainee', 'CV - Maria Candidata');

        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.documents.view', $document->id))
            ->assertForbidden();
    }

    public function test_trainee_cannot_download_another_candidates_personal_document(): void
    {
        $document = $this->makeAcademyDocument($this->otherCandidate->id, null, 'Cartão de Cidadão - Maria Candidata');

        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.documents.download', $document->id))
            ->assertForbidden();
    }

    /**
     * O documento de outro candidato também não pode aparecer na listagem
     * "Os Meus Documentos" — a mesma regra de âmbito, do lado da query.
     */
    public function test_another_candidates_document_is_not_listed_for_the_trainee(): void
    {
        $library = $this->makeAcademyDocument(null, 'Trainee', 'Manual do Formando');
        $foreign = $this->makeAcademyDocument($this->otherCandidate->id, 'Trainee', 'CV - Maria Candidata');

        $response = $this->actingAs($this->trainee)
            ->get(route('academy.trainee.documents'))
            ->assertOk();

        $ids = collect($response->viewData('page')['props']['documents'])->pluck('id')->all();

        $this->assertContains($library->id, $ids);
        $this->assertNotContains($foreign->id, $ids);
    }

    /**
     * Um documento atribuído a outro PERFIL (ex.: "Formador") não é biblioteca
     * do formando, mesmo sem candidate_id.
     */
    public function test_trainee_cannot_view_a_document_assigned_to_another_role(): void
    {
        $document = $this->makeAcademyDocument(null, 'Trainer', 'Guião do Formador');

        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.documents.view', $document->id))
            ->assertForbidden();
    }
}
