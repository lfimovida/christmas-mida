<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * LF-1421 — tira as fotografias dos imóveis do disco público.
 *
 * Até aqui `house_images.image_path` guardava um URL `/storage/houses/…` e o
 * ficheiro estava em `storage/app/public`, servido pelo servidor web sem
 * autenticação: qualquer pessoa com o URL abria a fotografia de qualquer
 * imóvel — incluindo imóveis desativados e processos que nunca foram
 * anunciados.
 *
 * Esta migração:
 *  1. acrescenta `stored_path` (o caminho relativo real) e `disk`;
 *  2. preenche-os a partir do `image_path` das linhas que apontam para
 *     `/storage/…`;
 *  3. **move os ficheiros** para o disco privado.
 *
 * As linhas cujo `image_path` é um caminho estático do repositório
 * (`img/house/house-1.png`, semeadas pelo HousesSeeder) ficam como estão: não
 * são ficheiros de cliente, são imagens de demonstração versionadas.
 *
 * Um ficheiro que não se consiga mover fica com `disk = 'public'` e continua a
 * ser servido pela rota nova (que resolve o disco em que o ficheiro está mesmo)
 * — o pior caso é ficar acessível como antes, nunca deixar de abrir. O log diz
 * quais foram.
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
            ->where('image_path', 'like', '/storage/%')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$stuck) {
                foreach ($rows as $row) {
                    $relative = ltrim(substr($row->image_path, strlen('/storage/')), '/');
                    if ($relative === '') {
                        continue;
                    }

                    $disk = 'public';

                    if (Storage::disk('public')->exists($relative)) {
                        try {
                            $bytes = Storage::disk('public')->get($relative);
                            if (Storage::disk('private')->put($relative, $bytes)) {
                                @chmod(Storage::disk('private')->path($relative), 0600);
                                Storage::disk('public')->delete($relative);
                                $disk = 'private';
                            }
                        } catch (\Throwable $e) {
                            $stuck[] = $relative;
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

        if ($stuck) {
            \Illuminate\Support\Facades\Log::warning(
                'LF-1421: fotografias de imóveis que não saíram do disco público',
                ['count' => count($stuck), 'paths' => array_slice($stuck, 0, 50)]
            );
        }
    }

    public function down(): void
    {
        // Devolve os ficheiros ao disco público para o estado anterior voltar a
        // funcionar (o `image_path` das linhas antigas nunca foi alterado).
        DB::table('house_images')
            ->whereNotNull('stored_path')
            ->where('disk', 'private')
            ->orderBy('id')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    if (Storage::disk('private')->exists($row->stored_path)) {
                        Storage::disk('public')->put($row->stored_path, Storage::disk('private')->get($row->stored_path));
                        Storage::disk('private')->delete($row->stored_path);
                    }
                    if (! $row->image_path) {
                        DB::table('house_images')->where('id', $row->id)
                            ->update(['image_path' => '/storage/' . $row->stored_path]);
                    }
                }
            });

        Schema::table('house_images', function (Blueprint $table) {
            $table->dropColumn(['stored_path', 'disk']);
        });
    }
};
