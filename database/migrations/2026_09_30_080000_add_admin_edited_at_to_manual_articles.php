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
 *
 * «Igual ao seed» inclui as versões ANTERIORES do .md. Produção guarda o que o
 * arranque anterior escreveu, e esse .md pode ter mudado desde então (o
 * dashboard.md mudou na LF-1390). Sem isto, esse artigo ficava trancado no
 * texto antigo para sempre.
 */
return new class extends Migration
{
    /**
     * sha256 de cada versão anterior (já commitada) de database/seeders/manual/<slug>.md,
     * com `git log` sobre a pasta a 30/09/2026. A versão atual lê-se do disco.
     */
    public const PREVIOUS_SEED_SHA256 = [
        'dashboard' => ['2c6e68fcf66b50d1c8ff79128ac505a30a3e301846ece31bab4fab9eaa956a4e'],
        'processos-de-credito' => ['b7320a97892f8213d594dc8f33dc0563429ac9c165772f750a57868eda7e0eb8'],
        'simular' => ['74e69b9ce9b7b00eeed72f08a5f645f53e6bcc0f6ecd2a7f8ddce13d6e9f3d2e'],
    ];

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
                    $isSeedBody = $row->body === file_get_contents($md)
                        || in_array(hash('sha256', (string) $row->body), self::PREVIOUS_SEED_SHA256[$row->slug] ?? [], true);
                    if ($isSeedBody && $row->status === $seedStatus) {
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
