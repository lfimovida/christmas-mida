<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mida_message_fragments')) {
            Schema::create('mida_message_fragments', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('message_id');
                $table->unsignedInteger('position');
                $table->unsignedBigInteger('proposal_id')->nullable();
                $table->longText('content')->nullable();
                $table->string('state', 16)->default('active');
                $table->unsignedBigInteger('lifecycle_version')->nullable();
                $table->timestamps();
                $table->unique(['message_id', 'position']);
                $table->index(['message_id', 'state']);
                $table->index(['proposal_id', 'state']);
            });
        }

        if (! Schema::hasTable('mida_process_lifecycles')) {
            Schema::create('mida_process_lifecycles', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->unsignedBigInteger('proposal_id')->primary();
                $table->unsignedBigInteger('version')->default(1);
                $table->boolean('revoked')->default(false);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('mida_messages') && ! Schema::hasColumn('mida_messages', 'content_format')) {
            Schema::table('mida_messages', function (Blueprint $table) {
                $table->string('content_format', 16)->default('legacy');
            });
        }

        if (! Schema::hasTable('mida_memory_lifecycles')) {
            Schema::create('mida_memory_lifecycles', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->unsignedBigInteger('memory_id')->primary();
                $table->unsignedBigInteger('version')->default(1);
                $table->boolean('revoked')->default(false);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('mida_messages') && Schema::hasColumn('mida_messages', 'content_format')) {
            // Preserve only still-valid content; purged bytes are never reconstructed.
            \App\Services\Mida\MidaPrivateQueries::run(function (): void {
                foreach (\Illuminate\Support\Facades\DB::table('mida_messages')->where('content_format', 'fragments')->cursor() as $message) {
                    $content = app(\App\Services\Mida\MidaFragmentStore::class)->rendered($message->id);
                    \Illuminate\Support\Facades\DB::table('mida_messages')->where('id', $message->id)->update(['content' => $content ?: 'Removido', 'content_format' => 'legacy']);
                }
            });
            Schema::table('mida_messages', function (Blueprint $table) {
                $table->dropColumn('content_format');
            });
        }
        Schema::dropIfExists('mida_process_lifecycles');
        Schema::dropIfExists('mida_memory_lifecycles');
        Schema::dropIfExists('mida_message_fragments');
    }
};
