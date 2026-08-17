<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mida_conversations')) {
            Schema::create('mida_conversations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('title')->default('Nova conversa');
                $table->timestamps();

                $table->index(['user_id', 'updated_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_conversations');
    }
};
