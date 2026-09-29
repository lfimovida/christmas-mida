<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Processos de Imobiliário — F0/F1/F2 do épico LF-1148 (card LF-1166).
 *
 * Réplica da mecânica do processo de crédito (proposals) para a mediação
 * imobiliária: um processo por imóvel/proprietário, com funil próprio,
 * pendências por etapa, histórico de etapa, notas, lembretes diários ao
 * proprietário e consentimento RGPD por link público com prova.
 *
 * Tabelas irmãs, não polimórficas: process_notes e proposal_rgpd_consents
 * têm FKs físicas para proposals, por isso não podem apontar para esta
 * entidade sem alterar o crédito. Tudo aqui é aditivo e reversível.
 */
return new class extends Migration
{
    public function up(): void
    {
        // O sector de negócio que o seeder também cria — idempotente, para as
        // instalações que migram sem correr seeders (produção).
        //
        // SÓ numa tabela que JÁ tem sectores (LF-100242, ao fundir com a main).
        // Numa tabela vazia — uma instalação de raiz, e toda e qualquer base de
        // testes — este insert ficava com o id 1, e há testes na main que fixam
        // os ids dos sectores base de propósito (ProcessManagementController::store()
        // grava business_sector_id = 2 à mão). Com a tabela vazia quem cria os
        // três sectores é o BusinessSectorSeeder, que é o que essas instalações
        // correm de qualquer maneira.
        if (Schema::hasTable('business_sectors')
            && DB::table('business_sectors')->exists()
            && ! DB::table('business_sectors')->where('slug', 'real-estate')->exists()) {
            DB::table('business_sectors')->insert(['name' => 'Imobiliário', 'slug' => 'real-estate']);
        }

        if (! Schema::hasTable('real_estate_processes')) {
            Schema::create('real_estate_processes', function (Blueprint $table) {
                $table->id();
                // LFI.MM.NNN — sequência mensal, como o LFS.MM.NNN histórico do crédito.
                $table->string('number', 32)->nullable()->unique();
                $table->foreignId('business_sector_id')->nullable()->constrained('business_sectors')->nullOnDelete();
                $table->string('priority', 20)->default('media');   // muito_alta | alta | media | baixa
                $table->string('stage', 64)->default('Novo');
                $table->string('pending_side', 20)->nullable();      // LF | C | Proprietário
                $table->boolean('pending_side_manual')->default(false);

                $table->foreignId('house_id')->nullable()->constrained('houses')->nullOnDelete();

                $table->string('owner_name');
                $table->string('owner_email')->nullable();
                $table->string('owner_phone', 30)->nullable();
                $table->string('owner_nif', 20)->nullable();

                $table->foreignId('creator_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('supervisor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('issued_at')->nullable();

                // Contrato de angariação (decisão 09/09: PDF assinado fora e carregado).
                $table->string('listing_contract_type', 20)->nullable(); // exclusivo | aberto
                $table->date('listing_contract_starts_at')->nullable();
                $table->date('listing_contract_ends_at')->nullable();
                $table->decimal('listing_commission_pct', 5, 2)->nullable();
                $table->foreignId('listing_contract_document_id')->nullable()->constrained('documents')->nullOnDelete();
                $table->foreignId('listing_contract_registered_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('listing_contract_registered_at')->nullable();

                // Lembretes ao proprietário: sempre diários; a hora é configurável.
                $table->boolean('reminders_enabled')->default(true);
                $table->string('reminder_time', 5)->default('12:00');
                $table->date('last_reminder_sent_on')->nullable();

                $table->timestamp('escriturado_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();

                $table->index('stage');
                $table->index('priority');
                $table->index('creator_id');
                $table->index('assigned_user_id');
            });
        }

        if (! Schema::hasTable('real_estate_process_stage_histories')) {
            Schema::create('real_estate_process_stage_histories', function (Blueprint $table) {
                $table->id();
                // Nomes explícitos: o nome gerado ultrapassa os 64 caracteres do MySQL.
                $table->foreignId('real_estate_process_id')->constrained('real_estate_processes', 'id', 're_stage_hist_process_fk')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users', 'id', 're_stage_hist_user_fk')->nullOnDelete();
                $table->string('from_stage', 64)->nullable();
                $table->string('to_stage', 64);
                $table->text('description')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('real_estate_process_notes')) {
            Schema::create('real_estate_process_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('real_estate_process_id')->constrained('real_estate_processes')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('note');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('real_estate_reminder_logs')) {
            Schema::create('real_estate_reminder_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('real_estate_process_id')->constrained('real_estate_processes')->cascadeOnDelete();
                $table->string('kind', 10);                        // auto | manual
                $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('email_type_key', 64);
                $table->string('recipient_email');
                $table->string('subject')->nullable();
                // Idempotência do envio automático: um por processo por dia.
                $table->string('dedupe_key', 96)->nullable()->unique();
                $table->timestamp('sent_at');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('real_estate_rgpd_consents')) {
            Schema::create('real_estate_rgpd_consents', function (Blueprint $table) {
                $table->id();
                $table->foreignId('real_estate_process_id')->constrained('real_estate_processes')->cascadeOnDelete();
                $table->foreignId('consultant_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('client_email');
                $table->string('client_name')->nullable();
                $table->string('client_nif', 20)->nullable();
                $table->string('client_phone', 30)->nullable();
                $table->string('token', 64)->unique();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('signed_at')->nullable();
                $table->timestamp('rejected_at')->nullable();
                $table->string('signed_ip', 45)->nullable();
                $table->string('signed_user_agent', 255)->nullable();
                $table->string('rejected_ip', 45)->nullable();
                $table->string('rejected_user_agent', 255)->nullable();
                $table->timestamp('superseded_at')->nullable();
                $table->boolean('marketing_consent')->nullable();
                $table->timestamp('marketing_consent_at')->nullable();
                $table->timestamps();

                $table->index(['signed_at', 'rejected_at', 'sent_at'], 're_rgpd_consent_pending_idx');
            });
        }

        // O PDF do contrato de angariação (e, mais tarde, os documentos do
        // imóvel do processo) vive em `documents`, como os do crédito.
        if (Schema::hasTable('documents') && ! Schema::hasColumn('documents', 'real_estate_process_id')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->foreignId('real_estate_process_id')->nullable()->after('house_id')
                    ->constrained('real_estate_processes')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('documents') && Schema::hasColumn('documents', 'real_estate_process_id')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->dropForeign(['real_estate_process_id']);
                $table->dropColumn('real_estate_process_id');
            });
        }

        Schema::dropIfExists('real_estate_rgpd_consents');
        Schema::dropIfExists('real_estate_reminder_logs');
        Schema::dropIfExists('real_estate_process_notes');
        Schema::dropIfExists('real_estate_process_stage_histories');
        Schema::dropIfExists('real_estate_processes');
        // O sector fica: outras tabelas podem entretanto referenciá-lo.
    }
};
