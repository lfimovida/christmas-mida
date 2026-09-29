<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * The LF-100383 migration (property-documents round columns), run for real:
 * down → up with the backfill → up again (boot replay) → down.
 *
 * In the `migrations` group for the same reason as
 * RealEstateAdvertisingMigrationRollbackTest: schema statements commit the
 * RefreshDatabase transaction, so the next test pays a full migrate:fresh.
 *
 *     php artisan test --group=migrations --filter=RealEstatePropertyDocsRoundMigrationTest
 */
#[Group('migrations')]
class RealEstatePropertyDocsRoundMigrationTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    private function migration(): object
    {
        return require database_path('migrations/2026_09_28_120000_add_property_docs_round_to_real_estate_processes.php');
    }

    public function test_processes_past_the_documents_stage_count_as_approved_and_nothing_else_changes(): void
    {
        $this->seedRealEstateWorld();
        $consultant = $this->userWithRole('Consultant');
        $inDocuments = $this->makeProcess($consultant, ['stage' => 'Requisição de Documentos do Imóvel']);
        $inMarketing = $this->makeProcess($consultant, ['stage' => 'Marketing do Imóvel']);
        $inCpcv = $this->makeProcess($consultant, ['stage' => 'CPCV']);
        $refused = $this->makeProcess($consultant, ['stage' => 'Recusado']);

        // An owner file rejected under the old flow (he was emailed then).
        $row = \App\Models\PropertyRequiredDocument::forProperty($inDocuments->house)->first();
        DB::table('documents')->insert([
            'name' => 'certidao.pdf', 'path' => 'x/certidao.pdf', 'size' => 10, 'url' => '', 'is_public' => false,
            'document_type' => \App\Models\RealEstateProcess::PROPERTY_DOCUMENT_TYPE,
            'real_estate_process_id' => $inDocuments->id, 'property_required_document_id' => $row->id,
            'created_by' => null, 'review_status' => 'rejected', 'review_note' => 'Ilegível.',
            'reviewed_at' => '2026-07-10 10:00:00', 'submitted_at' => '2026-07-09 10:00:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('real_estate_processes', 'property_docs_approved_at'));

        $this->migration()->up();

        $approved = fn ($p) => DB::table('real_estate_processes')->where('id', $p->id)->value('property_docs_approved_at');
        $this->assertNull($approved($inDocuments), 'a process still in the documents stage keeps its round open');
        $this->assertNotNull($approved($inMarketing));
        $this->assertNotNull($approved($inCpcv));
        $this->assertNull($approved($refused));

        // The old rejection counts as already returned: no second email, and
        // the owner reads it as rejected, not «a aguardar validação».
        $fresh = \App\Models\RealEstateProcess::find($inDocuments->id);
        $this->assertSame('2026-07-10 10:00:00', $fresh->property_docs_returned_at->format('Y-m-d H:i:s'));
        $this->assertSame('• ' . $row->title . ': Ilegível.', $fresh->property_docs_return_note);
        $this->assertSame(0, $fresh->propertyDocumentsValidationSummary()['rejected']);
        $this->assertNull(DB::table('real_estate_processes')->where('id', $inMarketing->id)->value('property_docs_returned_at'));

        // Replay on boot (docker entrypoint runs migrate every time): no-op.
        DB::table('real_estate_processes')->where('id', $inMarketing->id)->update(['property_docs_approved_at' => null]);
        $this->migration()->up();
        $this->assertNull($approved($inMarketing), 'the backfill must not run again on a replay');

        $this->migration()->down();
        foreach (['property_docs_approved_at', 'property_docs_approved_by', 'property_docs_returned_at', 'property_docs_return_note', 'property_docs_returned_by'] as $column) {
            $this->assertFalse(Schema::hasColumn('real_estate_processes', $column), $column);
        }

        // Leave the schema as the other tests expect it.
        $this->migration()->up();
    }
}
