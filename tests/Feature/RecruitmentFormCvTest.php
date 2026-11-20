<?php

namespace Tests\Feature;

use App\Http\Controllers\RecrutamentoController;
use App\Models\AcademyCandidate;
use App\Models\AcademyTrainee;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-319 — o formulário público de recrutamento pede a localidade e o currículo.
 *
 * O currículo chega por uma rota PÚBLICA: guarda-se como os outros documentos do
 * candidato (disco privado, cifrado, nome aleatório), só entra PDF/DOC/DOCX cujo
 * conteúdo bate com a extensão, só o lê quem já vê os documentos do candidato, e
 * é apagado ao fim da janela de retenção se a candidatura não avançar.
 */
class RecruitmentFormCvTest extends TestCase
{
    use RefreshDatabase;

    private const PDF_BYTES = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();

        // recrutamento.store valida o email com `dns`.
        if (!checkdnsrr('gmail.com', 'MX')) {
            $this->markTestSkipped('recrutamento.store validates email with `dns`, and DNS is not resolving here.');
        }

        foreach (['CEO', 'AcademyDirector', 'Consultant', 'Trainee'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        Storage::fake('private');
        Storage::fake('public');

        // Several submissions per test come from the same IP; the limiter has its own tests.
        config([
            'academy.recruitment_form_per_ip_per_hour' => 1000,
            'academy.recruitment_form_per_email_per_day' => 1000,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'nomeCompleto' => 'Ana Candidata',
            'email' => 'ana.candidata@gmail.com',
            'contacto' => '+351912345678',
            'localidade' => 'Viseu',
            'curriculo' => $this->pdf(),
        ], $overrides);
    }

    private function pdf(string $clientName = 'CV Ana Candidata.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($clientName, self::PDF_BYTES);
    }

    private function docx(string $clientName = 'cv.docx', bool $word = true, bool $docPropsFirst = false): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cv');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        if ($docPropsFirst) {
            // docProps/ first and a bare content-types part: libmagic then
            // reports only application/zip, though Word opens it.
            $zip->addFromString('docProps/app.xml', '<?xml version="1.0"?><Properties/>');
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types/>');
            $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document/>');
            $zip->close();

            // A real UploadedFile, not fake(): the fake guesses its extension
            // from the NAME, which would hide the .zip this case is about.
            return new UploadedFile($tmp, $clientName, null, null, true);
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships/>');
        $zip->addFromString($word ? 'word/document.xml' : 'other/file.xml', '<?xml version="1.0"?><w:document/>');
        $zip->close();

        return UploadedFile::fake()->createWithContent($clientName, file_get_contents($tmp));
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function submit(array $overrides = [])
    {
        return $this->post(route('recrutamento.store'), $this->payload($overrides));
    }

    private function cvOf(AcademyCandidate $candidate): ?Document
    {
        return Document::where('candidate_id', $candidate->id)
            ->where('document_type', RecrutamentoController::CV_DOCUMENT_TYPE)
            ->first();
    }

    // ---- Envio ---------------------------------------------------------------

    public function test_localidade_and_cv_are_stored_private_encrypted_and_under_a_random_name(): void
    {
        $this->submit()->assertSessionHasNoErrors()->assertRedirect(route('recrutamento'));

        $candidate = AcademyCandidate::where('email', 'ana.candidata@gmail.com')->firstOrFail();
        $this->assertSame('Viseu', $candidate->localidade);

        $cv = $this->cvOf($candidate);
        $this->assertNotNull($cv, 'The CV did not create a candidate document.');
        $this->assertTrue((bool) $cv->encrypted);
        $this->assertFalse((bool) $cv->is_public);
        $this->assertNull($cv->url);
        $this->assertSame('Currículo.pdf', $cv->name);

        // Random name, never the client's.
        $this->assertStringStartsWith('academy/candidates/' . $candidate->id . '/', $cv->path);
        $this->assertStringNotContainsString('Ana', $cv->path);
        $this->assertMatchesRegularExpression('#/[A-Za-z0-9]{40}\.pdf$#', $cv->path);

        Storage::disk('private')->assertExists($cv->path);
        Storage::disk('public')->assertMissing($cv->path);
        $onDisk = Storage::disk('private')->get($cv->path);
        $this->assertStringNotContainsString('%PDF', $onDisk, 'The CV is stored in clear.');
        $this->assertSame(self::PDF_BYTES, Crypt::decrypt($onDisk));
    }

    public function test_a_real_docx_is_accepted_even_when_reported_as_a_zip(): void
    {
        $this->submit(['curriculo' => $this->docx()])->assertSessionHasNoErrors();

        $cv = $this->cvOf(AcademyCandidate::firstOrFail());
        $this->assertNotNull($cv);
        $this->assertStringEndsWith('.docx', $cv->path);
    }

    public function test_a_docx_that_finfo_sees_as_a_zip_is_stored_and_named_as_docx(): void
    {
        $file = $this->docx(docPropsFirst: true);
        $this->assertSame('application/zip', (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()), 'Fixture no longer reproduces the zip case.');

        $this->submit(['curriculo' => $file])->assertSessionHasNoErrors();

        $cv = $this->cvOf(AcademyCandidate::firstOrFail());
        $this->assertStringEndsWith('.docx', $cv->path);
        $this->assertSame('Currículo.docx', $cv->name);
    }

    public function test_localidade_and_cv_are_required(): void
    {
        $this->submit(['localidade' => '', 'curriculo' => null])
            ->assertSessionHasErrors(['localidade', 'curriculo']);

        $this->assertSame(0, AcademyCandidate::count());
    }

    #[DataProvider('rejectedFiles')]
    public function test_files_whose_type_or_content_is_not_a_cv_are_rejected(string $name, string $content): void
    {
        $this->submit(['curriculo' => UploadedFile::fake()->createWithContent($name, $content)])
            ->assertSessionHasErrors('curriculo');

        $this->assertSame(0, AcademyCandidate::count());
        $this->assertSame(0, Document::count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public static function rejectedFiles(): array
    {
        return [
            'script named .pdf' => ['cv.pdf', "<?php echo 'x'; ?>"],
            'html named .pdf' => ['cv.pdf', '<html><body><script>alert(1)</script></body></html>'],
            'real pdf named .html' => ['cv.html', self::PDF_BYTES],
            'image' => ['cv.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/5+hHgAHggJ/PchI7wAAAABJRU5ErkJggg==')],
            'pdf named .docx' => ['cv.docx', self::PDF_BYTES],
        ];
    }

    public function test_a_zip_that_is_not_a_word_document_is_rejected_as_docx(): void
    {
        $this->submit(['curriculo' => $this->docx('cv.docx', word: false)])->assertSessionHasErrors('curriculo');

        $this->assertSame(0, AcademyCandidate::count());
    }

    public function test_a_cv_over_the_size_limit_is_rejected(): void
    {
        $big = UploadedFile::fake()->createWithContent(
            'cv.pdf',
            self::PDF_BYTES . str_repeat('0', (RecrutamentoController::CV_MAX_KB + 1) * 1024)
        );

        $this->submit(['curriculo' => $big])->assertSessionHasErrors('curriculo');
        $this->assertSame(0, AcademyCandidate::count());
    }

    public function test_a_failure_after_the_file_landed_leaves_neither_rows_nor_bytes(): void
    {
        Document::creating(function () {
            throw new \RuntimeException('simulated failure');
        });

        $this->submit()->assertSessionHasErrors('email');

        $this->assertSame(0, AcademyCandidate::count());
        $this->assertSame([], Storage::disk('private')->allFiles(), 'An orphan CV file stayed on the private disk.');
    }

    public function test_the_staff_email_carries_the_localidade_but_never_the_file(): void
    {
        $html = view('emails.notifications.recruitment-form-submitted', [
            'data' => ['nomeCompleto' => 'Ana', 'email' => 'ana@example.com', 'contacto' => '910000000', 'localidade' => 'Viseu', 'curriculo_recebido' => true],
        ])->render();

        $this->assertStringContainsString('Viseu', $html);
        $this->assertStringContainsString('disponível na ficha do candidato', $html);
    }

    public function test_the_page_announces_the_configured_limit_and_retention(): void
    {
        config(['academy.candidate_cv_retention_days' => 90]);

        $this->get(route('recrutamento'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Recrutamento')
                ->where('cvMaxMb', 5)
                ->where('cvRetentionDays', 90));
    }

    // ---- Limite do formulário ------------------------------------------------

    public function test_the_ip_limit_counts_every_submission(): void
    {
        // app.debug off as in production: with debug on, the error handler
        // never turned the limiter's answer into a 500, so the bug was invisible.
        config(['academy.recruitment_form_per_ip_per_hour' => 3, 'app.debug' => false]);

        // Invalid ones count too: this limit is what protects the disk.
        $this->submit(['email' => 'ip.limit.1@gmail.com', 'localidade' => ''])->assertSessionHasErrors('localidade');
        $this->submit(['email' => 'ip.limit.2@gmail.com'])->assertSessionHasNoErrors();
        $this->submit(['email' => 'ip.limit.3@gmail.com'])->assertSessionHasNoErrors();

        // A redirect back to the form, not a 500 page (LF-100683: the error
        // handler turned the limiter's HttpResponseException into a 500 and the
        // session assertion alone did not see it).
        $this->submit(['email' => 'ip.limit.4@gmail.com'])->assertRedirect()->assertSessionHasErrors('email');

        $this->assertSame(2, AcademyCandidate::count());
        $this->assertCount(2, Storage::disk('private')->allFiles());
    }

    public function test_the_email_allowance_is_three_stored_candidacies_a_day_from_any_ip(): void
    {
        config(['academy.recruitment_form_per_email_per_day' => 3]);

        foreach (range(1, 3) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
                ->submit(['email' => 'Same.Person@gmail.com'])->assertSessionHasNoErrors();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->submit(['email' => 'same.person@gmail.com'])
            ->assertSessionHasErrors(['email' => 'Recebemos várias candidaturas num curto espaço de tempo. Por favor, tente novamente mais tarde.']);

        $this->assertSame(3, AcademyCandidate::count());
        $this->assertCount(3, Storage::disk('private')->allFiles());
    }

    public function test_invalid_submissions_do_not_spend_the_email_allowance(): void
    {
        config(['academy.recruitment_form_per_email_per_day' => 3]);

        // Someone who knows the address sends junk with it: the candidate is not locked out.
        foreach (range(1, 5) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.1.{$i}"])
                ->submit(['email' => 'victim@gmail.com', 'curriculo' => UploadedFile::fake()->createWithContent('cv.pdf', 'not a pdf')])
                ->assertSessionHasErrors('curriculo');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.99'])
            ->submit(['email' => 'victim@gmail.com'])->assertSessionHasNoErrors();

        $this->assertSame(1, AcademyCandidate::count());
    }

    // ---- Leitura -------------------------------------------------------------

    public function test_only_roles_that_see_candidate_documents_can_download_the_cv(): void
    {
        $this->submit()->assertSessionHasNoErrors();
        $cv = $this->cvOf(AcademyCandidate::firstOrFail());

        foreach (['CEO', 'AcademyDirector'] as $role) {
            $response = $this->actingAs($this->userWithRole($role))->get(route('documents.download', $cv->id));
            $response->assertOk();
            $this->assertSame(self::PDF_BYTES, $response->streamedContent() ?: $response->getContent(), "{$role} did not get the decrypted CV.");
        }

        $this->actingAs($this->userWithRole('Consultant'))
            ->get(route('documents.download', $cv->id))
            ->assertForbidden();

        $this->actingAs($this->userWithRole('Trainee'))
            ->get(route('academy.trainee.documents.download', $cv->id))
            ->assertForbidden();
    }

    public function test_guests_cannot_download_the_cv(): void
    {
        $this->submit()->assertSessionHasNoErrors();
        $cv = $this->cvOf(AcademyCandidate::firstOrFail());

        auth()->logout();
        $this->get(route('documents.download', $cv->id))->assertRedirect();
    }

    // ---- Retenção ------------------------------------------------------------

    private function candidateWithCv(string $status, int $daysAgo): array
    {
        $this->submit(['email' => "cand.{$status}.{$daysAgo}@gmail.com"])->assertSessionHasNoErrors();
        $candidate = AcademyCandidate::where('email', "cand.{$status}.{$daysAgo}@gmail.com")->firstOrFail();
        $candidate->forceFill(['status' => $status])->save();
        $cv = $this->cvOf($candidate);
        $cv->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        // LF-100803: the sweep also needs the candidate idle for the window;
        // here nothing happened to them since the CV arrived.
        AcademyCandidate::whereKey($candidate->id)->toBase()->update(['updated_at' => now()->subDays($daysAgo)]);

        return [$candidate, $cv];
    }

    public function test_the_sweep_purges_old_cvs_of_candidates_who_were_not_registered(): void
    {
        config(['academy.candidate_cv_retention_days' => 180]);

        [, $oldPending] = $this->candidateWithCv('pending', 200);
        [, $oldRejected] = $this->candidateWithCv('rejected', 181);
        [, $recentPending] = $this->candidateWithCv('pending', 10);
        [, $oldRegistered] = $this->candidateWithCv('registered', 400);
        [, $oldInTraining] = $this->candidateWithCv('in_training', 200);
        [, $oldCompleted] = $this->candidateWithCv('completed', 200);

        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        foreach ([$oldPending, $oldRejected] as $cv) {
            $this->assertNull(Document::find($cv->id));
            Storage::disk('private')->assertMissing($cv->path);
        }
        foreach ([$recentPending, $oldRegistered, $oldInTraining, $oldCompleted] as $cv) {
            $this->assertNotNull(Document::find($cv->id));
            Storage::disk('private')->assertExists($cv->path);
        }

        // The candidate record itself stays.
        $this->assertSame(6, AcademyCandidate::count());
    }

    /**
     * LF-100934 (audit round 6, V4): when the disk refuses to delete the file,
     * the document row stays, so the next run finds the file and retries.
     * Deleting the row would orphan a candidate's CV on disk for good.
     */
    public function test_a_cv_whose_file_cannot_be_deleted_keeps_its_row_for_the_next_run(): void
    {
        config(['academy.candidate_cv_retention_days' => 180]);
        [, $cv] = $this->candidateWithCv('pending', 200);

        $refusing = \Mockery::mock(Storage::disk('private'))->makePartial();
        $refusing->shouldReceive('delete')->andReturn(false);
        Storage::set('private', $refusing);

        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        $this->assertNotNull(Document::find($cv->id), 'The row must stay while the file is still on disk');
        Storage::disk('private')->assertExists($cv->path);
    }

    public function test_the_sweep_keeps_the_cv_of_a_pending_candidate_who_has_a_trainee(): void
    {
        config(['academy.candidate_cv_retention_days' => 180]);

        // Status out of step with the trainee row: the trainee is what counts.
        [$candidate, $cv] = $this->candidateWithCv('pending', 200);
        AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => User::factory()->create()->id,
            'registration_date' => now(),
            'status' => 'registered',
        ]);

        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        $this->assertNotNull(Document::find($cv->id));
        Storage::disk('private')->assertExists($cv->path);
    }

    public function test_the_sweep_dry_run_deletes_nothing(): void
    {
        [, $cv] = $this->candidateWithCv('pending', 400);

        $this->artisan('academy:purge-candidate-cvs', ['--dry-run' => true])->assertSuccessful();

        $this->assertNotNull(Document::find($cv->id));
        Storage::disk('private')->assertExists($cv->path);
    }

    public function test_the_sweep_refuses_an_invalid_window(): void
    {
        [, $cv] = $this->candidateWithCv('pending', 400);
        config(['academy.candidate_cv_retention_days' => 0]);

        $this->artisan('academy:purge-candidate-cvs')->assertFailed();

        $this->assertNotNull(Document::find($cv->id));
    }

    public function test_deleting_a_candidate_removes_its_files_from_disk(): void
    {
        [$candidate, $cv] = $this->candidateWithCv('pending', 1);

        $candidate->delete();

        $this->assertNull(Document::find($cv->id));
        Storage::disk('private')->assertMissing($cv->path);
    }

    // -- LF-100861: rules no test pinned (audit round 2, mutants on main a824dfb6b) --

    /** Mutant C5 (row deleted although the bytes stayed): a CV the disk refuses to delete keeps its row, which is how the next run finds it. */
    public function test_lf100861_a_cv_the_disk_refuses_to_delete_keeps_its_row(): void
    {
        config(['academy.candidate_cv_retention_days' => 180]);
        [, $cv] = $this->candidateWithCv('pending', 200);

        $disk = \Mockery::mock(Storage::disk('private'));
        $disk->shouldReceive('delete')->andReturn(false);
        Storage::set('private', $disk);

        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        $this->assertNotNull(Document::find($cv->id));
    }

    /**
     * Mutant C7 of LF-100861 pinned the old CV-only filter. LF-100803 (André 17/11)
     * replaced that rule: the sweep takes EVERY document of a candidate who never
     * advanced (CC, certidões, CV), so the other file goes too.
     */
    public function test_lf100803_the_sweep_takes_every_document_of_a_never_advanced_candidate(): void
    {
        config(['academy.candidate_cv_retention_days' => 180]);
        [, $cv] = $this->candidateWithCv('rejected', 200);
        Storage::disk('private')->put('candidates/outro-documento.pdf', 'x');
        $other = $cv->replicate();
        $other->forceFill(['document_type' => 'outro', 'path' => 'candidates/outro-documento.pdf'])->save();
        $other->forceFill(['created_at' => now()->subDays(200)])->save();

        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        $this->assertNull(Document::find($cv->id));
        $this->assertNull(Document::find($other->id));
        Storage::disk('private')->assertMissing('candidates/outro-documento.pdf');
    }
}
