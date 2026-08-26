<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which roles an article is relevant to. An article with no rows here
        // (and is_general = false) is effectively unlisted for normal users;
        // is_general = true overrides and shows it to everyone.
        Schema::create('manual_article_role', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained('manual_articles')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['article_id', 'role_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_article_role');
    }
};
