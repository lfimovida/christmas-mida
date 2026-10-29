<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * LF-100504 — avisos RGPD antigos à equipa com o nome e o email do cliente.
 *
 * Até ao #567 (LF-100375) a retirada deixava `client_name` e `client_email`
 * em `notifications.data` (tipo `rgpd_consent_expired`); a expiração e a
 * recusa escreviam-nos até este PR. Daqui para a frente esses avisos levam só
 * o número do processo e ids; este comando tira as duas chaves das linhas que
 * ficaram de antes.
 *
 * Alvo = linha cujo `data.type` é um dos TYPES e cujo `data.data` tem a chave
 * `client_name` ou `client_email`. Os avisos de consentimento DADO
 * (`rgpd_consent_confirmed`) não entram: esse consentimento pode estar válido.
 *
 * Sem `--apply` só conta (nada é escrito). Com `--apply` volta a selecionar
 * dentro da transação e reescreve só essas linhas, por id. As chaves saem em
 * PHP (json_decode/unset/json_encode, a mesma codificação com que o Laravel
 * grava o sino), o que não depende do JSON_REMOVE do MariaDB/MySQL. Em MyISAM a
 * transação não protege nada; cada linha é um único UPDATE e voltar a correr é
 * seguro (só apanha as linhas que ainda têm as chaves).
 */
class StripRgpdStaffNotificationPii extends Command
{
    /** Tipos de sino de um consentimento que já não está válido. */
    public const TYPES = ['rgpd_consent_expired', 'rgpd_consent_rejected'];

    /** As chaves pessoais que estes avisos levavam. */
    public const PII_KEYS = ['client_name', 'client_email'];

    protected $signature = 'rgpd:strip-staff-notification-pii
                            {--apply : Escreve de facto (sem isto, só conta)}
                            {--dry-run : Só conta (é o comportamento por omissão)}
                            {--chunk=1000 : Linhas lidas de cada vez}';

    protected $description = 'Tira client_name e client_email dos sinos RGPD antigos (expiração, recusa, retirada) (LF-100504). Sem --apply só conta.';

    private const SAMPLE_SIZE = 10;

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && $this->option('dry-run')) {
            $this->error('--apply e --dry-run juntos: escolhe um.');

            return self::FAILURE;
        }
        $chunk = max(100, (int) $this->option('chunk'));

        $before = $this->scan($chunk);
        $this->report('Sinos RGPD com nome/email do cliente (antes)', $before);

        if (! $apply) {
            $this->line('Dry-run: nada foi escrito. Corre com --apply para limpar ' . count($before['ids']) . ' linha(s).');
            $this->log('dry-run', $before, 0);

            return self::SUCCESS;
        }

        if ($before['ids'] === []) {
            $this->info('Nada a limpar.');
            $this->log('apply', $before, 0);

            return self::SUCCESS;
        }

        $updated = DB::transaction(function () use ($chunk) {
            // Re-selecionado aqui dentro: limpa-se o que tem as chaves AGORA.
            $now = $this->scan($chunk);
            $updated = 0;
            foreach (array_chunk($now['ids'], 500) as $batch) {
                foreach (DB::table('notifications')->whereIn('id', $batch)->get(['id', 'data']) as $row) {
                    $data = json_decode((string) $row->data, true);
                    if (! is_array($data) || ! is_array($data['data'] ?? null)) {
                        continue;
                    }
                    foreach (self::PII_KEYS as $key) {
                        unset($data['data'][$key]);
                    }
                    // Um objeto vazio continua objeto (json_encode([]) daria «[]»).
                    if ($data['data'] === []) {
                        $data['data'] = new \stdClass();
                    }
                    $updated += DB::table('notifications')->where('id', $row->id)->update(['data' => json_encode($data)]);
                }
            }

            return $updated;
        });

        $after = $this->scan($chunk);
        $this->report('Sinos RGPD com nome/email do cliente (depois)', $after);
        $this->info("Limpas {$updated} linha(s) de notifications.");
        $this->log('apply', $before, $updated);

        return self::SUCCESS;
    }

    /**
     * @return array{ids: array<string>, counts: array<string,int>}
     */
    private function scan(int $chunk): array
    {
        $ids = [];
        $counts = [];

        // Pré-filtro barato pelo texto; a decisão é feita sobre o JSON descodificado.
        DB::table('notifications')
            ->select(['id', 'data'])
            ->where(function ($q) {
                foreach (self::TYPES as $type) {
                    $q->orWhere('data', 'like', '%' . $type . '%');
                }
            })
            ->chunkById($chunk, function ($rows) use (&$ids, &$counts) {
                foreach ($rows as $row) {
                    $data = json_decode((string) $row->data, true);
                    if (! is_array($data) || ! in_array($data['type'] ?? null, self::TYPES, true)) {
                        continue;
                    }
                    $inner = $data['data'] ?? null;
                    if (! is_array($inner) || array_intersect(self::PII_KEYS, array_keys($inner)) === []) {
                        continue;
                    }
                    $ids[] = (string) $row->id;
                    $category = $data['type'] . ' / ' . ($inner['reason'] ?? 'expirado');
                    $counts[$category] = ($counts[$category] ?? 0) + 1;
                }
            });

        ksort($counts);

        return ['ids' => $ids, 'counts' => $counts];
    }

    /** @param array{ids: array<string>, counts: array<string,int>} $scan */
    private function report(string $title, array $scan): void
    {
        $this->info($title . ': ' . count($scan['ids']));
        if ($scan['counts'] !== []) {
            $this->table(['Tipo / razão', 'Linhas'], collect($scan['counts'])->map(fn ($n, $c) => [$c, $n])->values()->all());
        }
        if ($scan['ids'] !== []) {
            $this->line('Ids de exemplo: ' . implode(', ', array_slice($scan['ids'], 0, self::SAMPLE_SIZE)));
        }
    }

    /** Só contagens: nenhum nome ou email sai para o log. */
    private function log(string $mode, array $before, int $updated): void
    {
        Log::info('rgpd:strip-staff-notification-pii', [
            'mode'    => $mode,
            'targets' => count($before['ids']),
            'counts'  => $before['counts'],
            'updated' => $updated,
        ]);
    }
}
