<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Timeline of everything that happens to a lead: creation, stage moves,
 * assignments, free-text notes and the "converter em proposta" event.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();

            // created | status_changed | assigned | note | contacted | converted
            $table->string('event');
            $table->text('note')->nullable();
            // Structured detail (e.g. {"from":"novo","to":"contactado"}).
            $table->json('meta')->nullable();

            $table->timestamps();

            $table->index(['lead_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_activities');
    }
};
