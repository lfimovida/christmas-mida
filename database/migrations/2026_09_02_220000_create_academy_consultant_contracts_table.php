<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100170 — Academia → Consultor: fluxo automático.
 *
 * Um registo por formando: a minuta pré-preenchida gerada quando o formando
 * conclui os testes com aproveitamento, o contrato assinado + BI/CC que ele
 * devolve pela área do formando, e a decisão (Validar / Rejeitar) de quem
 * confere a assinatura contra o BI — com utilizador e carimbo temporal.
 *
 * Os ficheiros vivem no disco PRIVADO (academy/contracts/{trainee_id}/...) e
 * só saem por rotas autenticadas; aqui ficam apenas os caminhos e o MIME
 * verificado no servidor no momento do upload.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academy_consultant_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trainee_id')->unique()->constrained('academy_trainees')->cascadeOnDelete();
            $table->foreignId('triggered_by_attempt_id')->nullable()->constrained('academy_quiz_attempts')->nullOnDelete();

            // generated → submitted → validated | rejected (→ submitted again)
            $table->string('status', 20)->default('generated')->index();

            // Minuta pré-preenchida (PDF gerado pelo sistema).
            $table->string('contract_path')->nullable();
            $table->timestamp('generated_at')->nullable();

            // Devolução pelo formando.
            $table->string('signed_contract_path')->nullable();
            $table->string('signed_contract_mime', 100)->nullable();
            $table->string('id_document_path')->nullable();
            $table->string('id_document_mime', 100)->nullable();
            $table->timestamp('submitted_at')->nullable();

            // Decisão (quem + quando).
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->string('target_role', 50)->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_consultant_contracts');
    }
};
