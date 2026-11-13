<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyTrainee;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * LF-100203 — a document row that goes by a database cascade leaves its file on
 * disk with nothing pointing at it. Three pieces:
 *  - a deleted trainee takes its documents' files (the one parent whose
 *    delete path did not);
 *  - `documents:orphan-files` lists (never deletes) files no row points at;
 *  - a guard: every parent whose delete cascades onto `documents` is on a
 *    reviewed list saying where its files are removed, so a new one is seen.
 */
class DocumentOrphanFilesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Parent of a `documents` ON DELETE CASCADE key → where the files go
     * before the rows do (origin/main 088133572). A new CASCADE parent turns
     * the guard red until someone adds it here with its answer.
     */
    private const REVIEWED_CASCADE_PARENTS = [
        'proposals' => 'Eliminar Processo: DocumentStorageService::deleteDocumentsOrFail(Document::ofProcess()) before the delete (ProcessManagementController, ProposalsController)',
        'account_holders' => 'same process delete (ofProcess covers holder-only rows) + SecondHolderService removes the 2nd holder\'s documents first',
        'policyholders' => 'insurance process delete removes ofProcess documents before the policyholder (holder-only rows: 0 in prod 13/11)',
        'insured_people' => 'same as policyholders',
        'commissions' => 'only CommissionToDBConverter deletes commissions, and never a month with a receipt (CommissionMonthLock, LF-100421)',
        'salary_payments' => 'no delete path in the app (0 such documents in prod 13/11)',
        'academy_candidates' => 'AcademyCandidate::deleting removes the files (LF-319)',
        'academy_trainees' => 'AcademyTrainee::deleting removes the files (LF-100203)',
        'houses' => 'HouseController::destroy removes the files and both folders',
    ];

    public function test_every_cascade_parent_of_documents_is_reviewed(): void
    {
        $parents = DB::table('information_schema.KEY_COLUMN_USAGE as k')
            ->join('information_schema.REFERENTIAL_CONSTRAINTS as r', function ($j) {
                $j->on('r.CONSTRAINT_SCHEMA', '=', 'k.CONSTRAINT_SCHEMA')->on('r.CONSTRAINT_NAME', '=', 'k.CONSTRAINT_NAME');
            })
            ->where('k.TABLE_SCHEMA', DB::getDatabaseName())
            ->where('k.TABLE_NAME', 'documents')
            ->where('r.DELETE_RULE', 'CASCADE')
            ->distinct()
            ->orderBy('k.REFERENCED_TABLE_NAME')
            ->pluck('k.REFERENCED_TABLE_NAME')
            ->all();

        $this->assertNotEmpty($parents);
        $reviewed = array_keys(self::REVIEWED_CASCADE_PARENTS);
        sort($reviewed);
        $this->assertSame($reviewed, $parents, 'A parent whose delete cascades onto documents must say where its files are removed.');
    }

    private function trainee(): AcademyTrainee
    {
        $user = User::factory()->create();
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

    public function test_deleting_a_trainee_removes_its_documents_files(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        $trainee = $this->trainee();
        Storage::disk('private')->put('academy/documents/cc-trainee.pdf', 'x');
        Storage::disk('public')->put('academy/documents/old-public.pdf', 'y');
        $a = Document::create(['name' => 'CC', 'path' => 'academy/documents/cc-trainee.pdf', 'trainee_id' => $trainee->id]);
        $b = Document::create(['name' => 'Antigo', 'path' => 'academy/documents/old-public.pdf', 'trainee_id' => $trainee->id]);
        Storage::disk('private')->put('academy/documents/someone-else.pdf', 'z');
        $other = Document::create(['name' => 'Outro', 'path' => 'academy/documents/someone-else.pdf', 'trainee_id' => $this->trainee()->id]);

        $trainee->delete();

        Storage::disk('private')->assertMissing('academy/documents/cc-trainee.pdf');
        Storage::disk('public')->assertMissing('academy/documents/old-public.pdf');
        $this->assertNull(Document::find($a->id));
        $this->assertNull(Document::find($b->id));
        // another trainee's document is untouched
        Storage::disk('private')->assertExists('academy/documents/someone-else.pdf');
        $this->assertNotNull(Document::find($other->id));
    }

    public function test_orphan_files_are_listed_and_nothing_is_deleted(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        Storage::disk('private')->put('documents/live.pdf', 'live');
        Storage::disk('private')->put('proposals/12/orphan.pdf', 'orphan!');
        Storage::disk('public')->put('documents/legacy-url.pdf', 'legacy');
        Storage::disk('public')->put('commissions/json-held.pdf', 'json');
        Storage::disk('private')->put('other-folder/not-scanned.pdf', 'n');
        Document::create(['name' => 'Vivo', 'path' => 'documents/live.pdf']);
        // a row predating LF-100089: only an absolute /storage URL
        Document::create(['name' => 'Antigo', 'path' => null, 'url' => 'https://lfimovida.pt/storage/documents/legacy-url.pdf']);
        // a path held inside a JSON value of some other path-like column
        Document::create(['name' => 'Json', 'path' => null, 'url' => json_encode(['files' => ['commissions/json-held.pdf']])]);

        $this->travel(2)->hours(); // past --min-age (60 min)
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('documents:orphan-files', ['--json' => true]));
        $out = json_decode(trim(\Illuminate\Support\Facades\Artisan::output()), true);

        $this->assertSame(1, $out['orphans']);
        $this->assertSame([['disk' => 'private', 'path' => 'proposals/12/orphan.pdf', 'bytes' => 7]], $out['files']);
        $this->assertSame([['disk' => 'private', 'directory' => 'proposals', 'files' => 1, 'bytes' => 7]], $out['summary']);
        foreach (['documents/live.pdf', 'proposals/12/orphan.pdf', 'other-folder/not-scanned.pdf'] as $path) {
            Storage::disk('private')->assertExists($path);
        }
        Storage::disk('public')->assertExists('documents/legacy-url.pdf');
    }

    public function test_console_output_says_nothing_was_deleted(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        Storage::disk('private')->put('academy/x/a.pdf', 'a');
        $this->travel(2)->hours();

        $this->artisan('documents:orphan-files')
            ->expectsOutputToContain('1 ficheiro(s) sem linha na base de dados, 0 KB. Nada foi apagado.')
            ->expectsOutputToContain('private: academy/x/a.pdf')
            ->assertSuccessful();
        Storage::disk('private')->assertExists('academy/x/a.pdf');
    }

    /** In-flight uploads write the file before the row commits: a young file is not listed (review #1124). */
    public function test_files_younger_than_min_age_are_not_listed(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        Storage::disk('private')->put('proposals/9/just-uploaded.pdf', 'new');

        \Illuminate\Support\Facades\Artisan::call('documents:orphan-files', ['--json' => true]);
        $young = json_decode(trim(\Illuminate\Support\Facades\Artisan::output()), true);
        $this->assertSame(0, $young['orphans']);
        $this->assertSame(1, $young['skipped_recent']);

        \Illuminate\Support\Facades\Artisan::call('documents:orphan-files', ['--json' => true, '--min-age' => 0]);
        $this->assertSame(1, json_decode(trim(\Illuminate\Support\Facades\Artisan::output()), true)['orphans']);
    }

    /** An old /storage URL with escaped characters still counts as the file it names (review #1124). */
    public function test_an_escaped_legacy_url_still_references_its_file(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        Storage::disk('public')->put('documents/Cartão Cidadão.pdf', 'cc');
        Document::create(['name' => 'CC antigo', 'path' => null, 'url' => 'https://lfimovida.pt/storage/documents/Cart%C3%A3o%20Cidad%C3%A3o.pdf']);
        $this->travel(2)->hours();

        \Illuminate\Support\Facades\Artisan::call('documents:orphan-files', ['--json' => true]);
        $this->assertSame(0, json_decode(trim(\Illuminate\Support\Facades\Artisan::output()), true)['orphans']);
    }
}
