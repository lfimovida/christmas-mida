<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marketing do imóvel + avanço automático das etapas — LF-100242.
 *
 * Duas coisas que o cartão pede e que a LF-1166 não tinha:
 *
 * 1. **Marketing** — o texto do anúncio do imóvel, escrito pela Mida a partir
 *    dos documentos do imóvel ou à mão pelo consultor (resposta da Margarida,
 *    09/09). Guarda-se o texto, quem o escreveu (mida|consultor) e quando; as
 *    fotografias continuam em `house_images` e o material em `documents`.
 *
 * 2. **Avanço automático** — `auto_advance_enabled` é a saída de emergência:
 *    recuar a etapa à mão desliga o automatismo desse processo, senão o
 *    acontecimento que já aconteceu (checklist completa) voltava a empurrar o
 *    processo para a frente no instante seguinte. `trigger_type` no histórico é
 *    o que torna isto depurável: cada linha diz se foi pessoa ou máquina.
 *
 * NOTA: a coluna chama-se `trigger_type` e não `trigger` porque TRIGGER é
 * palavra reservada em MySQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('real_estate_processes')) {
            Schema::table('real_estate_processes', function (Blueprint $table) {
                if (! Schema::hasColumn('real_estate_processes', 'marketing_listing_text')) {
                    $table->text('marketing_listing_text')->nullable()->after('listing_contract_registered_at');
                }
                if (! Schema::hasColumn('real_estate_processes', 'marketing_listing_text_source')) {
                    // mida | consultor
                    $table->string('marketing_listing_text_source', 20)->nullable()->after('marketing_listing_text');
                }
                if (! Schema::hasColumn('real_estate_processes', 'marketing_listing_text_updated_by')) {
                    $table->foreignId('marketing_listing_text_updated_by')->nullable()
                        ->after('marketing_listing_text_source')
                        ->constrained('users', 'id', 're_marketing_text_user_fk')->nullOnDelete();
                }
                if (! Schema::hasColumn('real_estate_processes', 'marketing_listing_text_updated_at')) {
                    $table->timestamp('marketing_listing_text_updated_at')->nullable()->after('marketing_listing_text_updated_by');
                }
                if (! Schema::hasColumn('real_estate_processes', 'auto_advance_enabled')) {
                    $table->boolean('auto_advance_enabled')->default(true)->after('marketing_listing_text_updated_at');
                }
            });
        }

        if (Schema::hasTable('real_estate_process_stage_histories')
            && ! Schema::hasColumn('real_estate_process_stage_histories', 'trigger_type')) {
            Schema::table('real_estate_process_stage_histories', function (Blueprint $table) {
                // manual | auto. As linhas que já existem foram todas feitas por
                // uma pessoa (o automatismo nasce nesta migração), por isso o
                // valor por omissão descreve correctamente o passado.
                $table->string('trigger_type', 10)->default('manual')->after('to_stage');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('real_estate_process_stage_histories')
            && Schema::hasColumn('real_estate_process_stage_histories', 'trigger_type')) {
            Schema::table('real_estate_process_stage_histories', function (Blueprint $table) {
                $table->dropColumn('trigger_type');
            });
        }

        if (Schema::hasTable('real_estate_processes')) {
            Schema::table('real_estate_processes', function (Blueprint $table) {
                if (Schema::hasColumn('real_estate_processes', 'marketing_listing_text_updated_by')) {
                    $table->dropForeign('re_marketing_text_user_fk');
                }
                foreach ([
                    'auto_advance_enabled',
                    'marketing_listing_text_updated_at',
                    'marketing_listing_text_updated_by',
                    'marketing_listing_text_source',
                    'marketing_listing_text',
                ] as $column) {
                    if (Schema::hasColumn('real_estate_processes', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
