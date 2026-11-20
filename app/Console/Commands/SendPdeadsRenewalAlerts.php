<?php

namespace App\Console\Commands;

use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Support\MailCircuitBreaker;
use App\Support\PdeadsRenewal;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * LF-1654 — avisa a Diretora Financeira de quem ENTROU na janela de renovação
 * do curso PDEADS e de quem ficou com o curso EXPIRADO.
 *
 * Uma vez por pessoa e por validade: o registo é a DATA DE VALIDADE avisada,
 * gravada em `pdeads_renewal_warned_expiry` / `pdeads_expiry_notified_on`.
 * Quando a validade muda — data de curso nova na ficha, ou outro número de
 * meses nas Definições Gerais — os dois avisos voltam a armar-se sozinhos.
 *
 * Os destinatários, o sininho e o email são os de Admin → Definições de Email
 * (tipo `pdeads_renewal`). Desligado lá, nada sai e o registo NÃO avança: ao
 * religar, os avisos em dívida saem no dia seguinte.
 *
 * LF-100704 — o aviso sai a cada destinatária em separado. Se só algumas o
 * recebem, o registo avança (quem recebeu não volta a receber) e as que
 * falharam ficam em `general_settings.pdeads_renewal_retry` (só ids, tipo e
 * validade; sem nomes; uma destinatária por endereço fica como hash, nunca o
 * endereço): nas corridas seguintes repete-se só para elas, até receberem,
 * saírem das Definições de Email ou passarem RETRY_DAYS dias.
 * Se ninguém recebe, nada avança e tudo sai no dia seguinte, como antes.
 *
 * Limite conhecido: o sininho é gravado antes do email, por isso uma
 * utilizadora cuja caixa continua a falhar vê-o a cada tentativa — até
 * RETRY_DAYS vezes para o mesmo aviso (o dia do aviso e as repetições).
 */
class SendPdeadsRenewalAlerts extends Command
{
    protected $signature = 'pdeads:renewal-alerts
        {--date= : «Hoje» (Y-m-d), para testes}
        {--dry-run : Mostra quem seria avisado, sem enviar}';

    protected $description = 'Avisa a Diretora Financeira de cursos PDEADS a renovar e expirados (LF-1654)';

    public const RETRY_SETTING = 'pdeads_renewal_retry';

    /** Uma morada que falha sempre não pode receber tentativas para sempre. */
    public const RETRY_DAYS = 7;

    /**
     * A chave guardada no registo de repetições: `user:<id>` como está; um
     * endereço (`mail:<endereço>`) vira um HMAC com a APP_KEY, para não guardar
     * um email nas Definições Gerais. Rodar a APP_KEY só faz cair as repetições
     * por endereço pendentes (no máximo RETRY_DAYS dias).
     */
    public static function storedKey(string $key): string
    {
        return str_starts_with($key, 'mail:')
            ? 'mailh:' . hash_hmac('sha256', substr($key, 5), (string) config('app.key'))
            : $key;
    }

