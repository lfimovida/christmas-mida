<?php

use App\Models\Proposal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FINE auto-analysis (Phase 1). Stores each uploaded Ficha de Informação
 * Normalizada Europeia attached to a bank row of the Mapa de Simulações, plus
 * the extracted (normalized) values, per-field confidence and the raw model
 * response for auditing. The extraction is a suggestion only — the GC must
 * confirm + save before anything lands on the funding_simulation_maps row.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guard against a re-run on a database that already has the table
        // (e.g. a redeploy that replays this migration): a bare Schema::create
        // then raises SQLSTATE[42S01] 1050 "Table already exists" (GlitchTip
        // issue 255 / LF-100068).
        if (Schema::hasTable('fine_extractions')) {
            return;
        }

        Schema::create('fine_extractions', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(Proposal::class)->constrained()->onDelete('cascade');
            // Which map cell this FINE targets (scenario + bank column). Nullable
            // so a FINE can be analysed before it is pinned to a specific column.
            $table->unsignedInteger('scenario_index')->default(0);
            $table->string('bank_name')->nullable();

            // Uploaded file.
            $table->string('original_filename');
            $table->string('stored_path')->nullable();

            // pending | processing | completed | failed
            $table->string('status')->default('pending');
            $table->text('error_message')->nullable();

            // Normalized extraction (money as decimals, % as decimals, term in
            // months), per-field confidence (0..1) and the raw model output.
            $table->json('extracted')->nullable();
            $table->json('confidence')->nullable();
            $table->longText('raw_response')->nullable();
            // The subset of extracted values mapped onto the map row columns
            // (PT-formatted strings, ready to prefill the editor).
            $table->json('mapped')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['proposal_id', 'scenario_index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fine_extractions');
    }
};
