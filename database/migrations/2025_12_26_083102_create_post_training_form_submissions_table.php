<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('post_training_form_submissions')) {
            Schema::create('post_training_form_submissions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('question_set_version_id')->constrained('post_training_question_set_versions')->onDelete('cascade');
                $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
                $table->foreignId('sent_by')->constrained('users')->onDelete('cascade');
                $table->timestamp('sent_at');
                $table->enum('status', ['sent', 'in_progress', 'submitted', 'reviewed'])->default('sent');
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();
            
                $table->index(['user_id', 'status']);
                $table->index(['question_set_version_id']);
            });
        }

        // Ensure table uses InnoDB engine
        try {
            $databaseName = DB::getDatabaseName();
            $engine = DB::selectOne(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'post_training_form_submissions'",
                [$databaseName]
            );
            
            if ($engine && $engine->ENGINE !== 'InnoDB') {
                DB::statement('ALTER TABLE `post_training_form_submissions` ENGINE=InnoDB');
                Log::info('Converted post_training_form_submissions table from MyISAM to InnoDB');
            }
        } catch (\Exception $e) {
            Log::warning('Could not verify/convert post_training_form_submissions table engine: ' . $e->getMessage());
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('post_training_form_submissions');
    }
};
