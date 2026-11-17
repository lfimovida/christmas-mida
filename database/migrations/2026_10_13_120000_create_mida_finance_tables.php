<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mida_tariffs', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('provider', 80);
            $table->string('service', 80);
            $table->string('model', 120);
            $table->string('unit', 40);
            $table->char('currency', 3);
            $table->decimal('price', 30, 12);
            // Canonical UTC avoids reinterpreting tariff boundaries when the app timezone changes.
            $table->string('effective_from', 32)->nullable();
            $table->string('effective_until', 32)->nullable();
            $table->string('provenance', 255);
            $table->string('version', 80);
            $table->unsignedTinyInteger('money_scale')->default(2);
            $table->timestamps();
            $table->index(['provider', 'service', 'model', 'unit', 'currency']);
            $table->unique(['provider', 'service', 'model', 'unit', 'currency', 'version'], 'mida_tariff_version_unique');
        });
        Schema::create('mida_meeting_quotes', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('meeting_id');
            $table->string('meeting_uuid', 36);
            $table->string('generation', 80);
            $table->string('usage_hash', 64);
            $table->string('tariff_hash', 64);
            $table->unsignedInteger('usage_revision')->nullable();
            $table->string('status', 20);
            $table->string('cost_status', 20);
            $table->json('measurements');
            $table->json('quote');
            $table->timestamps();
            $table->unique(['meeting_id', 'generation', 'usage_hash', 'tariff_hash'], 'mida_quote_calculation_unique');
            $table->index(['meeting_uuid', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_meeting_quotes');
        Schema::dropIfExists('mida_tariffs');
    }
};
