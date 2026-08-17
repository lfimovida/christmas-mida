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
        if (! Schema::hasTable('post_training_question_sets')) {
            Schema::create('post_training_question_sets', function (Blueprint $table) {
                $table->id();
                $table->enum('type', ['academy', 'marketing']);
                $table->string('name');
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')->constrained('users')->onDelete('cascade');
                $table->timestamps();
            
                $table->index(['type', 'is_active']);
            });
        }

        // Note: MySQL doesn't support partial unique indexes (WHERE clause)
        // The constraint "only one active question set per type" will be enforced in application logic

        // Ensure table uses InnoDB engine
        try {
            $databaseName = DB::getDatabaseName();
            $engine = DB::selectOne(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'post_training_question_sets'",
                [$databaseName]
            );
            
            if ($engine && $engine->ENGINE !== 'InnoDB') {
                DB::statement('ALTER TABLE `post_training_question_sets` ENGINE=InnoDB');
                Log::info('Converted post_training_question_sets table from MyISAM to InnoDB');
            }
        } catch (\Exception $e) {
            Log::warning('Could not verify/convert post_training_question_sets table engine: ' . $e->getMessage());
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('post_training_question_sets');
    }
};
