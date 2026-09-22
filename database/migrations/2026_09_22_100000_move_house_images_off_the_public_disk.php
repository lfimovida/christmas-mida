<?php

use App\Models\HouseImage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * LF-1421 — tira as fotografias dos imóveis do disco público.
 *
 * Até aqui `house_images.image_path` guardava um URL de `/storage/…` e o
 * ficheiro estava em `storage/app/public`, servido pelo servidor web sem
 * autenticação: qualquer pessoa com o URL abria a fotografia de qualquer
 * imóvel — incluindo imóveis desativados e processos que nunca foram
 * anunciados.
 *
 * Esta migração:
 *  1. acrescenta `stored_path` (o caminho relativo real) e `disk`;
 *  2. preenche-os a partir do `image_path`, **nas duas formas em que ele
 *     aparece** — `/storage/…` e o URL absoluto que `Storage::url()` devolve
 *     quando o disco por omissão é o `public` (ver
 *     `HouseImage::relativePathFromLegacy`);
 *  3. **move os ficheiros** para o disco privado, e confirma que o original
 *     desapareceu (`Storage::delete()` tem `'throw' => false` e o valor de
 *     retorno não chega: verifica-se com `exists()`);
 *  4. **mede-se a si própria** no fim (`HouseImage::publicDiskAudit`) e grita
 *     no log se sobrou alguma coisa.
 *
 * O ponto 4 é o que a distingue da primeira versão. Uma correcção de
 * privacidade que só sabe dizer «tudo o que tentei correu bem» não sabe dizer
 * nada: uma linha numa forma inesperada nem sequer era escolhida, e a fuga
 * sobrevivia ao deploy sem uma linha de log. Para verificar depois de um
 * deploy: `php artisan imoveis:auditar-fotografias`.
 *
 * As linhas cujo `image_path` é um caminho estático do repositório
 * (`img/house/house-1.png`, semeadas pelo HousesSeeder) ficam como estão: não
 * são ficheiros de cliente, são imagens de demonstração versionadas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('house_images', function (Blueprint $table) {
            if (! Schema::hasColumn('house_images', 'stored_path')) {
                $table->string('stored_path')->nullable()->after('image_path');
            }
            if (! Schema::hasColumn('house_images', 'disk')) {
                $table->string('disk', 32)->nullable()->after('stored_path');
            }
        });

        // `image_path` deixa de ser obrigatório: as fotografias novas só têm
        // `stored_path`, e o URL é a rota controlada.
        Schema::table('house_images', function (Blueprint $table) {
            $table->string('image_path')->nullable()->change();
        });

        $stuck = [];

        DB::table('house_images')
            ->whereNull('stored_path')
            ->whereNotNull('image_path')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$stuck) {
                foreach ($rows as $row) {
                    // A MESMA função que a auditoria usa para decidir se uma
                    // linha ficou por migrar. Duas leituras diferentes de
                    // «isto é um ficheiro nosso» dariam uma migração que se
                    // dá por completa sobre linhas que nem olhou.
                    $relative = HouseImage::relativePathFromLegacy($row->image_path);

                    if ($relative === null) {
                        continue; // imagem estática do repositório
                    }

                    $disk = 'public';

                    if (Storage::disk('public')->exists($relative)) {
                        try {
                            if (Storage::disk('private')->put($relative, Storage::disk('public')->get($relative))) {
                                @chmod(Storage::disk('private')->path($relative), 0600);
                                Storage::disk('public')->delete($relative);

                                // `delete()` não levanta excepção quando falha.
                                // Sem esta confirmação, a linha ficava a dizer
                                // «private», a rota servia do privado, e o
                                // original continuava público — a fuga intacta
                                // e invisível.
                                if (! Storage::disk('public')->exists($relative)) {
                                    $disk = 'private';
                                }
                            }
                        } catch (\Throwable $e) {
                            Log::warning('LF-1421: falha a mover fotografia de imóvel', [
                                'path' => $relative,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    } else {
                        // Sem ficheiro em lado nenhum: a linha guarda o caminho
                        // na mesma, para a rota devolver 404 em vez de servir o
                        // ficheiro de outra pessoa.
                        $disk = 'private';
                    }

                    if ($disk === 'public') {
                        $stuck[] = $relative;
                    }

                    DB::table('house_images')->where('id', $row->id)->update([
                        'stored_path' => $relative,
                        'disk' => $disk,
                    ]);
                }
            });

        $audit = HouseImage::publicDiskAudit();

        if (! $audit['clean'] || $stuck) {
            Log::error('LF-1421: a migração NÃO deixou o disco público limpo', [
                'linhas_por_migrar' => $audit['rows_left'],
                'ficheiros_ainda_no_disco_publico' => $audit['files_left'],
                'nao_movidos' => count($stuck),
                'exemplos' => array_slice(array_merge($stuck, $audit['examples']), 0, 20),
                'verificar_com' => 'php artisan imoveis:auditar-fotografias',
            ]);
        } else {
            Log::info('LF-1421: fotografias de imóveis fora do disco público', [
                'linhas_por_migrar' => 0,
                'ficheiros_ainda_no_disco_publico' => 0,
            ]);
        }
    }

    /**
     * **Reverter isto republica fotografias.** É por isso que o `down()` não é
     * simétrico.
     *
     * A primeira versão «devolvia o estado anterior» — e para as fotografias
     * carregadas **depois** da migração não há estado anterior: o que fazia era
     * publicá-las. Um `migrate:rollback` (deploy falhado, reversão de
     * emergência) convertia a correcção na fuga, em silêncio: medido, um
     * `curl` anónimo passava a devolver 200 sobre um imóvel com
     * `is_active = false`.
     *
     * Agora:
     *  - devolve ao disco público **apenas** as linhas que já tinham
     *    `image_path` antes do `up()` — que são exactamente as que já lá
     *    estavam;
     *  - e **recusa-se a correr** se existir alguma fotografia nascida
     *    privada (`image_path IS NULL`). Essas não têm representação no
     *    esquema antigo: ou se perdiam, ou se publicavam. Nenhuma das duas é
     *    uma reversão. Quem precise mesmo de reverter apaga-as primeiro, de
     *    propósito e a saber o que está a fazer.
     */
    public function down(): void
    {
        $bornPrivate = DB::table('house_images')
            ->whereNull('image_path')
            ->whereNotNull('stored_path')
            ->count();

        if ($bornPrivate > 0) {
            throw new RuntimeException(
                'Não é possível reverter a LF-1421: há ' . $bornPrivate . ' fotografia(s) de imóveis '
                . 'carregada(s) depois desta migração, que nunca estiveram no disco público. '
                . 'Reverter publicá-las-ia. Apaga-as primeiro se a reversão for mesmo necessária.'
            );
        }

        DB::table('house_images')
            ->whereNotNull('stored_path')
            ->whereNotNull('image_path')
            ->orderBy('id')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    if (Storage::disk('private')->exists($row->stored_path)) {
                        Storage::disk('public')->put($row->stored_path, Storage::disk('private')->get($row->stored_path));
                        Storage::disk('private')->delete($row->stored_path);
                    }
                }
            });

        Schema::table('house_images', function (Blueprint $table) {
            $table->dropColumn(['stored_path', 'disk']);
        });
    }
};
