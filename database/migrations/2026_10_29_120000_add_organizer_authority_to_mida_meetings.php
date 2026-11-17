<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * André 29/10: a autoridade para a Mida entrar e captar é a declaração do
 * organizador na criação da reunião (MeetingAuthority). Quem confirmou,
 * quando, a versão do texto e quando foi retirada (a Mida tirada da reunião).
 * Reuniões antigas ficam a NULL: sem declaração, sem autorização.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mida_meetings')) {
            return;
        }
        Schema::table('mida_meetings', function (Blueprint $table) {
            if (! Schema::hasColumn('mida_meetings', 'organizer_authority_by')) {
                $table->unsignedBigInteger('organizer_authority_by')->nullable()->after('requested_by');
            }
            if (! Schema::hasColumn('mida_meetings', 'organizer_authority_at')) {
                $table->timestamp('organizer_authority_at')->nullable()->after('organizer_authority_by');
            }
            if (! Schema::hasColumn('mida_meetings', 'organizer_authority_version')) {
                $table->string('organizer_authority_version', 64)->nullable()->after('organizer_authority_at');
            }
            if (! Schema::hasColumn('mida_meetings', 'organizer_authority_revoked_at')) {
                $table->timestamp('organizer_authority_revoked_at')->nullable()->after('organizer_authority_version');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('mida_meetings')) {
            return;
        }
        Schema::table('mida_meetings', function (Blueprint $table) {
            foreach (['organizer_authority_revoked_at', 'organizer_authority_version', 'organizer_authority_at', 'organizer_authority_by'] as $column) {
                if (Schema::hasColumn('mida_meetings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
