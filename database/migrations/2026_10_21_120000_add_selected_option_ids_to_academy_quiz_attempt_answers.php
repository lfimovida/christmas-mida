<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// LF-100225 — perguntas com várias respostas certas guardam o conjunto escolhido.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('academy_quiz_attempt_answers', 'selected_option_ids')) {
            Schema::table('academy_quiz_attempt_answers', function (Blueprint $table) {
                $table->json('selected_option_ids')->nullable()->after('selected_option_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('academy_quiz_attempt_answers', 'selected_option_ids')) {
            Schema::table('academy_quiz_attempt_answers', function (Blueprint $table) {
                $table->dropColumn('selected_option_ids');
            });
        }
    }
};
