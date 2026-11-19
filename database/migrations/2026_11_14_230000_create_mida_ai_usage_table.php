<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1784 (a) — o que cada chamada a um modelo de IA gastou.
 *
 * Uma linha por chamada (chat, resumos de email, FINE, leitura do CC, textos
 * do imobiliário, embeddings…), escrita num só sítio: a camada do fornecedor
 * (MidaAiUsageRecorder, a partir do AzureOpenAIProvider e do MidaEmbedder).
 * Só números e identificadores técnicos: quem pediu (user_id, null nos jobs
 * de sistema), que consumidor (a chave de MidaProviderFactory::CONSUMERS),
 * fornecedor, modelo, tokens. Nunca texto do pedido ou da resposta.
 *
 * Uso por colaborador é dado pessoal: as linhas saem aos 90 dias
 * (MidaAiUsageRecorder::prune) e com a conta (User::deleting). Sem FK, como as
 * outras mida_* (MyISAM no DEV).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mida_ai_usage')) {
            return;
        }

        Schema::create('mida_ai_usage', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('consumer', 191)->nullable();
            $table->string('feature', 32)->nullable();
            $table->string('provider', 32);
            $table->string('model', 128)->nullable();
            $table->string('kind', 16)->default('chat');
            $table->string('outcome', 16);
            $table->boolean('streaming')->default(false);
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->unsignedInteger('prompt_tokens')->nullable();
            $table->unsignedInteger('completion_tokens')->nullable();
            $table->unsignedInteger('cached_tokens')->nullable();
            $table->unsignedInteger('reasoning_tokens')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['consumer', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_ai_usage');
    }
};
