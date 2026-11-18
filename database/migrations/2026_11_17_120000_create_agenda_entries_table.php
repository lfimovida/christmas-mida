<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1712 (Plataforma 2.0, AG3) — S1: a agenda de trabalho de cada pessoa.
 *
 * Cada entrada pertence a uma pessoa (owner_user_id) e está ligada a um
 * registo que ela consegue abrir (exceto uma «reuniao» com colegas, §8; subject_type = chave curta de
 * AgendaEntry::SUBJECTS, nunca um nome de classe). Sem campo de notas: o
 * título é curto e o resto vive no registo ligado (RGPD).
 *
 * `type`, `source` e `status` são strings validadas no código (não ENUM), para
 * a «ausencia» (Q5) ou um tipo novo não precisarem de migração.
 * InnoDB explícito: no DEV há tabelas MyISAM, onde as FKs não existem; a
 * limpeza das entradas é explícita (User::deleting, retirada RGPD).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agenda_entries')) {
            return;
        }

        Schema::create('agenda_entries', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('title', 120);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->boolean('all_day')->default(false);
            // §8 (André 17/11, LF-1412): uma «reuniao» com colegas pode não ter
            // registo; todos os outros tipos têm (Q1, validado no código).
            $table->string('subject_type', 20)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('source', 20)->default('manual');
            $table->string('status', 20)->default('confirmada');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('done_at')->nullable();
            $table->string('location', 160)->nullable();
            $table->timestamps();

            $table->index(['owner_user_id', 'starts_at']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agenda_entries');
    }
};
