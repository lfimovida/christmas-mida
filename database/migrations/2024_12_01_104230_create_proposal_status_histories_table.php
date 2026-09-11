<?php

use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('proposal_status_histories')) {
            Schema::create('proposal_status_histories', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(Proposal::class)->constrained()->onDelete('cascade');
                $table->foreignIdFor(ProposalStatus::class)->constrained()->onDelete('cascade');
                $table->foreignIdFor(User::class)->nullable()->constrained()->onDelete('set null');
                $table->text('description')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Wrong-name fix: up() creates `proposal_status_histories`, so down()
        // must drop that table — not `proposal_status_notes` (which does not
        // exist). The stale name left the real table behind, so a later
        // migrate:rollback failed with 1451 when dropping proposals while this
        // table's FK still referenced it (LF-100114).
        Schema::dropIfExists('proposal_status_histories');
    }
};
