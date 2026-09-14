<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mida's durable, per-user memory.
 *
 * Deliberately tiny: a key/value note about HOW a person likes to work
 * ("trata-me por tu", "mostra sempre valores líquidos"), never anything about a
 * client. It is injected into every system prompt, so it has to stay small
 * enough to be free — the per-user cap lives in MidaMemoryService.
 *
 * (user_id, key) is unique so "remember" is an upsert: re-stating a preference
 * updates it instead of accumulating near-duplicates. `last_used_at` drives the
 * eviction order — the least recently written or recalled entry is the one that
 * makes room for a new one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mida_memories')) {
            return;
        }

        Schema::create('mida_memories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // A short slug the model chooses: "tratamento", "formato_valores".
            $table->string('key', 64);
            // Capped hard in the service too (MidaMemoryService::MAX_VALUE_LENGTH);
            // the column is only the last line of defence.
            $table->string('value', 500);
            // 'stated'   — the user said it outright ("trata-me por tu").
            // 'inferred' — Mida concluded it from how the conversation went.
            $table->string('source', 16)->default('stated');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'key']);
            $table->index(['user_id', 'last_used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_memories');
    }
};
