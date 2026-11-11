<?php

namespace App\Console\Commands;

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
 */
class SendPdeadsRenewalAlerts extends Command
{
    protected $signature = 'pdeads:renewal-alerts
        {--date= : «Hoje» (Y-m-d), para testes}
        {--dry-run : Mostra quem seria avisado, sem enviar}';

    protected $description = 'Avisa a Diretora Financeira de cursos PDEADS a renovar e expirados (LF-1654)';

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

        if ($expired === [] && $entering === []) {
            $this->info('Sem avisos PDEADS novos.');

            return self::SUCCESS;
        }

        foreach (['expirado' => $expired, 'a renovar' => $entering] as $label => $rows) {
            foreach ($rows as $row) {
                $this->line("  • {$row['name']} ({$label}, expira {$row['expires_on']})");
            }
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

        $sent = EmailNotificationService::send('pdeads_renewal', [
            'expired' => array_map(fn (array $row) => $this->payloadRow($row), $expired),
            'entering' => array_map(fn (array $row) => $this->payloadRow($row), $entering),
            'validity_months' => PdeadsRenewal::validityMonths(),
            'warning_days' => PdeadsRenewal::warningDays(),
            'url' => route('pdeads.eligible') . '#renovacao',
        ]);

        if (! $sent) {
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
