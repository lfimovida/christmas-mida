<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Separate from the original PR migration: it may already be applied locally.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            foreach (['transcription_status' => 16, 'transcription_attempt' => 36, 'transcription_error' => 32] as $column => $length) {
                $table->string($column, $length)->nullable();
            }
            $table->timestamp('transcription_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropColumn(['transcription_status', 'transcription_attempt', 'transcription_error', 'transcription_started_at']);
        });
    }
};
