<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mida_messages')) {
            Schema::create('mida_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('conversation_id')->constrained('mida_conversations')->cascadeOnDelete();
                // OpenAI chat roles: user | assistant | system | tool. We persist
                // user/assistant turns; system/tool messages are rebuilt per request.
                $table->string('role', 16);
                $table->longText('content')->nullable();
                // For assistant turns that requested tools / tool result turns —
                // kept for audit even though the live loop is rebuilt each request.
                $table->json('tool_calls')->nullable();
                $table->string('tool_call_id')->nullable();
                $table->unsignedBigInteger('tokens_used')->nullable();
                $table->timestamps();

                $table->index(['conversation_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_messages');
    }
};
