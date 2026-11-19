<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-101089 — uma linha por chamada de um número que não é de um colaborador.
 *
 * O número nunca fica em claro: `caller_hash` = HMAC-SHA256(APP_KEY, E.164), só
 * para o bloqueio por número e o limite diário. A conversa da chamada vive aqui
 * (`messages`, cifrada), não em mida_conversations: não aparece no histórico da
 * Mida do consultor e duas chamadas nunca partilham uma conversa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mida_phone_calls', function (Blueprint $table) {
            $table->id();
            $table->string('call_ref', 64)->unique();
            $table->char('caller_hash', 64)->index();
            $table->string('match', 16);
            $table->unsignedBigInteger('proposal_id')->nullable()->index();
            $table->unsignedBigInteger('account_holder_id')->nullable()->index();
            $table->unsignedBigInteger('acting_user_id')->nullable()->index();
            $table->string('verify_method', 16)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->unsignedTinyInteger('verify_failures')->default(0);
            $table->unsignedSmallInteger('turns')->default(0);
            // André 19/11 decision 3: «call me back» is logged on the process, once per call.
            $table->timestamp('callback_requested_at')->nullable();
            $table->longText('messages')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_phone_calls');
    }
};
