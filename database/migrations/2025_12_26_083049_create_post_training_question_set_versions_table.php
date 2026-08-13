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
        if (! Schema::hasTable('post_training_question_set_versions')) {
            Schema::create('post_training_question_set_versions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('question_set_id')->constrained('post_training_question_sets')->onDelete('cascade');
                $table->integer('version_number');
                $table->boolean('is_active')->default(false);
                $table->foreignId('created_by')->constrained('users')->onDelete('cascade');
                $table->timestamps();
            
                $table->index(['question_set_id', 'is_active'], 'pt_question_set_versions_set_active_idx');
            });
        }

        // Ensure table uses InnoDB engine
        try {
            $databaseName = DB::getDatabaseName();
            $engine = DB::selectOne(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'post_training_question_set_versions'",
                [$databaseName]
            );
            
            if ($engine && $engine->ENGINE !== 'InnoDB') {
                DB::statement('ALTER TABLE `post_training_question_set_versions` ENGINE=InnoDB');
                Log::info('Converted post_training_question_set_versions table from MyISAM to InnoDB');
            }
        } catch (\Exception $e) {
            Log::warning('Could not verify/convert post_training_question_set_versions table engine: ' . $e->getMessage());
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('post_training_question_set_versions');
    }
};
