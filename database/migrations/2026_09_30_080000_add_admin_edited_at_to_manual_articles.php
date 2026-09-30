<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100437 — marca «editado em /admin/manual». Os seeders do manual correm em
 * cada arranque e passam a deixar em paz os artigos com esta marca.
 *
 * Coluna própria e SEM chave estrangeira, de propósito: o updated_by é
 * nullOnDelete, e apagar o utilizador que editou (DELETE /perfil) destrancava
 * o artigo e o arranque seguinte voltava a reescrevê-lo.
 *
 * Preenchimento inicial. Até aqui cada arranque reescrevia o corpo e o estado
 * dos artigos com .md, por isso uma edição antiga do admin já se perdeu e só
 * existe hoje o que foi editado depois do último arranque. Tranca-se o artigo
 * que tem editor (updated_by) E que:
 *  - não tem .md (o seed nunca lhe mexeu no corpo), ou
 *  - tem corpo ou estado diferentes do que o seed escreveria agora.
 * Um artigo com editor mas igual ao seed não se tranca, porque a edição já se
 * tinha perdido. Assim continua a receber o seed, incluindo a correção de
 * papéis da LF-100416.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Re-executável: o DDL do MySQL não é transacional, e um preenchimento
        // que falhasse a meio deixava a coluna criada sem a migração registada.
        if (! Schema::hasColumn('manual_articles', 'admin_edited_at')) {
            Schema::table('manual_articles', function (Blueprint $table) {
                $table->timestamp('admin_edited_at')->nullable()->after('updated_by');
            });
        }

        $this->backfill();
    }

    /** Público para o teste o exercitar sem DDL (que faria commit da transação do teste). */
    public function backfill(): void
    {
        DB::table('manual_articles')
            ->whereNotNull('updated_by')
            ->orderBy('id')
            ->get(['id', 'slug', 'body', 'status', 'updated_at'])
            ->each(function ($row) {
                $md = database_path("seeders/manual/{$row->slug}.md");
                if (is_file($md) && trim((string) file_get_contents($md)) !== '') {
                    $seedStatus = is_file(public_path("img/manual/{$row->slug}.png")) ? 'published' : 'draft';
                    if ($row->body === file_get_contents($md) && $row->status === $seedStatus) {
                        return;
                    }
                }

                DB::table('manual_articles')->where('id', $row->id)
                    ->update(['admin_edited_at' => $row->updated_at ?? now()]);
            });
    }

    public function down(): void
    {
        Schema::table('manual_articles', function (Blueprint $table) {
            $table->dropColumn('admin_edited_at');
        });
    }
};
