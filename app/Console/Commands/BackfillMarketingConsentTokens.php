<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * LF-264 (H-D) — repara consentimentos de marketing que ficaram sem tokens.
 *
 * PORQUÊ ISTO EXISTE. O duplo opt-in do #209 vive nos eventos do modelo
 * `App\Models\MarketingConsent`: `creating` gera o token de confirmação e o de
 * cancelamento de subscrição, `created` manda o email de confirmação. Quem
 * grave a tabela sem passar pelo modelo não dispara nenhum dos dois, e a linha
 * nasce inerte: sem forma de a pessoa confirmar e — o que pesa mais — sem token
 * para responder a um pedido de remoção.
 *
 * Duas situações reais produzem essas linhas:
 *  - a janela em que a migração já correu mas o código do #209 ainda não estava
 *    publicado (em produção as migrações são aplicadas à mão), em que o
 *    simulador grava pelo query builder; e
 *  - a forma intermédia da tabela criada só pelo #195, sem as colunas do duplo
 *    opt-in — as linhas escritas aí ficam sem tokens porque as colunas ainda
 *    não existiam, e só o #209 as acrescenta.
 *
 * Este comando fecha as duas: gera os tokens em falta com a mesma forma e a
 * mesma garantia de unicidade do modelo, e com `--send` manda a confirmação que
 * essas linhas nunca receberam.
 *
 * SEGURANÇA DO ALCANCE. Só toca em linhas que são um opt-in por confirmar
 * (`consented = 1`, `confirmed_at` a NULL, `withdrawn_at` a NULL) e a que falte
 * pelo menos um token. Nunca reescreve um token existente, nunca toca numa
 * recusa (que não deve ter tokens: é lista de supressão), nunca toca numa linha
 * já confirmada nem numa já cancelada.
 *
 * O ENVIO É DELEGADO AO MODELO. `--send` chama
 * `MarketingConsent::sendConfirmationEmail()`, que passa pelo
 * EmailNotificationService (regra do projeto: nenhum email sai fora das
 * Definições de Email) e traz consigo a supressão, o intervalo entre envios e a
 * marcação de `confirmation_sent_at`. Sem o modelo publicado, `--send` não faz
 * nada — e diz-se porquê, em vez de inventar aqui um segundo caminho de envio.
 */
class BackfillMarketingConsentTokens extends Command
{
    protected $signature = 'marketing:backfill-consent-tokens
                            {--send : Also send the double opt-in confirmation these rows never got}
                            {--dry-run : Report what would change without writing}
                            {--limit=0 : Process at most this many rows (0 = no limit)}';

    protected $description = 'Mint the missing double opt-in tokens on marketing consents written without the model (LF-264 H-D)';

    private const TABLE = 'marketing_consents';

    private const MODEL = 'App\\Models\\MarketingConsent';

    public function handle(): int
    {
        if (! Schema::hasTable(self::TABLE)) {
            $this->components->error('A tabela '.self::TABLE.' não existe — nada a reparar (#195/#209 por aplicar).');

            return self::SUCCESS;
        }

        $columns = array_values(array_filter(
            ['token', 'unsubscribe_token'],
            fn (string $column) => Schema::hasColumn(self::TABLE, $column)
        ));

        if ($columns === []) {
            $this->components->error(
                'A tabela '.self::TABLE.' ainda não tem as colunas do duplo opt-in. '
                .'Aplicar a migração do #209 (add_double_optin_to_marketing_consents) e voltar a correr.'
            );

            return self::FAILURE;
        }

        if (count($columns) < 2) {
            $this->components->warn('Só existe a coluna `'.$columns[0].'` — a outra será preenchida quando a migração do #209 a criar.');
        }

        $dryRun = (bool) $this->option('dry-run');
        $limit = max(0, (int) $this->option('limit'));

        $rows = $this->pendingRows($columns, $limit);

        if ($rows->isEmpty()) {
            $this->components->info('Nenhum consentimento por reparar.');

            return self::SUCCESS;
        }

        $this->components->info($rows->count().' consentimento(s) sem tokens'.($dryRun ? ' (simulação, nada é gravado)' : '').'.');

        $repaired = 0;

        foreach ($rows as $row) {
            $update = [];

            foreach ($columns as $column) {
                if (blank($row->{$column} ?? null)) {
                    $update[$column] = $this->freshToken($column);
                }
            }

            if ($update === []) {
                continue;
            }

            $this->line('  #'.$row->id.'  '.$row->email.'  → '.implode(', ', array_keys($update)));

            if ($dryRun) {
                $repaired++;

                continue;
            }

            DB::table(self::TABLE)->where('id', $row->id)->update($update + ['updated_at' => now()]);
            $repaired++;
        }

        $this->components->info($repaired.' linha(s) '.($dryRun ? 'a reparar' : 'reparada(s)').'.');

        if ($this->option('send')) {
            $this->sendPendingConfirmations($rows->pluck('id')->all(), $dryRun);
        }

        return self::SUCCESS;
    }

    /**
     * Opt-ins por confirmar a que falte pelo menos um dos tokens. `blank`
     * inclui a string vazia de propósito: uma coluna acabada de acrescentar
     * traz NULL, mas um insert à mão pode ter deixado ''.
     */
    private function pendingRows(array $columns, int $limit): \Illuminate\Support\Collection
    {
        $query = DB::table(self::TABLE)
            ->where('consented', true)
            ->whereNull('confirmed_at')
            ->whereNull('withdrawn_at')
            ->where(function ($q) use ($columns) {
                foreach ($columns as $column) {
                    $q->orWhereNull($column)->orWhere($column, '');
                }
            })
            ->orderBy('id');

        if ($limit > 0) {
            $query->limit($limit);
        }

        return $query->get();
    }

    /** O mesmo sorteio-até-ser-único do modelo (#209 `freshToken()`). */
    private function freshToken(string $column): string
    {
        do {
            $token = Str::random(64);
        } while (DB::table(self::TABLE)->where($column, $token)->exists());

        return $token;
    }

    /**
     * A confirmação que estas linhas nunca receberam, pelo caminho normal do
     * modelo — com a gestão de supressão/intervalo/registo que ele já tem.
     */
    private function sendPendingConfirmations(array $ids, bool $dryRun): void
    {
        $model = self::MODEL;

        if (! class_exists($model)) {
            $this->components->warn(
                '`--send` ignorado: a classe '.$model.' não está publicada. '
                .'Os tokens já ficaram gravados; voltar a correr com --send depois do deploy do #209.'
            );

            return;
        }

        if ($dryRun) {
            $this->components->info('Simulação: '.count($ids).' confirmação(ões) seriam enviadas.');

            return;
        }

        $sent = 0;

        foreach ($model::query()->whereIn('id', $ids)->get() as $consent) {
            try {
                $consent->sendConfirmationEmail();
                $sent++;
            } catch (\Throwable $e) {
                $this->components->warn('Falha ao enviar a confirmação do #'.$consent->id.': '.$e->getMessage());
            }
        }

        $this->components->info($sent.' confirmação(ões) pedida(s) ao serviço de email.');
    }
}
