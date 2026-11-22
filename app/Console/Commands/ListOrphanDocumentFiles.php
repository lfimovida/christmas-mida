<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * LF-100203 — ficheiros de documentos no disco que já nenhuma linha aponta.
 *
 * Até ao LF-100657/LF-100203, apagar um pai (um formando, um processo antigo,
 * SQL direto ou o phpMyAdmin) podia levar a linha `documents` por cascata e
 * deixar o ficheiro no disco, sem ponteiro que o encontrasse. Este comando
 * mede o que já lá está: SÓ LISTA, nunca apaga. Decidir o que fazer com a
 * lista é de uma pessoa.
 *
 * Órfão = ficheiro nas pastas dos documentos (DIRECTORIES), nos discos
 * `private` e `public`, cujo caminho não aparece em NENHUMA coluna de caminho
 * da base de dados: qualquer coluna de texto com «path», «file» ou «url» no
 * nome, em qualquer tabela (não só `documents`: house_images, recibos,
 * vídeos da Academia, etc. guardam caminhos nas mesmas pastas). Um URL antigo
 * «…/storage/<caminho>» conta como o caminho, e um valor em JSON conta com
 * cada texto lá dentro. É de propósito largo: na dúvida
 * um ficheiro conta como usado. Mesmo assim é uma heurística (um caminho numa
 * coluna com outro nome não é visto): antes de apagar alguma coisa da lista,
 * uma pessoa confirma ficheiro a ficheiro. Ficheiros com menos de --min-age
 * minutos ficam de fora (uploads a meio).
 */
class ListOrphanDocumentFiles extends Command
{
    protected $signature = 'documents:orphan-files
                            {--json : Escreve o resultado completo em JSON}
                            {--limit=50 : Quantos caminhos mostrar na consola}
                            {--min-age=60 : Ignora ficheiros alterados há menos de N minutos (uploads a meio)}';

    protected $description = 'Lista (não apaga) os ficheiros de documentos no disco sem linha na base de dados (LF-100203).';

    /** As pastas de topo onde os documentos são guardados (documents.path em prod, 13/11). */
    public const DIRECTORIES = ['documents', 'proposals', 'academy', 'commissions'];

    public const DISKS = ['private', 'public'];

    public function handle(): int
    {
        $referenced = $this->referencedPaths();
        // An upload writes the file before its row commits (contracts, client
        // email attachments, generated videos): a young file is not an orphan yet.
        $cutoff = now()->subMinutes(max(0, (int) $this->option('min-age')))->getTimestamp();
        $skippedYoung = 0;

        $orphans = [];
        foreach (self::DISKS as $disk) {
            $storage = Storage::disk($disk);
            foreach (self::DIRECTORIES as $directory) {
                if (! $storage->directoryExists($directory)) {
                    continue;
                }
                foreach ($storage->allFiles($directory) as $path) {
                    if (isset($referenced[$path])) {
                        continue;
                    }
                    if ($storage->lastModified($path) > $cutoff) {
                        $skippedYoung++;
                        continue;
                    }
                    $orphans[] = [
                        'disk' => $disk,
                        'path' => $path,
                        'bytes' => (int) $storage->size($path),
                    ];
                }
            }
        }

        $summary = [];
        foreach ($orphans as $orphan) {
            $key = $orphan['disk'].':'.strtok($orphan['path'], '/');
            $summary[$key] ??= ['disk' => $orphan['disk'], 'directory' => strtok($orphan['path'], '/'), 'files' => 0, 'bytes' => 0];
            $summary[$key]['files']++;
            $summary[$key]['bytes'] += $orphan['bytes'];
        }
        ksort($summary);

        if ($this->option('json')) {
            $this->line(json_encode([
                'orphans' => count($orphans),
                'skipped_recent' => $skippedYoung,
                'scanned_at' => now()->toIso8601String(),
                'bytes' => array_sum(array_column($orphans, 'bytes')),
                'summary' => array_values($summary),
                'files' => $orphans,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info(count($orphans).' ficheiro(s) sem linha na base de dados, '.$this->humanBytes(array_sum(array_column($orphans, 'bytes'))).'. Nada foi apagado.');
        $this->line('Varrido às '.now()->format('Y-m-d H:i').'; '.$skippedYoung.' ficheiro(s) recente(s) ignorado(s) (--min-age).');
        if ($summary !== []) {
            $this->table(['Disco', 'Pasta', 'Ficheiros', 'Tamanho'], array_map(
                fn ($row) => [$row['disk'], $row['directory'], $row['files'], $this->humanBytes($row['bytes'])],
                array_values($summary)
            ));
            $limit = max(0, (int) $this->option('limit'));
            foreach (array_slice($orphans, 0, $limit) as $orphan) {
                $this->line($orphan['disk'].': '.$orphan['path']);
            }
            if (count($orphans) > $limit) {
                $this->line('… e mais '.(count($orphans) - $limit).' (use --json para a lista completa).');
            }
        }

        return self::SUCCESS;
    }

    /** @return array<string, true> every stored path, from every path-like text column */
    private function referencedPaths(): array
    {
        $columns = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->whereIn('DATA_TYPE', ['varchar', 'char', 'text', 'tinytext', 'mediumtext', 'longtext', 'json'])
            ->where(function ($q) {
                $q->where('COLUMN_NAME', 'like', '%path%')
                    ->orWhere('COLUMN_NAME', 'like', '%file%')
                    ->orWhere('COLUMN_NAME', 'like', '%url%');
            })
            ->get(['TABLE_NAME', 'COLUMN_NAME']);

        $paths = [];
        foreach ($columns as $column) {
            DB::table($column->TABLE_NAME)
                ->whereNotNull($column->COLUMN_NAME)
                ->where($column->COLUMN_NAME, '<>', '')
                ->select($column->COLUMN_NAME.' as v')
                ->distinct()
                ->orderBy('v')
                ->chunk(2000, function ($rows) use (&$paths) {
                    foreach ($rows as $row) {
                        $this->remember((string) $row->v, $paths);
                    }
                });
        }

        return $paths;
    }

    /** A stored value: a path, an old /storage URL, or JSON holding either. */
    private function remember(string $value, array &$paths): void
    {
        $first = ltrim($value)[0] ?? '';
        if ($first === '[' || $first === '{') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                array_walk_recursive($decoded, function ($item) use (&$paths) {
                    if (is_string($item) && $item !== '') {
                        $this->remember($item, $paths);
                    }
                });

                return;
            }
        }
        foreach (array_unique([$value, rawurldecode($value)]) as $candidate) {
            $paths[ltrim($candidate, '/')] = true;
            $at = strpos($candidate, '/storage/');
            if ($at !== false) {
                $paths[substr($candidate, $at + strlen('/storage/'))] = true;
            }
        }
    }

    private function humanBytes(int $bytes): string
    {
        return $bytes >= 1048576
            ? number_format($bytes / 1048576, 1, ',', ' ').' MB'
            : number_format($bytes / 1024, 0, ',', ' ').' KB';
    }
}
