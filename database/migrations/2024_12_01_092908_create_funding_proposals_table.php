<?php

use App\Models\Proposal;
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
        if (! Schema::hasTable('funding_proposals')) {
            Schema::create('funding_proposals', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(Proposal::class)->constrained()->onDelete('cascade');
                $table->decimal('requested_capital', 10, 4);
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('funding_proposals');
    }
};
