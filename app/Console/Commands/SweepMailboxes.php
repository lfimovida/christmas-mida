<?php

namespace App\Console\Commands;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Services\ProcessEmail\MailboxRetention;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * LF-100454 — a limpeza diária das caixas de email: a garantia da retenção
 * das linhas de índice (emails sem processo, MailboxRetention::sweep), para
 * TODAS as caixas e utilizadores, seja qual for o estado da caixa. Corre mesmo
 * com o email desligado (PROCESS_EMAIL_ENABLED): o prazo dos dados guardados
 * não depende do interruptor.
 *
 * No dia 1 de cada mês (ou com --report) manda ao Discord (lf-alerts,
 * process_email.size_report_webhook) uma linha com o tamanho: linhas de
 * índice, emails de processo guardados com texto e bytes dos anexos
 * guardados. Só números — nenhum dado de pessoa.
 */
class SweepMailboxes extends Command
{
    protected $signature = 'process-email:sweep-mailboxes {--report : Envia já o resumo de tamanho}';

    protected $description = 'Apaga as linhas de índice da caixa (emails sem processo) fora do prazo, e as de quem desligou ou perdeu o acesso; resumo mensal de tamanho.';

    public function handle(): int
    {
        $stats = MailboxRetention::sweep();
        $this->info("Caixas esquecidas: {$stats['forgotten']}; linhas de índice apagadas pelo prazo: {$stats['pruned']}.");

        if ($this->option('report') || now()->day === 1) {
            $this->sizeReport();
        }

        return self::SUCCESS;
    }

    /** @return array{index_rows: int, stored_bodies: int, attachment_bytes: int} */
    public static function sizeNumbers(): array
    {
        return [
            'index_rows'       => ProcessEmail::whereNull('proposal_id')->count(),
            'stored_bodies'    => ProcessEmail::whereNotNull('proposal_id')->whereNotNull('body_text')->count(),
            'attachment_bytes' => (int) ProcessEmailAttachment::where('status', ProcessEmailAttachment::STATUS_STORED)->sum('size'),
        ];
    }

    private function sizeReport(): void
    {
        $n = self::sizeNumbers();
        $line = sprintf(
            'Email das gestoras (%s): %d linhas de índice; %d emails de processo guardados com texto; %s de anexos guardados.',
            now()->format('m/Y'),
            $n['index_rows'],
            $n['stored_bodies'],
            number_format($n['attachment_bytes'] / (1024 * 1024), 1, ',', ' ') . ' MB',
        );
        $this->line($line);

        $url = trim((string) config('process_email.size_report_webhook'));
        if ($url === '') {
            return;
        }

        try {
            Http::timeout(5)->connectTimeout(3)->post($url, ['content' => $line])->throw();
        } catch (\Throwable $e) {
            // Sem o URL no log (é um segredo).
            Log::warning('Resumo de tamanho do email não enviado ao Discord', ['exception' => get_class($e)]);
        }
    }
}
