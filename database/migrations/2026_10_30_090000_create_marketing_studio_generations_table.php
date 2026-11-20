<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1558 — Marketing → Estúdio: o histórico de cada pessoa (prompt,
 * parâmetros, estado e os ficheiros gerados no disco privado). Retenção:
 * marketing-studio:purge (MARKETING_STUDIO_RETENTION_DAYS, 365 por omissão).
 * Uma linha apagada no histórico fica sem prompt nem ficheiros (deleted_at),
 * só com o que a quota conta, até ao purge.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('marketing_studio_generations')) {
            return;
        }

        Schema::create('marketing_studio_generations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('house_id')->nullable()->constrained()->nullOnDelete();
            $table->string('format', 16);
            $table->text('prompt');
            $table->boolean('include_mida')->default(false);
            $table->unsignedTinyInteger('variations');
            $table->string('model', 80)->nullable();
            $table->string('status', 16)->default('pending');
            $table->uuid('generation');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('error_message', 500)->nullable();
            $table->decimal('estimated_cost_eur', 8, 4)->default(0);
            $table->json('files')->nullable();
            $table->timestamps();
            // Apagar no histórico tira os ficheiros e o texto mas deixa a linha
            // (só contagens): a quota e o teto do mês não se recuperam apagando.
            $table->softDeletes();

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_studio_generations');
    }
};
