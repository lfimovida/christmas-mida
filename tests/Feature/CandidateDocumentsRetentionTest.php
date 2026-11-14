<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyTrainee;
use App\Models\CandidateNote;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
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

    /** Por omissão parado há 400 dias (a purga exige o candidato parado a janela inteira). */
    private function candidate(string $status, int $idleDays = 400, string $stage = 'novo'): AcademyCandidate
    {
        static $n = 0;
        $n++;

        $candidate = AcademyCandidate::forceCreate([
            'nome_completo' => "Candidato {$n}",
            'email' => "candidato{$n}@example.com",
            'contacto' => '910000000',
            'cargo_pretendido' => 'Consultor',
            'status' => $status,
            'recruitment_stage' => $stage,
        ]);
        AcademyCandidate::whereKey($candidate->id)->toBase()->update(['updated_at' => now()->subDays($idleDays)]);

        return $candidate->fresh();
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

        // Every log line of the run, raw (no json_encode: it escapes the
        // slashes of the path and a path check on it is always green).
        $logged = [];
        Log::listen(function (MessageLogged $e) use (&$logged) {
            $logged[] = $e;
        });

        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        $this->assertNotNull(Document::find($doc->id));
        $this->assertNotEmpty($logged, 'nenhuma linha de log');
        $warnedWithId = false;
        foreach ($logged as $e) {
            $flat = $e->message.' '.var_export($e->context, true);
            $this->assertStringNotContainsString($doc->path, $flat, "o caminho do ficheiro foi para o log: {$e->message}");
            $this->assertStringNotContainsString(basename($doc->path), $flat, "o nome do ficheiro foi para o log: {$e->message}");
            $this->assertStringNotContainsString($candidate->nome_completo, $flat, "o nome do candidato foi para o log: {$e->message}");
            $warnedWithId = $warnedWithId || ($e->level === 'warning' && ($e->context['document_id'] ?? null) === $doc->id);
        }
        $this->assertTrue($warnedWithId, 'nenhum aviso com o id do documento');
    }

    public function test_the_window_boundary_is_the_180th_day(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $candidate = $this->candidate('rejected');
        $day179 = $this->document($candidate, 'cc', 179);
        $day180 = $this->document($candidate, 'cc_verso', 180);

        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        $this->assertKept($day179);
        $this->assertGone($day180);
    }

    public function test_a_pending_candidate_still_moving_in_the_funnel_keeps_old_documents(): void
    {
        // Etapa mudada há pouco (updated_at recente): ainda em curso.
        $moved = $this->candidate('pending', 5, 'documentacao');
        $movedCc = $this->document($moved, 'cc', 400);

        // Parado há muito, mas com uma nota recente (cada mudança de etapa escreve uma).
        $noted = $this->candidate('pending', 400, 'pronto');
        CandidateNote::forceCreate(['candidate_id' => $noted->id, 'user_id' => User::factory()->create()->id, 'note' => 'Etapa de recrutamento alterada de "documentacao" para "pronto".']);
        $notedCc = $this->document($noted, 'cc', 400);

        // Parado a janela inteira na mesma etapa: sai.
        $idle = $this->candidate('pending', 181, 'documentacao');
        $idleCc = $this->document($idle, 'cc', 400);

        // Recusado há pouco: a janela conta da recusa, não do envio.
        $justRejected = $this->candidate('rejected', 3);
        $justRejectedCc = $this->document($justRejected, 'cc', 400);

        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        $this->assertKept($movedCc);
        $this->assertKept($notedCc);
        $this->assertKept($justRejectedCc);
        $this->assertGone($idleCc);
    }

    public function test_a_candidate_document_that_also_belongs_to_another_record_stays(): void
    {
        $candidate = $this->candidate('rejected');
        $kept = [];
        foreach (\App\Console\Commands\PurgeCandidateCvs::OTHER_PARENTS as $column) {
            $doc = $this->document($candidate, "cc-{$column}", 400);
            // Sem FK checks: só o valor da coluna interessa ao filtro.
            \Illuminate\Support\Facades\Schema::withoutForeignKeyConstraints(
                fn () => Document::whereKey($doc->id)->toBase()->update([$column => 999999])
            );
            $kept[] = $doc;
        }
        $alone = $this->document($candidate, 'cc', 400);

        $this->artisan('academy:purge-candidate-cvs')->assertSuccessful();

        foreach ($kept as $doc) {
            $this->assertKept($doc);
        }
        $this->assertGone($alone);
    }
}
