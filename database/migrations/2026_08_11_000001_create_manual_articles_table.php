<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per user-manual article. Articles document an app feature
        // (usually one of the homepage "responsibility" cards) and are gated to
        // the roles that can actually use that feature.
        Schema::create('manual_articles', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();                 // e.g. simular-seguro
            $table->string('title');
            $table->string('category')->index();              // Seguros | Credito | Gestao | ...
            $table->string('feature_key')->nullable()->index(); // maps to a card, e.g. SimulateCard
            $table->text('summary')->nullable();              // short; feeds index + Mida retrieval
            $table->longText('body')->nullable();             // markdown
            $table->boolean('is_general')->default(false);    // visible to every role
            $table->boolean('include_in_mida')->default(true);
            $table->string('status', 16)->default('draft');   // draft | published
            $table->unsignedInteger('order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'category', 'order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_articles');
    }
};
