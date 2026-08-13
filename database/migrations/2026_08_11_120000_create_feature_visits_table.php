<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-day visit counters behind the dynamic "Navegar por objetivo" cards.
 *
 * One row per user + feature + day, incremented (throttled) by
 * CountFeatureVisit. Deliberately aggregate: this is NOT a click log — no
 * timestamps, no URLs, no order of navigation can be reconstructed from it.
 * Rows older than the 90-day scoring window are pruned by ShortcutService
 * the first time each user's shortcuts are computed on a new day.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('feature_visits')) {
            Schema::create('feature_visits', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                // Keys come from FeatureCatalog::FEATURES (e.g. "proposal-review").
                $table->string('feature_key', 40);
                $table->date('day');
                $table->unsignedInteger('visits')->default(0);

                $table->unique(['user_id', 'feature_key', 'day']);
                // Scoring reads one user's last 90 days; covered by the unique
                // index prefix (user_id), so no extra index needed.
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('feature_visits');
    }
};
