<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Application settings, not MIDA conversation/process data. Logical
        // references only: this migration creates no foreign keys.
        Schema::create('external_setting_observations', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('fingerprint', 64)->unique();
            $table->string('provider', 30);
            $table->string('variable_key', 100);
            $table->json('value')->nullable();
            $table->string('unit', 40);
            $table->text('source_url');
            $table->string('source_identifier');
            $table->date('reference_date');
            $table->date('publication_date')->nullable();
            $table->timestamp('fetched_at');
            $table->json('metadata');
            $table->timestamps();
            $table->index(['variable_key', 'reference_date'], 'external_setting_reference_index');
        });
        Schema::create('dynamic_setting_change_proposals', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('observation_id');
            $table->json('current_value')->nullable();
            $table->string('current_version', 64);
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->json('applied_value')->nullable();
            $table->timestamps();
            $table->unique(['observation_id', 'current_version'], 'dynamic_setting_proposal_baseline_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dynamic_setting_change_proposals');
        Schema::dropIfExists('external_setting_observations');
    }
};
