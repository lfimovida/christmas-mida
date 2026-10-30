<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mida_message_fragments', function (Blueprint $table) {
            $table->json('email_dependencies')->nullable();
        });
        Schema::create('mida_email_source_lifecycles', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->string('source_type', 32);
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('version')->default(1);
            $table->primary(['source_type', 'source_id']);
        });
        Schema::create('mida_email_fragment_sources', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->unsignedBigInteger('fragment_id');
            $table->string('source_type', 32);
            $table->unsignedBigInteger('source_id');
            $table->primary(['fragment_id', 'source_type', 'source_id']);
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        // Removing provenance must not turn private email derivatives into ordinary history.
        \Illuminate\Support\Facades\DB::table('mida_message_fragments')->whereNotNull('email_dependencies')
            ->update(['content' => null, 'state' => 'purged']);
        \Illuminate\Support\Facades\DB::table('mida_messages')->whereJsonLength('tool_calls->email_processes', '>', 0)
            ->update(['content' => 'Removido', 'tool_calls' => null]);
        Schema::table('mida_message_fragments', fn (Blueprint $table) => $table->dropColumn('email_dependencies'));
        Schema::dropIfExists('mida_email_source_lifecycles');
        Schema::dropIfExists('mida_email_fragment_sources');
    }
};
