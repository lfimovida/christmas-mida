<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_ai_summaries', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('requested_by')->index();
            $table->string('type', 20);
            $table->char('cache_key', 64)->unique();
            $table->char('fingerprint', 64);
            $table->string('prompt_version', 40);
            $table->string('model', 190)->nullable();
            $table->json('criteria');
            $table->json('coverage');
            $table->string('status', 16)->default('pending');
            $table->uuid('generation');
            $table->timestamp('started_at')->nullable();
            $table->text('summary')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
        });
        Schema::create('email_ai_summary_sources', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->unsignedBigInteger('summary_id')->index();
            $table->unsignedBigInteger('proposal_id')->index();
            $table->string('source_type', 24);
            $table->unsignedBigInteger('source_id');
            $table->char('version', 64);
            $table->unique(['summary_id', 'source_type', 'source_id'], 'email_ai_source_unique');
        });
        Schema::create('email_mailbox_visits', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->unsignedBigInteger('user_id')->primary();
            $table->timestamp('visited_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_ai_summary_sources');
        Schema::dropIfExists('email_ai_summaries');
        Schema::dropIfExists('email_mailbox_visits');
    }
};
