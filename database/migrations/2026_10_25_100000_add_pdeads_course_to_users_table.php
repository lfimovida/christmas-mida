<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1411 — «já fez o curso PDEADS», marcado à mão na ficha da pessoa.
 *
 * Não confundir com `pdeads_eligible_at` (a pessoa PASSOU A PODER fazer o
 * curso, escrito pelo sistema ao atingir os critérios): aquilo é elegibilidade,
 * isto é conclusão. A Academia não regista este curso (os seus módulos são a
 * formação inicial), por isso não há outra fonte para duplicar.
 * `marked_by/marked_at` são o histórico simples: quem fez a última alteração.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'pdeads_course_done')) {
                $table->boolean('pdeads_course_done')->default(false);
            }
            if (!Schema::hasColumn('users', 'pdeads_course_on')) {
                $table->date('pdeads_course_on')->nullable();
            }
            if (!Schema::hasColumn('users', 'pdeads_course_marked_by_id')) {
                $table->foreignId('pdeads_course_marked_by_id')->nullable()->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('users', 'pdeads_course_marked_at')) {
                $table->timestamp('pdeads_course_marked_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'pdeads_course_marked_by_id')) {
                $table->dropConstrainedForeignId('pdeads_course_marked_by_id');
            }
            foreach (['pdeads_course_marked_at', 'pdeads_course_on', 'pdeads_course_done'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
