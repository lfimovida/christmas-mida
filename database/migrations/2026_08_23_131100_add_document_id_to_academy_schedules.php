<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-258 (2nd half) — "no fim do teste estar preenchido envio do documento
 * referente ao dia". Each day's training (an 'aula' schedule) can carry the
 * document that must be issued to the trainee once they finish that day's test.
 * Nullable: schedules without an attached document simply issue nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academy_schedules', function (Blueprint $table) {
            if (! Schema::hasColumn('academy_schedules', 'document_id')) {
                $table->foreignId('document_id')
                    ->nullable()
                    ->after('module_id')
                    ->constrained('documents')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('academy_schedules', function (Blueprint $table) {
            if (Schema::hasColumn('academy_schedules', 'document_id')) {
                $table->dropForeign(['document_id']);
                $table->dropColumn('document_id');
            }
        });
    }
};
