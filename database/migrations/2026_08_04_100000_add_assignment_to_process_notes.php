<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nota do processo passa a funcionar como "chat" com atribuição: a quem se
 * destina (consultor / cliente / ambos) e por que vias entregar um alerta
 * (email / whatsapp / site).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('process_notes', function (Blueprint $table) {
            if (!Schema::hasColumn('process_notes', 'assigned_to')) {
                $table->string('assigned_to')->nullable()->after('note'); // consultor | cliente | ambos
            }
            if (!Schema::hasColumn('process_notes', 'delivery_channels')) {
                $table->json('delivery_channels')->nullable()->after('assigned_to'); // ["email","whatsapp","site"]
            }
        });
    }

    public function down(): void
    {
        Schema::table('process_notes', function (Blueprint $table) {
            $table->dropColumn(['assigned_to', 'delivery_channels']);
        });
    }
};
