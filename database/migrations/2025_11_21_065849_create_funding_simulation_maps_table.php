<?php

use App\Models\Proposal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('funding_simulation_maps')) {
            Schema::create('funding_simulation_maps', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(Proposal::class)->constrained()->onDelete('cascade');
                $table->string('bank_name'); // CGD, BPI, SANTANDER, etc.
            
                // Expenses
                $table->string('mensalidade')->nullable();
                $table->string('duracao')->nullable();
                $table->string('seguro_vida')->nullable();
                $table->string('multirriscos')->nullable();
                $table->string('outras_obrigacoes')->nullable();
                $table->string('custos_operacao')->nullable();
                $table->string('despesas_totais')->nullable();
            
                // Rates
                $table->string('spread')->nullable();
                $table->string('euribor')->nullable();
            
                $table->timestamps();
            
                $table->unique(['proposal_id', 'bank_name']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('funding_simulation_maps');
    }
};
