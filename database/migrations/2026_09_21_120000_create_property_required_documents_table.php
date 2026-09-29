<?php

use App\Models\PropertyRequiredDocument;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Checklist de documentos do imóvel — LF-100242 (F3 do épico LF-1148).
 *
 * Decalcada da `funding_required_documents` do crédito (migração
 * 2026_05_22_130100): a checklist é DADOS e não código, para que a resposta do
 * Francisco à Q3 seja uma alteração na base e não uma migração nova.
 *
 * Semeia a lista inicial aqui, e não só no seeder, porque produção migra sem
 * correr seeders — é o mesmo padrão que a LF-1166 usa para o sector de negócio
 * «Imobiliário». Idempotente: nada é reescrito se já existir.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('property_required_documents')) {
            Schema::create('property_required_documents', function (Blueprint $table) {
                // InnoDB explícito, como a tabela do crédito: a FK que vem de
                // documents.property_required_document_id não funciona em MyISAM.
                $table->engine = 'InnoDB';
                $table->id();
                // Limitado a 100 caracteres pela mesma razão que no crédito: o
                // índice composto abaixo passaria o limite de chave em utf8mb4.
                // '*' = a lista genérica (PropertyRequiredDocument::GENERIC_TYPE).
                $table->string('property_type', 100)->default(PropertyRequiredDocument::GENERIC_TYPE);
                $table->unsignedInteger('order')->default(0);
                $table->string('title');
                $table->string('subtitle')->nullable();
                // Obrigatório = conta para a checklist estar completa, e é a
                // checklist completa que faz a etapa avançar sozinha.
                $table->boolean('is_required')->default(true);
                $table->timestamps();

                $table->index(['property_type', 'order']);
            });
        }

        // O ficheiro carregado para cada linha da checklist vive em `documents`
        // (disco privado), como tudo o que é documento de cliente.
        if (Schema::hasTable('documents') && ! Schema::hasColumn('documents', 'property_required_document_id')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->foreignId('property_required_document_id')->nullable()->after('real_estate_process_id')
                    ->constrained('property_required_documents')->nullOnDelete();
            });
        }

        // Lista inicial — a sugestão do cartão, A CONFIRMAR PELO FRANCISCO
        // (Q3 do épico). Só é semeada numa tabela vazia: se a L&F já editou a
        // lista no backoffice, uma nova migração nunca lha repõe.
        if (Schema::hasTable('property_required_documents')
            && DB::table('property_required_documents')->count() === 0) {
            $now = now();
            DB::table('property_required_documents')->insert(
                collect(PropertyRequiredDocument::INITIAL_LIST)
                    ->map(fn (array $doc, int $i) => [
                        'property_type' => PropertyRequiredDocument::GENERIC_TYPE,
                        'order' => $i + 1,
                        'title' => $doc['title'],
                        'subtitle' => $doc['subtitle'],
                        'is_required' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])
                    ->values()
                    ->all()
            );
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('documents') && Schema::hasColumn('documents', 'property_required_document_id')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->dropForeign(['property_required_document_id']);
                $table->dropColumn('property_required_document_id');
            });
        }

        Schema::dropIfExists('property_required_documents');
    }
};
