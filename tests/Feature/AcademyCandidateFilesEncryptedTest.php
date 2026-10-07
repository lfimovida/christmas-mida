<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100129 — os ficheiros dos candidatos (CC, certidão criminal, IBAN) ficam
 * cifrados em repouso; abrem/descarregam desencriptados para quem tem acesso e
 * as linhas antigas (em claro, encrypted=false) continuam a abrir (read-both).
 */
class AcademyCandidateFilesEncryptedTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\nCartao de Cidadao 123456789 PT50003506517777666655554\n%%EOF";

    private User $director;
    private AcademyCandidate $candidate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('private');
        Storage::fake('public');

        Role::findOrCreate('AcademyDirector', 'web');
        $this->director = User::factory()->create();
        $this->director->assignRole('AcademyDirector');

        $this->candidate = AcademyCandidate::create([
            'nome_completo' => 'Carla Candidata',
            'email' => 'carla@example.test',
            'contacto' => '910000000',
            'cargo_pretendido' => 'Consultor',
        ]);
    }

    private function upload(string $type = 'cc_frente'): Document
    {
        $this->actingAs($this->director)
            ->post(route('academy.candidates.upload-document', $this->candidate->id), [
                'file' => UploadedFile::fake()->createWithContent('cc.pdf', self::PDF),
                'document_type' => $type,
            ])
            ->assertSessionHasNoErrors();

        return Document::where('candidate_id', $this->candidate->id)->where('document_type', $type)->firstOrFail();
    }

    public function test_upload_stores_ciphertext_not_the_original_bytes(): void
    {
        $doc = $this->upload();

        $this->assertTrue((bool) $doc->encrypted);
        $onDisk = Storage::disk('private')->get($doc->path);
        $this->assertNotSame(self::PDF, $onDisk);
        $this->assertStringNotContainsString('Cartao de Cidadao', $onDisk);
        $this->assertStringNotContainsString('%PDF', $onDisk);
    }

    public function test_view_and_download_return_the_original_bytes(): void
    {
        $doc = $this->upload();

        $view = $this->actingAs($this->director)->get(route('documents.view', $doc->id));
        $view->assertOk();
        $this->assertSame(self::PDF, $view->streamedContent());

        $download = $this->actingAs($this->director)->get(route('documents.download', $doc->id));
        $download->assertOk();
        $this->assertSame(self::PDF, $download->streamedContent());
    }

    public function test_existing_clear_file_is_still_readable(): void
    {
        $path = 'academy/candidates/' . $this->candidate->id . '/legacy.pdf';
        Storage::disk('private')->put($path, self::PDF);
        $doc = Document::create([
            'name' => 'legacy.pdf', 'path' => $path, 'size' => strlen(self::PDF), 'url' => null,
            'is_public' => false, 'academy_specific' => true, 'document_type' => 'cc_verso',
            'candidate_id' => $this->candidate->id, 'created_by' => $this->director->id,
        ]);
        $this->assertFalse((bool) $doc->fresh()->encrypted);

        $res = $this->actingAs($this->director)->get(route('documents.view', $doc->id));
        $res->assertOk();
        $this->assertSame(self::PDF, file_get_contents($res->baseResponse->getFile()->getPathname()));
    }

    public function test_replacing_a_document_removes_the_old_encrypted_file(): void
    {
        $first = $this->upload();
        $second = $this->upload();

        $this->assertNotSame($first->path, $second->path);
        Storage::disk('private')->assertMissing($first->path);
        Storage::disk('private')->assertExists($second->path);
    }

    /** Replacing an encrypted candidate file through a library route must be refused, file untouched, view still 200. */
    private function assertReplacementRefused(string $method, string $url, User $actor, Document $doc): void
    {
        $before = Storage::disk('private')->get($doc->path);

        $this->actingAs($actor)->call($method, $url, ['name' => 'x'], [], [
            'file' => UploadedFile::fake()->createWithContent('evil.pdf', '%PDF-1.4 clear replacement'),
        ])->assertNotFound();

        $this->assertSame($before, Storage::disk('private')->get($doc->fresh()->path));
        $this->assertSame($doc->path, $doc->fresh()->path);
        $view = $this->actingAs($this->director)->get(route('documents.view', $doc->id));
        $view->assertOk();
        $this->assertSame(self::PDF, $view->streamedContent());
    }

    public function test_admin_documents_update_refuses_a_candidate_file(): void
    {
        Role::findOrCreate('SuperAdmin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('SuperAdmin');
        $doc = $this->upload();

        $this->assertReplacementRefused('PATCH', route('documents.update', $doc->id), $admin, $doc);
        $this->actingAs($admin)->get(route('documents.edit', $doc->id))->assertNotFound();
    }

    public function test_academy_documents_update_refuses_a_candidate_file(): void
    {
        $doc = $this->upload();
        $doc->update(['academy_specific' => true]);

        $this->assertReplacementRefused('PUT', route('academy.documents.update', $doc->id), $this->director, $doc);
        $this->actingAs($this->director)->get(route('academy.documents.edit', $doc->id))->assertNotFound();
    }
}
