<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1113 fase 1b — consentimento RGPD por pessoa nas propostas de seguro e
 * auditoria da correção de nome / data de nascimento depois de submetida.
 *
 * Tabelas irmãs das do crédito (proposal_rgpd_consents) e do imobiliário
 * (real_estate_rgpd_consents), não uma generalização: a do crédito tem FK para
 * account_holders e 25 ficheiros assumem que cada linha é de crédito.
 *
 * Só a FK para `proposals` é física. As pessoas (policyholders /
 * insured_people) ficam como colunas indexadas: a dev tem tabelas MyISAM e uma
 * FK para uma delas falharia a migração; a limpeza no apagar da proposta é
 * feita no código (deleteInsuranceProposal), não por cascade.
 *
 * Aditiva: nada existente muda.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('insurance_rgpd_consents')) {
            Schema::create('insurance_rgpd_consents', function (Blueprint $table) {
                $table->id();
                $table->foreignId('proposal_id')->constrained('proposals')->cascadeOnDelete();
                // Exatamente um dos dois: o tomador que é a 1.ª pessoa segura usa
                // o policyholder_id e o consentimento cobre as duas linhas.
                $table->unsignedBigInteger('policyholder_id')->nullable()->index();
                $table->unsignedBigInteger('insured_person_id')->nullable()->index();
                $table->foreignId('consultant_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('client_email');
                $table->string('client_name')->nullable();
                $table->string('token', 64)->unique();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('signed_at')->nullable();
                $table->timestamp('rejected_at')->nullable();
                $table->string('signed_ip', 45)->nullable();
                $table->string('signed_user_agent', 255)->nullable();
                $table->string('rejected_ip', 45)->nullable();
                $table->string('rejected_user_agent', 255)->nullable();
                $table->timestamp('superseded_at')->nullable();
                $table->timestamps();

                $table->index(['proposal_id', 'superseded_at'], 'ins_rgpd_consent_proposal_idx');
                $table->index(['signed_at', 'rejected_at', 'sent_at'], 'ins_rgpd_consent_pending_idx');
            });
        }

        if (! Schema::hasTable('insurance_person_edits')) {
            Schema::create('insurance_person_edits', function (Blueprint $table) {
                $table->id();
                $table->foreignId('proposal_id')->constrained('proposals')->cascadeOnDelete();
                $table->string('person_type', 20); // policyholder | insured_person
                $table->unsignedBigInteger('person_id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('field', 20); // name | birth_date
                $table->text('old_value')->nullable();
                $table->text('new_value')->nullable();
                $table->string('source', 10)->default('manual'); // manual | cc
                $table->string('reason', 255);
                $table->timestamp('created_at')->nullable();

                $table->index(['proposal_id', 'person_type', 'person_id'], 'ins_person_edits_person_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('insurance_person_edits');
        Schema::dropIfExists('insurance_rgpd_consents');
    }
};
