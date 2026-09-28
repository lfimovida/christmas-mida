<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1137 — as leads do simulador de crédito público passam a viver no Centro
 * de Leads (decisão da reunião de 03/09: «não há lista separada»).
 *
 * A PESSOA é uma linha de `leads` (origem `simulador_credito`), como qualquer
 * outra lead: mesmos estados, mesma atribuição, mesmo centro. A SIMULAÇÃO que
 * a trouxe — montante, valor de aquisição, prazo, datas de nascimento — e os
 * consentimentos/pedidos dados nesse passo ficam nesta tabela 1:1, que a
 * `leads` não tem onde guardar sem a encher de colunas que só um tipo de lead
 * usa. Apagar a lead (RGPD) leva a simulação pela FK em cascata.
 *
 * `legacy_id` guarda o id que a linha tinha em `credit_simulation_leads`: é o
 * que torna a migração de dados (ficheiro seguinte) idempotente e o que deixa
 * cruzar o registo de apagamentos/atribuições antigo com a lead nova.
 *
 * `leads.name` passa a nullable: desde o #267 uma lead do simulador pode
 * nascer só com email ou só com telefone, e inventar um nome («Sem nome») era
 * gravar um dado falso para satisfazer um NOT NULL.
 *
 * O registo de apagamentos deixa de ser «do simulador» — o apagamento RGPD
 * passa a ser uma ação do Centro de Leads, para qualquer lead — por isso a
 * tabela muda de nome. As linhas antigas ficam (o `lead_id` delas é o id da
 * tabela antiga; ver o comentário no modelo LeadDeletion).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('name')->nullable()->change();
        });

        if (! Schema::hasTable('lead_credit_simulations')) {
            Schema::create('lead_credit_simulations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('lead_id')->unique()->constrained('leads')->cascadeOnDelete();
                // Inputs da simulação (a mais recente — ver submission_count).
                $table->decimal('loan_amount', 12, 2);
                $table->decimal('acquisition_value', 12, 2)->nullable();
                $table->unsignedSmallInteger('term_years');
                $table->date('birth_date_1')->nullable();
                $table->date('birth_date_2')->nullable();
                // Consentimentos dados no passo de contacto (prova: created_at).
                $table->boolean('data_consent')->default(false);
                $table->boolean('privacy_consent')->default(false);
                $table->boolean('marketing_consent')->default(false);
                // O que a pessoa pediu — acumula entre submissões (#267).
                $table->boolean('request_email')->default(false);
                $table->boolean('request_call')->default(false);
                // Quantas vezes a mesma pessoa simulou e pediu contacto.
                $table->unsignedInteger('submission_count')->default(1);
                $table->timestamp('last_submitted_at')->nullable();
                $table->unsignedBigInteger('legacy_id')->nullable()->unique();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('credit_simulation_lead_deletions') && ! Schema::hasTable('lead_deletions')) {
            Schema::rename('credit_simulation_lead_deletions', 'lead_deletions');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('lead_deletions') && ! Schema::hasTable('credit_simulation_lead_deletions')) {
            Schema::rename('lead_deletions', 'credit_simulation_lead_deletions');
        }

        Schema::dropIfExists('lead_credit_simulations');

        // `leads.name` fica nullable: voltar a NOT NULL com leads sem nome já
        // gravadas falharia a meio, e nada no código anterior parte com NULL.
    }
};
