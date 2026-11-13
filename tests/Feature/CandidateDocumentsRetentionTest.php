<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyTrainee;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/**
 * LF-100803 — a purga do recrutamento só apagava o CURRÍCULO de um candidato
 * que não avançou. A cópia do CC (frente/verso) e as certidões ficavam no
 * disco para sempre. Agora vale para todos os documentos do candidato, com a
 * mesma janela e as mesmas guardas; os candidatos convertidos (com formando)
 * ficam como hoje.
 */
class CandidateDocumentsRetentionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        Storage::fake('public');
        config(['academy.candidate_cv_retention_days' => 180]);
    }

    private function candidate(string $status): AcademyCandidate
    {
        static $n = 0;
        $n++;

        return AcademyCandidate::forceCreate([
            'nome_completo' => "Candidato {$n}",
            'email' => "candidato{$n}@example.com",
            'contacto' => '910000000',
            'cargo_pretendido' => 'Consultor',
            'status' => $status,
        ]);
    }

    private function document(AcademyCandidate $candidate, string $type, int $daysAgo): Document
    {
        $path = "candidates/{$candidate->id}/{$type}-".uniqid().'.pdf';
        Storage::disk('private')->put($path, 'bytes');

        $doc = Document::forceCreate([
            'candidate_id' => $candidate->id,
            'document_type' => $type,
            'name' => "{$type}.pdf",
            'path' => $path,
        ]);
        $doc->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        return $doc;
    }

    private function assertGone(Document $doc): void
    {
        $this->assertNull(Document::find($doc->id), "documento {$doc->document_type} devia ter sido apagado");
        Storage::disk('private')->assertMissing($doc->path);
    }

    private function assertKept(Document $doc): void
    {
        $this->assertNotNull(Document::find($doc->id), "documento {$doc->document_type} devia ficar");
        Storage::disk('private')->assertExists($doc->path);
    }

    public function test_the_id_card_and_certificates_of_a_rejected_candidate_are_purged_after_the_window(): void
    {
        $rejected = $this->candidate('rejected');
        $ccFront = $this->document($rejected, 'cc', 200);
        $ccBack = $this->document($rejected, 'cc_verso', 200);
        $cert = $this->document($rejected, 'certidao', 190);
        $pending = $this->candidate('pending');
        $pendingCc = $this->document($pending, 'cc', 181);

        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        foreach ([$ccFront, $ccBack, $cert, $pendingCc] as $doc) {
            $this->assertGone($doc);
        }
        // O candidato fica (é outro registo no inventário RGPD).
        $this->assertNotNull(AcademyCandidate::find($rejected->id));
        $this->assertNotNull(AcademyCandidate::find($pending->id));
    }

    public function test_documents_inside_the_window_stay(): void
    {
        $pending = $this->candidate('pending');
        $recent = $this->document($pending, 'cc', 10);

        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        $this->assertKept($recent);
    }

    public function test_a_candidate_who_advanced_or_has_a_trainee_keeps_every_document(): void
    {
        $registered = $this->candidate('registered');
        $kept = [$this->document($registered, 'cc', 400), $this->document($registered, 'certidao', 400)];

        // Estado fora de passo com o formando: o formando é o que conta.
        $converted = $this->candidate('pending');
        AcademyTrainee::create([
            'candidate_id' => $converted->id,
            'user_id' => User::factory()->create()->id,
            'registration_date' => now(),
            'status' => 'registered',
        ]);
        $kept[] = $this->document($converted, 'cc', 400);

        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        foreach ($kept as $doc) {
            $this->assertKept($doc);
        }
    }

    public function test_documents_of_other_records_are_never_touched(): void
    {
        $path = 'proposals/1/cc.pdf';
        Storage::disk('private')->put($path, 'bytes');
        $other = Document::forceCreate(['document_type' => 'cc', 'name' => 'cc.pdf', 'path' => $path]);
        $other->forceFill(['created_at' => now()->subDays(900)])->save();

        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        $this->assertKept($other);
    }

    public function test_dry_run_and_an_invalid_window_delete_nothing(): void
    {
        $doc = $this->document($this->candidate('rejected'), 'cc', 400);

        $this->artisan('academy:purge-candidate-cvs', ['--dry-run' => true])->assertSuccessful();
        $this->assertKept($doc);

        config(['academy.candidate_cv_retention_days' => 0]);
        $this->artisan('academy:purge-candidate-cvs')->assertFailed();
        $this->assertKept($doc);
    }

    public function test_a_failed_disk_delete_keeps_the_row_and_logs_only_the_id(): void
    {
        $candidate = $this->candidate('rejected');
        $doc = $this->document($candidate, 'cc', 400);

        $disk = Mockery::mock(Storage::disk('private'))->makePartial();
        $disk->shouldReceive('delete')->andReturn(false);
        Storage::set('private', $disk);

        Log::spy();
        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        $this->assertNotNull(Document::find($doc->id));
        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context = []) use ($doc, $candidate) {
            $flat = $message.json_encode($context);

            return ($context['document_id'] ?? null) === $doc->id
                && ! str_contains($flat, $candidate->nome_completo)
                && ! str_contains($flat, $doc->path);
        })->once();
    }
}
