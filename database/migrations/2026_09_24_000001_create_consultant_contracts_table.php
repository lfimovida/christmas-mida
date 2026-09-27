<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Consulta de Contratos" — one contract record per consultant.
 *
 * The CONTRATOS dashboard cards (Finalizados / Pendentes / Rejeitados) open a
 * page listing every consultant; each consultant has exactly ONE contract here
 * (unique user_id), carrying its state and, when finalised, the uploaded file.
 * A consultant with no row is treated as "pendente" (no contract on file yet).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consultant_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            // finalizado | pendente | rejeitado — the dashboard card / page filter.
            $table->string('status')->default('pendente')->index();
            // The stored contract file (private disk, unencrypted). Null until uploaded.
            $table->string('file_path')->nullable();
            $table->string('original_name')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consultant_contracts');
    }
};
