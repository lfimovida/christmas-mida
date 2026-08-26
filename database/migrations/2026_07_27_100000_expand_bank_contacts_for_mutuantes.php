<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Grow the bank_contacts row into a full "Banco Mutuante" record for the
     * Gestão dos Bancos Mutuantes area: the commercial manager (name/phone/email
     * — email reuses the existing column), business hours, preferred channel and
     * a logo key. Current rates live in the related bank_rates table.
     */
    public function up(): void
    {
        Schema::table('bank_contacts', function (Blueprint $table) {
            if (!Schema::hasColumn('bank_contacts', 'gestor_nome')) {
                $table->string('gestor_nome')->nullable()->after('bank_name');
            }
            if (!Schema::hasColumn('bank_contacts', 'gestor_contacto')) {
                $table->string('gestor_contacto')->nullable()->after('gestor_nome');
            }
            if (!Schema::hasColumn('bank_contacts', 'horario')) {
                $table->json('horario')->nullable();
            }
            if (!Schema::hasColumn('bank_contacts', 'canal_preferencial')) {
                $table->string('canal_preferencial')->nullable();
            }
            if (!Schema::hasColumn('bank_contacts', 'logo')) {
                $table->string('logo')->nullable();
            }
        });

        if (!Schema::hasTable('bank_rates')) {
            Schema::create('bank_rates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('bank_contact_id')->constrained('bank_contacts')->cascadeOnDelete();
                $table->unsignedInteger('order')->default(0);
                $table->string('tipo')->nullable();        // TAN Fixa / TAN Variável / TAEG
                $table->string('anos')->nullable();        // 2 anos, 5 anos, ...
                $table->string('valor')->nullable();       // 2,30% / Euribor 6M + 0,70% ...
                $table->string('observacoes')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_rates');
        Schema::table('bank_contacts', function (Blueprint $table) {
            $table->dropColumn(['gestor_nome', 'gestor_contacto', 'horario', 'canal_preferencial', 'logo']);
        });
    }
};
