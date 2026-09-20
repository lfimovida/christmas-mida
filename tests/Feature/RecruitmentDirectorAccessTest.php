<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyEmailHistory;
use App\Models\CandidateNote;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Package U — full recruitment capabilities for the director tier, with the
 * candidato → formando conversion kept in the Academia (LF-100082/83/189).
 */
class RecruitmentDirectorAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $academyDirector;
    private User $director;      // TeamDirector — the recruiter under test
    private User $otherDirector; // TeamDirector — used for out-of-scope checks
    private User $ddj;           // JuniorDistrictDirector — structure-scope owner
    private User $consultant;    // Consultant — no recruitment access

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'CEO', 'SuperAdmin', 'AcademyDirector', 'TeamDirector',
            'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator',
            'OperationsDirector', 'AdministrativeCoordinator', 'Consultant', 'Trainee',
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->ceo = $this->userWithRole('CEO');
        $this->academyDirector = $this->userWithRole('AcademyDirector');
        $this->director = $this->userWithRole('TeamDirector');
        $this->otherDirector = $this->userWithRole('TeamDirector');
        $this->ddj = $this->userWithRole('JuniorDistrictDirector');
        $this->consultant = $this->userWithRole('Consultant');

        // Structure: the director-under-test reports to the DDJ, so the DDJ's
        // getTeamMembers() includes the director (getAllSubordinates).
        $this->director->supervisor_id = $this->ddj->id;
        $this->director->save();

        Storage::fake('private');
        Storage::fake('public');
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function candidatePayload(array $overrides = []): array
    {
        return array_merge([
            'nome_completo' => 'Maria Candidata',
            'email' => 'maria.candidata@gmail.com',
            'contacto' => '+351912345678',
        ], $overrides);
    }

    private function makeCandidate(array $attributes = []): AcademyCandidate
    {
        return AcademyCandidate::create(array_merge([
            'nome_completo' => 'João Candidato',
            'email' => 'joao.candidato@gmail.com',
            'contacto' => '+351912345679',
            'status' => 'pending',
            'recruitment_stage' => 'novo',
        ], $attributes));
    }

    // ---- CREATE ------------------------------------------------------------

    public function test_director_can_create_candidate_and_owns_it(): void
    {
        $response = $this->actingAs($this->director)
            ->post(route('academy.candidates.store'), $this->candidatePayload());

        $response->assertRedirect();

        $candidate = AcademyCandidate::where('email', 'maria.candidata@gmail.com')->first();
        $this->assertNotNull($candidate);
        $this->assertEquals($this->director->id, $candidate->owner_id);
        $this->assertEquals($this->director->id, $candidate->referrer_id);
        $this->assertEquals('pending', $candidate->status);
        $this->assertEquals('novo', $candidate->recruitment_stage);
    }

    public function test_consultant_cannot_reach_or_create_candidates(): void
    {
        // Role middleware keeps a plain consultant out of the whole area
        // (denied — the role middleware redirects them away).
        $indexResponse = $this->actingAs($this->consultant)
            ->get(route('academy.candidates.index'));
        $this->assertContains($indexResponse->status(), [302, 403]);

        $storeResponse = $this->actingAs($this->consultant)
            ->post(route('academy.candidates.store'), $this->candidatePayload());
        $this->assertContains($storeResponse->status(), [302, 403]);

        $this->assertDatabaseMissing('academy_candidates', ['email' => 'maria.candidata@gmail.com']);
    }

    // ---- INTERVIEWS-AS-NOTES + STAGE --------------------------------------

    public function test_director_can_register_an_interview_as_a_note(): void
    {
        $candidate = $this->makeCandidate(['owner_id' => $this->director->id]);

        // addNote answers JSON 200 for a non-Inertia request (redirect otherwise).
        $this->actingAs($this->director)
            ->post(route('academy.candidates.add-note', $candidate->id), [
                'note' => 'Entrevista realizada — candidato promissor.',
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('candidate_notes', [
            'candidate_id' => $candidate->id,
            'user_id' => $this->director->id,
        ]);
    }

    public function test_director_can_advance_recruitment_stage_and_it_is_logged(): void
    {
        $candidate = $this->makeCandidate(['owner_id' => $this->director->id]);

        $this->actingAs($this->director)
            ->post(route('academy.candidates.advance-stage', $candidate->id), [
                'recruitment_stage' => 'entrevista',
            ])
            ->assertRedirect();

        $this->assertEquals('entrevista', $candidate->fresh()->recruitment_stage);
        // Transition recorded (quem/quando) as an audit note — LF-100083 AC.
        $this->assertEquals(
            1,
            CandidateNote::where('candidate_id', $candidate->id)
                ->where('user_id', $this->director->id)
                ->count()
        );
    }

    // ---- DOCUMENTS: private disk + authorized viewing ----------------------

    public function test_director_upload_lands_on_private_disk_and_is_viewable_by_recruiters(): void
    {
        $candidate = $this->makeCandidate(['owner_id' => $this->director->id]);

        $this->actingAs($this->director)
            ->post(route('academy.candidates.upload-document', $candidate->id), [
                'file' => UploadedFile::fake()->create('cc.pdf', 200, 'application/pdf'),
                'document_type' => 'cc_frente',
            ])
            ->assertRedirect();

        $document = Document::where('candidate_id', $candidate->id)->first();
        $this->assertNotNull($document);
        $this->assertFalse((bool) $document->is_public);
        $this->assertNull($document->url, 'Candidate documents must not carry a public URL.');

        // On the PRIVATE disk, never the web-served public disk.
        Storage::disk('private')->assertExists($document->path);
        Storage::disk('public')->assertMissing($document->path);

        // The owning director can view it.
        $this->actingAs($this->director)
            ->get(route('documents.view', $document->id))
            ->assertOk();

        // The Diretor de Academia can view it (was broken before Package U).
        $this->actingAs($this->academyDirector)
            ->get(route('documents.view', $document->id))
            ->assertOk();

        // A plain consultant cannot.
        $this->actingAs($this->consultant)
            ->get(route('documents.view', $document->id))
            ->assertForbidden();

        // H1: an UNRELATED director (same tier, no relationship to this candidate)
        // is blocked from add-note AND from reading the document — candidate-doc
        // read is scoped (viewDocuments), not the all-candidates list read.
        $this->actingAs($this->otherDirector)
            ->post(route('academy.candidates.add-note', $candidate->id), ['note' => 'x'])
            ->assertForbidden();

        $this->actingAs($this->otherDirector)
            ->get(route('documents.view', $document->id))
            ->assertForbidden();

        $this->actingAs($this->otherDirector)
            ->get(route('documents.download', $document->id))
            ->assertForbidden();
    }

    public function test_owning_director_keeps_document_read_after_conversion_to_formando(): void
    {
        // Read is NOT gated on `pending` (unlike write) — the owner keeps sight
        // of the file once Academia converts the candidate.
        $candidate = $this->makeCandidate(['owner_id' => $this->director->id]);

        $this->actingAs($this->director)
            ->post(route('academy.candidates.upload-document', $candidate->id), [
                'file' => UploadedFile::fake()->create('cc.pdf', 120, 'application/pdf'),
                'document_type' => 'cc_frente',
            ])
            ->assertRedirect();

        $document = Document::where('candidate_id', $candidate->id)->first();
        $candidate->update(['status' => 'in_training']);

        // Write now denied…
        $this->actingAs($this->director)
            ->post(route('academy.candidates.add-note', $candidate->id), ['note' => 'nope'])
            ->assertForbidden();

        // …but the document is still readable by the owning director.
        $this->actingAs($this->director)
            ->get(route('documents.view', $document->id))
            ->assertOk();
    }

    // ---- SCOPE -------------------------------------------------------------

    public function test_director_cannot_manage_candidate_outside_their_structure(): void
    {
        $candidate = $this->makeCandidate(['owner_id' => $this->otherDirector->id]);

        // Upload, note and stage advance are all denied out of scope.
        $this->actingAs($this->director)
            ->post(route('academy.candidates.upload-document', $candidate->id), [
                'file' => UploadedFile::fake()->create('cc.pdf', 100, 'application/pdf'),
                'document_type' => 'cc_frente',
            ])
            ->assertForbidden();

        $this->actingAs($this->director)
            ->post(route('academy.candidates.add-note', $candidate->id), ['note' => 'x'])
            ->assertForbidden();

        $this->actingAs($this->director)
            ->post(route('academy.candidates.advance-stage', $candidate->id), ['recruitment_stage' => 'entrevista'])
            ->assertForbidden();

        $this->actingAs($this->director)
            ->patch(route('academy.candidates.update', $candidate->id), $this->candidatePayload([
                'nome_completo' => 'Alterado Indevidamente',
            ]))
            ->assertForbidden();

        $this->assertNotEquals('Alterado Indevidamente', $candidate->fresh()->nome_completo);
    }

    public function test_director_cannot_send_academy_emails(): void
    {
        $candidate = $this->makeCandidate(['owner_id' => $this->director->id]);

        // send-email is an admin-only route (manager tier); a director is denied
        // and no email-history row is written.
        $response = $this->actingAs($this->director)
            ->post(route('academy.candidates.send-email', $candidate->id), ['email_type' => 'welcome']);
        $this->assertContains($response->status(), [302, 403]);

        $this->assertEquals(0, AcademyEmailHistory::where('candidate_id', $candidate->id)->count());
        $this->assertFalse(Gate::forUser($this->director)->allows('sendEmail', $candidate));
    }

    public function test_update_does_not_mass_assign_status_owner_or_referrer(): void
    {
        // A director editing their own pending candidate must not be able to flip
        // status, seize ownership, or rewrite the referrer through the edit form.
        $candidate = $this->makeCandidate([
            'owner_id' => $this->director->id,
            'referrer_id' => $this->director->id,
            'status' => 'pending',
        ]);

        $this->actingAs($this->director)
            ->patch(route('academy.candidates.update', $candidate->id), $this->candidatePayload([
                'nome_completo' => 'Nome Atualizado',
                'status' => 'registered',
                'owner_id' => $this->otherDirector->id,
                'referrer_id' => $this->otherDirector->id,
            ]))
            ->assertRedirect();

        $fresh = $candidate->fresh();
        $this->assertEquals('Nome Atualizado', $fresh->nome_completo, 'The whitelisted field still updates.');
        $this->assertEquals('pending', $fresh->status, 'status is not mass-assignable via update().');
        $this->assertEquals($this->director->id, $fresh->owner_id, 'owner_id is not mass-assignable via update().');
        $this->assertEquals($this->director->id, $fresh->referrer_id, 'a director cannot reassign referrer_id.');
    }

    public function test_ddj_can_manage_candidate_owned_by_a_subordinate_director(): void
    {
        // Candidate owned by a director who reports to the DDJ.
        $candidate = $this->makeCandidate(['owner_id' => $this->director->id]);

        $this->actingAs($this->ddj)
            ->post(route('academy.candidates.add-note', $candidate->id), ['note' => 'Revisto pelo DDJ.'])
            ->assertSuccessful();

        $this->assertDatabaseHas('candidate_notes', [
            'candidate_id' => $candidate->id,
            'user_id' => $this->ddj->id,
        ]);
    }

    public function test_director_cannot_write_once_candidate_left_pending(): void
    {
        // Beyond `pending`, the file belongs to Academia (LF-100083 boundary).
        $candidate = $this->makeCandidate([
            'owner_id' => $this->director->id,
            'status' => 'registered',
        ]);

        $this->actingAs($this->director)
            ->post(route('academy.candidates.add-note', $candidate->id), ['note' => 'tarde demais'])
            ->assertForbidden();
    }

    // ---- FINAL FORMANDO CONVERSION (reserved) ------------------------------

    public function test_director_cannot_do_the_final_formando_conversion(): void
    {
        $candidate = $this->makeCandidate(['owner_id' => $this->director->id]);

        // Denied at the HTTP layer (the register route is admin-only middleware,
        // which redirects the director away) and the candidate is not converted.
        $response = $this->actingAs($this->director)
            ->post(route('academy.candidates.register', $candidate->id));
        $this->assertContains($response->status(), [302, 403]);

        $this->assertEquals('pending', $candidate->fresh()->status);
        $this->assertNull($candidate->fresh()->trainee);

        // And the policy itself denies the director but allows the managers —
        // this is the candidato → formando boundary (LF-100083).
        $this->assertFalse(Gate::forUser($this->director)->allows('register', $candidate));
        $this->assertTrue(Gate::forUser($this->academyDirector)->allows('register', $candidate));
        $this->assertTrue(Gate::forUser($this->ceo)->allows('register', $candidate));
    }

    public function test_academy_director_still_owns_reject_and_delete(): void
    {
        $candidate = $this->makeCandidate(['owner_id' => $this->director->id]);

        // Reject (a manager-only action) succeeds for the Academia.
        $this->actingAs($this->academyDirector)
            ->post(route('academy.candidates.reject', $candidate->id))
            ->assertRedirect();

        $this->assertEquals('rejected', $candidate->fresh()->status);

        // The director cannot reject or delete — denied at HTTP and by the policy.
        $another = $this->makeCandidate([
            'owner_id' => $this->director->id,
            'email' => 'outro.candidato@gmail.com',
        ]);
        $rejectResponse = $this->actingAs($this->director)
            ->post(route('academy.candidates.reject', $another->id));
        $this->assertContains($rejectResponse->status(), [302, 403]);
        $this->assertEquals('pending', $another->fresh()->status);

        $this->assertFalse(Gate::forUser($this->director)->allows('reject', $another));
        $this->assertFalse(Gate::forUser($this->director)->allows('delete', $another));
        $this->assertTrue(Gate::forUser($this->academyDirector)->allows('delete', $another));
    }

    // ---- SCOPE BYPASS: the sibling academy-documents route ------------------

    /**
     * A candidate's identity documents (CC, certidão de registo criminal…) carry
     * academy_specific = true, so they are ALSO reachable through
     * AcademyDocumentsController::view/download. That controller treats
     * Coordinator/NationalCoordinator/OperationsDirector/AdministrativeCoordinator
     * as "top management" who see every academy_specific document — which would
     * hand any of those director-tier roles a policy-free read of ANY candidate's
     * certidão de registo criminal by enumerating document ids, defeating the
     * scoped viewDocuments ability. The candidate route must exclude candidate_id
     * so these docs are served ONLY through the scoped documents.view path.
     */
    public function test_candidate_docs_are_not_readable_through_the_academy_documents_route(): void
    {
        $coordinator = $this->userWithRole('Coordinator'); // out of scope, no link to candidate
        $candidate = $this->makeCandidate(['owner_id' => $this->director->id]);

        $this->actingAs($this->director)
            ->post(route('academy.candidates.upload-document', $candidate->id), [
                'file' => UploadedFile::fake()->create('certidao.pdf', 100, 'application/pdf'),
                'document_type' => 'certidao_criminal',
            ])
            ->assertRedirect();

        $document = Document::where('candidate_id', $candidate->id)->first();
        $this->assertNotNull($document);

        // The scoped path already denies an unrelated director-tier user.
        $this->actingAs($coordinator)
            ->get(route('documents.view', $document->id))
            ->assertForbidden();

        // The academy-documents path must NOT be a back door: a candidate doc is
        // not an academy training document and must 404 here regardless of role.
        // (JSON requests so the framework returns the bare 404 status rather than
        // rendering the Inertia Private404 page, which needs a built Vite manifest
        // the test environment does not have.)
        $this->actingAs($coordinator)
            ->getJson(route('academy.documents.view', $document->id))
            ->assertNotFound();

        $this->actingAs($coordinator)
            ->getJson(route('academy.documents.download', $document->id))
            ->assertNotFound();
    }
}
