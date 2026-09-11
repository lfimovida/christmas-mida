<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * General consultant leads pipeline (CRM Phase 1).
 *
 * Deliberately a NEW table rather than an extension of `real_estate_leads`:
 * that table hard-requires a `house_id` (NOT NULL FK to houses) and carries a
 * real-estate-only status enum (interested/viewing/offer/closed/lost), scoped
 * to the RealEstateAgent role. A general lead has no house and a different
 * pipeline. `real_estate_lead_id` is left here so a Phase 2 backfill can absorb
 * the real-estate leads into this pipeline without another schema change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id();

            // Where the lead came from.
            $table->enum('source', ['site_simulador', 'imobiliario', 'manual', 'indicacao'])
                ->default('manual');

            // Contact data.
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            // E.164-ish digits-only form for dedup/lookups; the display value
            // stays in `phone`.
            $table->string('phone_normalized', 32)->nullable();

            // What the lead wants.
            $table->enum('interest', ['seguro', 'financiamento', 'imobiliario'])
                ->default('seguro');

            // Pipeline stage.
            $table->enum('status', ['novo', 'contactado', 'qualificado', 'proposta', 'ganho', 'perdido'])
                ->default('novo');

            // Scoping + ownership.
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_consultant_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();

            $table->text('notes')->nullable();

            // Future links (kept nullable, populated in Phase 2).
            $table->foreignId('real_estate_lead_id')->nullable()->constrained('real_estate_leads')->nullOnDelete();
            $table->foreignId('proposal_id')->nullable()->constrained('proposals')->nullOnDelete();

            $table->timestamp('last_contacted_at')->nullable();

            $table->timestamps();

            $table->index('status');
            $table->index('interest');
            $table->index('source');
            $table->index(['owner_id', 'status']);
            $table->index(['assigned_consultant_id', 'status']);
            $table->index('phone_normalized');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leads');
    }
};
