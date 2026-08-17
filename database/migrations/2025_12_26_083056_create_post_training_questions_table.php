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
        if (! Schema::hasTable('post_training_questions')) {
            Schema::create('post_training_questions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('question_set_version_id')->constrained('post_training_question_set_versions')->onDelete('cascade');
                $table->text('question_text');
                $table->integer('order')->default(0);
                $table->timestamps();
            
                $table->index(['question_set_version_id', 'order']);
            });
        }

        // Ensure table uses InnoDB engine
        try {
            $databaseName = DB::getDatabaseName();
            $engine = DB::selectOne(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'post_training_questions'",
                [$databaseName]
            );
            
            if ($engine && $engine->ENGINE !== 'InnoDB') {
                DB::statement('ALTER TABLE `post_training_questions` ENGINE=InnoDB');
                Log::info('Converted post_training_questions table from MyISAM to InnoDB');
            }
        } catch (\Exception $e) {
            Log::warning('Could not verify/convert post_training_questions table engine: ' . $e->getMessage());
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('post_training_questions');
    }
};
