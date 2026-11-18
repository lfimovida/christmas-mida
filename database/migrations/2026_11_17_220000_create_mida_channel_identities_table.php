<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1843 — a porta de canais da Mida (Discord primeiro): que conta externa
 * pertence a que utilizador da plataforma, e que conversas da Mida vieram por
 * um canal. Só aditivo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mida_channel_identities')) {
            Schema::create('mida_channel_identities', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('channel', 20); // discord | whatsapp | telegram
                $table->string('external_id', 191);
                $table->timestamp('verified_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();

                $table->unique(['channel', 'external_id']);
                $table->index('user_id');
            });
        }

        if (! Schema::hasColumn('mida_conversations', 'channel')) {
            Schema::table('mida_conversations', function (Blueprint $table) {
                $table->string('channel', 20)->nullable()->after('title');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_channel_identities');

        if (Schema::hasColumn('mida_conversations', 'channel')) {
            Schema::table('mida_conversations', function (Blueprint $table) {
                $table->dropColumn('channel');
            });
        }
    }
};
