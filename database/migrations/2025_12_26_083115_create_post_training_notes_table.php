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
        if (! Schema::hasTable('post_training_notes')) {
            Schema::create('post_training_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('submission_id')->constrained('post_training_form_submissions')->onDelete('cascade');
                $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
                $table->text('note');
                $table->timestamps();
            
                $table->index('submission_id');
            });
        }

        // Ensure table uses InnoDB engine
        try {
            $databaseName = DB::getDatabaseName();
            $engine = DB::selectOne(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'post_training_notes'",
                [$databaseName]
            );
            
            if ($engine && $engine->ENGINE !== 'InnoDB') {
                DB::statement('ALTER TABLE `post_training_notes` ENGINE=InnoDB');
                Log::info('Converted post_training_notes table from MyISAM to InnoDB');
            }
        } catch (\Exception $e) {
            Log::warning('Could not verify/convert post_training_notes table engine: ' . $e->getMessage());
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('post_training_notes');
    }
};
