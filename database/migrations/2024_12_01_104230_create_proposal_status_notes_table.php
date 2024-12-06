<?php

use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusNote;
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
        Schema::create('proposal_status_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(Proposal::class)->constrained()->onDelete('cascade');
            $table->foreignIdFor(ProposalStatus::class)->constrained()->onDelete('cascade');
            $table->foreignIdFor(User::class)->nullable()->constrained()->onDelete('set null');
            $table->text('description');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('proposal_status_notes');
    }
};