    public function handle(): int
    {
        $today = $this->option('date')
            ? Carbon::parse((string) $this->option('date'), 'Europe/Lisbon')->startOfDay()
            : PdeadsRenewal::today();
        $dryRun = (bool) $this->option('dry-run');

        $buckets = PdeadsRenewal::buckets($today);

        // A validade guardada no registo é a de hoje? Então já foi avisado.
        $expired = array_values(array_filter(
            $buckets['expired'],
            fn (array $row) => $row['expiry_notified_on'] !== $row['expires_on'],
        ));
        $entering = array_values(array_filter(
            $buckets['expiring'],
            fn (array $row) => $row['warned_expiry'] !== $row['expires_on'],
        ));

        $retries = $this->pendingRetries($today, $dryRun);

        if ($expired === [] && $entering === [] && $retries === []) {
            $this->info('Sem avisos PDEADS novos.');

            return self::SUCCESS;
        }

        foreach (['expirado' => $expired, 'a renovar' => $entering] as $label => $rows) {
            foreach ($rows as $row) {
                $this->line("  • {$row['name']} ({$label}, expira {$row['expires_on']})");
            }
        }
        foreach ($retries as $retry) {
            $this->line('  ↻ por repetir desde ' . $retry['since'] . ': ' . count($retry['rows']) . ' pessoa(s) para ' . count($retry['recipients']) . ' destinatária(s)');
        }

        if ($dryRun) {
            return self::SUCCESS;
        }

        if (! EmailNotificationService::isEnabled('pdeads_renewal')) {
            $this->warn("O aviso 'pdeads_renewal' está desligado nas Definições de Email — nada foi enviado.");

            return self::SUCCESS;
        }

        // Servidor de email em baixo: nem sininho nem email; o registo não
        // avança e a corrida de amanhã envia (o sininho sozinho hoje e o email
        // amanhã repetia o sininho).
        if (MailCircuitBreaker::shouldPostpone()) {
            $this->warn('Aviso PDEADS adiado: ' . MailCircuitBreaker::reason() . '.');

            return self::SUCCESS;
        }

        $retries = $this->resend($retries, $buckets);

        if ($expired === [] && $entering === []) {
            $this->saveRetries($retries);

            return self::SUCCESS;
        }

        $outcome = $this->sendToEach($this->payload($expired, $entering));

        if ($outcome['delivered'] !== [] && $outcome['failed'] !== []) {
            $retries[] = [
                'since' => $today->toDateString(),
                'recipients' => $outcome['failed'],
                'rows' => [
                    ...array_map(fn (array $row) => ['id' => $row['id'], 'kind' => 'expired', 'expires_on' => $row['expires_on']], $expired),
                    ...array_map(fn (array $row) => ['id' => $row['id'], 'kind' => 'entering', 'expires_on' => $row['expires_on']], $entering),
                ],
            ];
            Log::warning('Aviso PDEADS entregue a ' . count($outcome['delivered']) . ' de ' . (count($outcome['delivered']) + count($outcome['failed'])) . ' destinatária(s); repete-se só para as que falharam.');
        }
        $this->saveRetries($retries);

        if ($outcome['delivered'] === []) {
            // Sem destinatários ou falha de envio: fica para amanhã.
            Log::warning('Aviso de renovação PDEADS não entregue; volta a tentar na próxima corrida.');
            $this->warn('Aviso PDEADS não entregue.');

            return self::SUCCESS;
        }

        // Condicionado à data do curso lida no início: se alguém gravou uma
        // data nova durante a corrida, a validade nova não fica «já avisada».
        foreach ($expired as $row) {
            User::whereKey($row['id'])->whereDate('pdeads_course_on', $row['course_on'])->update([
                'pdeads_expiry_notified_on' => $row['expires_on'],
                // Já expirado: o aviso «a aproximar-se» desta validade deixou de ter sentido.
                'pdeads_renewal_warned_expiry' => $row['expires_on'],
            ]);
        }
        foreach ($entering as $row) {
            User::whereKey($row['id'])->whereDate('pdeads_course_on', $row['course_on'])->update([
                'pdeads_renewal_warned_expiry' => $row['expires_on'],
            ]);
        }

        $this->info('Aviso PDEADS enviado: ' . count($expired) . ' expirado(s), ' . count($entering) . ' a renovar.');

        return self::SUCCESS;
    }

    private function payload(array $expired, array $entering): array
    {
        return [
            'expired' => array_map(fn (array $row) => $this->payloadRow($row), $expired),
            'entering' => array_map(fn (array $row) => $this->payloadRow($row), $entering),
            'validity_months' => PdeadsRenewal::validityMonths(),
            'warning_days' => PdeadsRenewal::warningDays(),
            'url' => route('pdeads.eligible') . '#renovacao',
        ];
    }

