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
     * Há dois caminhos, e o **não destrutivo é o primeiro**:
     *
     *  1. **Reverter só o esquema, deixando os ficheiros privados**
     *     (`LF1421_ROLLBACK_KEEP_PRIVATE=1`). Nenhum ficheiro é movido e
     *     nenhuma fotografia é publicada. As fotografias deixam de aparecer —
     *     as colunas que dizem onde estão desaparecem com o esquema — até a
     *     migração voltar a ser aplicada, e aplicá-la outra vez repõe tudo,
     *     porque os bytes nunca saíram do disco privado. **Partir a
     *     apresentação é reversível; publicar não é.**
     *  2. **Reverter a sério**, com as fotografias a voltarem ao disco
     *     público. Só é possível quando *todas* as linhas já lá estiveram —
     *     por isso as que nasceram privadas travam este caminho.
     *
     * Sem o sinalizador, e havendo fotografias nascidas privadas, o `down()`
     * **recusa-se a correr e não toca em ficheiro nenhum**. A mensagem aponta
     * para o caminho 1. Apagar fotografias nunca é o remédio, e não é isso que
     * ela pede.
     */
    public function down(): void
    {
        $keepPrivate = self::keepPrivateRequested();

        $bornPrivate = DB::table('house_images')
            ->whereNull('image_path')
            ->whereNotNull('stored_path')
            ->count();

        if ($bornPrivate > 0 && ! $keepPrivate) {
            throw new RuntimeException(
                'Reverter a LF-1421 publicaria ' . $bornPrivate . ' fotografia(s) de imóveis que nunca '
                . 'estiveram no disco público (foram carregadas depois desta migração). Nada foi alterado.'
                . PHP_EOL . PHP_EOL
                . 'Para reverter SEM publicar nada, reverte só o esquema e deixa os ficheiros no disco privado:'
                . PHP_EOL
                . '    LF1421_ROLLBACK_KEEP_PRIVATE=1 php artisan migrate:rollback'
                . PHP_EOL . PHP_EOL
                . 'As fotografias deixam de aparecer até a migração ser reaplicada — os bytes ficam onde '
                . 'estão, por isso voltar a aplicá-la repõe tudo. Não apagues fotografias para contornar isto.'
            );
        }

        if (! $keepPrivate) {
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
        }

        Schema::table('house_images', function (Blueprint $table) {
            $table->dropColumn(['stored_path', 'disk']);
        });
    }

    /**
     * O sinalizador do caminho não destrutivo, lido nas **três** formas.
     *
     * `env()` não serve aqui: com a configuração em cache (produção) o ficheiro
     * `.env` nem chega a ser carregado e devolveria null — e este sinalizador é
     * precisamente para ser passado à mão na linha de comandos, numa reversão
     * de emergência, que é quando ninguém quer descobrir que não pegou.
     */
    private static function keepPrivateRequested(): bool
    {
        foreach ([$_SERVER, $_ENV] as $bag) {
            if (array_key_exists('LF1421_ROLLBACK_KEEP_PRIVATE', $bag)) {
                return filter_var($bag['LF1421_ROLLBACK_KEEP_PRIVATE'], FILTER_VALIDATE_BOOLEAN);
            }
        }

        $raw = getenv('LF1421_ROLLBACK_KEEP_PRIVATE');

        return $raw !== false && filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }
};
