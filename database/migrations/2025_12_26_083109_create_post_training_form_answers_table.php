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
        if (! Schema::hasTable('post_training_form_answers')) {
            Schema::create('post_training_form_answers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('submission_id')->constrained('post_training_form_submissions')->onDelete('cascade');
                $table->foreignId('question_id')->constrained('post_training_questions')->onDelete('cascade');
                $table->text('answer_text');
                $table->timestamps();
            
                $table->unique(['submission_id', 'question_id']);
            });
        }

        // Ensure table uses InnoDB engine
        try {
            $databaseName = DB::getDatabaseName();
            $engine = DB::selectOne(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'post_training_form_answers'",
                [$databaseName]
            );
            
            if ($engine && $engine->ENGINE !== 'InnoDB') {
                DB::statement('ALTER TABLE `post_training_form_answers` ENGINE=InnoDB');
                Log::info('Converted post_training_form_answers table from MyISAM to InnoDB');
            }
        } catch (\Exception $e) {
            Log::warning('Could not verify/convert post_training_form_answers table engine: ' . $e->getMessage());
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('post_training_form_answers');
    }
};