    /**
     * Um envio por destinatária (as outras ficam em skipRecipientKeys), para
     * saber quem recebeu. Continua tudo a passar pelas Definições de Email.
     *
     * @param  list<string>|null  $only  só estas chaves guardadas (storedKey; as que ainda lá estão)
     * @return array{delivered: list<string>, failed: list<string>}  chaves guardadas
     */
    private function sendToEach(array $payload, ?array $only = null): array
    {
        $keys = EmailNotificationService::recipientKeys('pdeads_renewal');
        $outcome = ['delivered' => [], 'failed' => []];

        foreach ($keys as $key) {
            $stored = self::storedKey($key);
            if ($only !== null && ! in_array($stored, $only, true)) {
                continue;
            }
            $ok = EmailNotificationService::send('pdeads_renewal', $payload, skipRecipientKeys: array_values(array_diff($keys, [$key])));
            $outcome[$ok ? 'delivered' : 'failed'][] = $stored;
        }

        return $outcome;
    }

    /**
     * As repetições guardadas, sem as que passaram RETRY_DAYS (essas caem com
     * um aviso no log, menos numa corrida --dry-run, que não muda nada).
     *
     * @return list<array{since: string, recipients: list<string>, rows: list<array{id: int, kind: string, expires_on: string}>}>
     */
    private function pendingRetries(Carbon $today, bool $dryRun): array
    {
        $stored = GeneralSetting::getValue(self::RETRY_SETTING, []);
        $kept = [];
        foreach (is_array($stored) ? $stored : [] as $retry) {
            if (! is_array($retry) || empty($retry['since']) || empty($retry['recipients']) || empty($retry['rows'])) {
                continue;
            }
            if (Carbon::parse($retry['since'], 'Europe/Lisbon')->startOfDay()->addDays(self::RETRY_DAYS)->lte($today)) {
                if (! $dryRun) {
                    Log::warning('Aviso PDEADS: ' . count($retry['recipients']) . ' destinatária(s) sem o aviso de ' . $retry['since'] . ' ao fim de ' . self::RETRY_DAYS . ' dias; deixa de se repetir.');
                }

                continue;
            }
            $kept[] = $retry;
        }

        if (! $dryRun && $kept !== $stored && $stored !== []) {
            $this->saveRetries($kept);
        }

        return $kept;
    }

    /**
     * Repete cada aviso pendente só às destinatárias que falharam, com os dados
     * de hoje. Uma pessoa cuja validade mudou entretanto sai (a data nova volta
     * a armar os avisos normais). Devolve o que continua por entregar.
     */
    private function resend(array $retries, array $buckets): array
    {
        $today = [];
        foreach ([...$buckets['expired'], ...$buckets['expiring']] as $row) {
            $today[$row['id']] = $row;
        }

        $left = [];
        foreach ($retries as $retry) {
            $rows = ['expired' => [], 'entering' => []];
            foreach ($retry['rows'] as $stored) {
                $row = $today[$stored['id']] ?? null;
                if ($row !== null && $row['expires_on'] === $stored['expires_on'] && isset($rows[$stored['kind']])) {
                    $rows[$stored['kind']][] = $row;
                }
            }
            if ($rows['expired'] === [] && $rows['entering'] === []) {
                continue;
            }

            $outcome = $this->sendToEach($this->payload($rows['expired'], $rows['entering']), $retry['recipients']);
            if ($outcome['failed'] !== []) {
                $left[] = ['recipients' => $outcome['failed']] + $retry;
            }
            if ($outcome['delivered'] !== []) {
                $this->info('Aviso PDEADS repetido para ' . count($outcome['delivered']) . ' destinatária(s).');
            }
        }

        return $left;
    }

    private function saveRetries(array $retries): void
    {
        // Nada pendente e nada guardado: não cria a linha.
        if ($retries === [] && ! GeneralSetting::where('key', self::RETRY_SETTING)->exists()) {
            return;
        }

        GeneralSetting::updateOrCreate(
            ['key' => self::RETRY_SETTING],
            ['value' => json_encode(array_values($retries)), 'type' => 'json'],
        );
    }

    private function payloadRow(array $row): array
    {
        return [
            'user_id' => $row['id'],
            'name' => $row['name'],
            'role' => $row['role'],
            'course_on' => Carbon::parse($row['course_on'])->format('d/m/Y'),
            'expires_on' => Carbon::parse($row['expires_on'])->format('d/m/Y'),
            'days_left' => $row['days_left'],
        ];
    }
}
