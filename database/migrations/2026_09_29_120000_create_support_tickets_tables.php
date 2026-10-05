<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100391 — caixa de tickets: qualquer utilizador abre um ticket, o
 * SuperAdmin e o CEO veem e gerem todos.
 *
 * Sem chaves estrangeiras de propósito: em dev/prod `users` e `proposals` vêm
 * de um dump com tabelas MyISAM, e uma FOREIGN KEY para uma tabela MyISAM
 * falha no deploy (o entrypoint sai e a aplicação não arranca). Os índices
 * ficam; a integridade é da aplicação (o ticket nunca é apagado pela UI).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('category', 40);
            $table->string('title', 200);
            $table->text('description');
            $table->string('status', 20)->default('aberto')->index();
            $table->unsignedBigInteger('assigned_to')->nullable()->index();
            // O que o autor escreveu como referência do processo e, quando essa
            // referência é o número de um processo, o processo a que corresponde.
            // A ligação só é mostrada a quem gere os tickets.
            $table->string('process_reference', 40)->nullable();
            $table->unsignedBigInteger('proposal_id')->nullable()->index();
            $table->unsignedBigInteger('real_estate_process_id')->nullable()->index();
            // Contexto recolhido no momento da abertura (LF-1162).
            $table->string('page_url', 500)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('author_role', 60)->nullable();
            // Anexo opcional, no disco privado.
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            $table->unsignedInteger('attachment_size')->nullable();
            // Integração com o ProjectsTasks: o card criado e o último estado
            // que o quadro confirmou ter recebido.
            $table->string('projectstasks_task_id', 40)->nullable();
            $table->string('projectstasks_synced_status', 20)->nullable();
            $table->timestamp('projectstasks_synced_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('support_ticket_comments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('support_ticket_id')->index();
            $table->unsignedBigInteger('user_id')->index();
            // Nula numa linha que só regista uma mudança de estado.
            $table->text('body')->nullable();
            $table->string('status_from', 20)->nullable();
            $table->string('status_to', 20)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_ticket_comments');
        Schema::dropIfExists('support_tickets');
    }
};
