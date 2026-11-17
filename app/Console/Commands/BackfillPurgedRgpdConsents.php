<?php

namespace App\Console\Commands;

use App\Models\ProposalRgpdConsent;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * LF-100502 — consentimentos purgados antes de 31/08 com o NIF real.
 *
 * A retirada só passou a anular `client_nif` em 47498a343 (31/08), e os campos
 * da empresa (LF-1494) e a despromoção do marketing (LF-225) vieram depois. As
 * linhas anonimizadas antes têm o nome «Removido» mas guardam o NIF (e às
 * vezes o resto): um dado pessoal que devia ter saído, e que impede o
 * RgpdConsentWithdrawalService::isAnonymised() de as reconhecer como já
 * retiradas.
 *
 * Alvo = linha com client_name = PURGED_PLACEHOLDER, num processo onde há uma
 * retirada registada (algum consentimento do processo com rejected_at), em que
 * pelo menos um campo difere do que a retirada escreve HOJE
 * (RgpdConsentWithdrawalService::consentAnonymisationChanges). Um «Removido»
 * sem retirada no processo (ou sem processo) não é explicável por esta purga:
 * é contado à parte e não é tocado.
 *
 * Sem `--apply` só conta (nada é escrito). Com `--apply` volta a selecionar
 * dentro da transação e escreve linha a linha, por id. Em MyISAM a transação
 * não protege nada; cada linha é um único UPDATE e voltar a correr é seguro
 * (só apanha o que ainda difere).
 */
class BackfillPurgedRgpdConsents extends Command
{
    protected $signature = 'rgpd:backfill-purged-consents
                            {--apply : Escreve de facto (sem isto, só conta)}
                            {--dry-run : Só conta (é o comportamento por omissão)}';

    protected $description = 'Anula o NIF e os restantes campos pessoais dos consentimentos purgados antes de 31/08 (LF-100502). Sem --apply só conta.';

    private const SAMPLE_SIZE = 10;

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && $this->option('dry-run')) {
            $this->error('--apply e --dry-run juntos: escolhe um.');

            return self::FAILURE;
        }

        $before = $this->scan();
        $this->report('Consentimentos purgados com dados por anular (antes)', $before);

        if (! $apply) {
            $this->line('Dry-run: nada foi escrito. Corre com --apply para anonimizar ' . count($before['ids']) . ' linha(s).');
            $this->log('dry-run', $before, 0);

            return self::SUCCESS;
        }

        if ($before['ids'] === []) {
            $this->info('Nada a anonimizar.');
            $this->log('apply', $before, 0);

            return self::SUCCESS;
        }

        $updated = DB::transaction(function () {
            // Re-selecionado aqui dentro: escreve-se o que é alvo AGORA.
            $now = $this->scan();
            $updated = 0;
            foreach (array_chunk($now['ids'], 500) as $batch) {
                ProposalRgpdConsent::whereIn('id', $batch)->get()->each(function (ProposalRgpdConsent $c) use (&$updated) {
                    $c->update(RgpdConsentWithdrawalService::consentAnonymisationChanges($c));
                    $updated++;
                });
            }

            return $updated;
        });

        $after = $this->scan();
        $this->report('Consentimentos purgados com dados por anular (depois)', $after);
        $this->info("Anonimizadas {$updated} linha(s) de proposal_rgpd_consents.");
        $this->log('apply', $before, $updated);

        return self::SUCCESS;
    }

    /**
     * @return array{ids: array<int>, fields: array<string,int>, skipped: int}
     */
    private function scan(): array
    {
        $withdrawnProposals = ProposalRgpdConsent::query()
            ->whereNotNull('rejected_at')
            ->whereNotNull('proposal_id')
            ->distinct()
            ->pluck('proposal_id')
            ->flip();

        $ids = [];
        $fields = [];
        $skipped = 0;

        ProposalRgpdConsent::query()
            ->where('client_name', RgpdConsentWithdrawalService::PURGED_PLACEHOLDER)
            ->chunkById(500, function ($rows) use ($withdrawnProposals, &$ids, &$fields, &$skipped) {
                foreach ($rows as $c) {
                    $pending = $this->pendingFields($c);
                    if ($pending === []) {
                        continue;
                    }
                    if ($c->proposal_id === null || ! isset($withdrawnProposals[$c->proposal_id])) {
                        $skipped++;

                        continue;
                    }
                    $ids[] = (int) $c->id;
                    foreach ($pending as $field) {
                        $fields[$field] = ($fields[$field] ?? 0) + 1;
                    }
                }
            });

        ksort($fields);

        return ['ids' => $ids, 'fields' => $fields, 'skipped' => $skipped];
    }

    /** @return array<string> os campos cujo valor difere do que a retirada escreve hoje */
    private function pendingFields(ProposalRgpdConsent $c): array
    {
        $pending = [];
        foreach (RgpdConsentWithdrawalService::consentAnonymisationChanges($c) as $field => $value) {
            if ($c->getAttribute($field) !== $value) {
                $pending[] = $field;
            }
        }

        return $pending;
    }

    /** @param array{ids: array<int>, fields: array<string,int>, skipped: int} $scan */
    private function report(string $title, array $scan): void
    {
        $this->info($title . ': ' . count($scan['ids']));
        if ($scan['fields'] !== []) {
            $this->table(['Campo ainda preenchido', 'Linhas'], collect($scan['fields'])->map(fn ($n, $f) => [$f, $n])->values()->all());
        }
        if ($scan['ids'] !== []) {
            $this->line('Ids de exemplo: ' . implode(', ', array_slice($scan['ids'], 0, self::SAMPLE_SIZE)));
        }
        if ($scan['skipped'] > 0) {
            $this->warn("Ignoradas {$scan['skipped']} linha(s) «Removido» sem retirada registada no processo (não tocadas).");
        }
    }

    /** Só contagens: nenhum nome, NIF ou email sai para o log. */
    private function log(string $mode, array $before, int $updated): void
    {
        Log::info('rgpd:backfill-purged-consents', [
            'mode'     => $mode,
            'targets'  => count($before['ids']),
            'fields'   => $before['fields'],
            'skipped'  => $before['skipped'],
            'updated'  => $updated,
        ]);
    }
}
