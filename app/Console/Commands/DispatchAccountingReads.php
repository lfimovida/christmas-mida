<?php

namespace App\Console\Commands;

use App\Jobs\ReadAccountingDocument;
use App\Models\AccountingDocument;
use App\Services\Accounting\AccountingDocumentReader;
use App\Services\Accounting\AccountingEmailCapture;
use App\Services\Accounting\AccountingExtraction;
use App\Support\Features;
use Illuminate\Console\Command;

/**
 * LF-1656 — quem põe os documentos da «Contabilidade» na fila de leitura, com
 * ritmo, e quem arruma os que pararam. Corre a cada minuto.
 *
 *  0. LF-1657: os anexos do email escondidos (por classificar) que não podem
 *     ficar saem (AccountingEmailCapture::purgeHidden): todos, com a flag
 *     desligada ou sem IA configurada; senão, os de mais de 14 dias. É por
 *     isto que o comando corre também com a flag desligada — e só isto.
 *
 *  1. «A ler» há mais de accounting.processing_stale_minutes (worker morto, crash
 *     no OCR) → «por ler», interrompido, com o botão. Não se repete sozinho:
 *     um documento que rebenta o worker rebentava-o outra vez.
 *  2. Despachado há mais de accounting.queued_stale_minutes sem ter sido lido
 *     (job perdido, flag desligada a meio) → volta à fila, gastando uma
 *     tentativa; esgotadas, «por ler», interrompido.
 *  3. Sem IA configurada ou com a leitura em pausa: não despacha nada.
 *  3b. LF-1657: anexos do email ainda `classifying` cuja leitura já acabou (lidos,
 *     ou dados como interrompidos no passo 1) → AccountingEmailCapture::settle.
 *     O job já o faz no fim de cada leitura; isto apanha o que ele não fez.
 *  4. Despacha os documentos «na fila» cuja vez chegou (read_not_before) —
 *     LF-1657: os carregados por ela antes dos anexos do email —, no
 *     máximo accounting.reads_per_minute em voo de cada vez: a quota do Azure é
 *     partilhada com a Mida e a FINE de produção, e um carregamento de 40
 *     documentos não pode ir todo no mesmo minuto.
 */
class DispatchAccountingReads extends Command
{
    protected $signature = 'accounting:dispatch-reads';

    protected $description = 'LF-1656 — põe na fila de leitura, com ritmo, os documentos da Contabilidade e arruma os parados';

    public function handle(AccountingEmailCapture $capture): int
    {
        $purged = $capture->purgeHidden(! Features::accounting() || ! AccountingDocumentReader::configured());
        if ($purged > 0) {
            $this->info("anexos de email escondidos descartados: {$purged}");
        }
        if (! Features::accounting()) {
            return self::SUCCESS;
        }

        $interrupted = AccountingDocument::where('read_status', AccountingDocument::READ_PROCESSING)
            ->where('updated_at', '<', now()->subMinutes((int) config('accounting.processing_stale_minutes', 15)))
            ->update(['read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'interrupted', 'queued_at' => null, 'updated_at' => now()]);

        $max = (int) config('accounting.max_attempts', 4);
        $lost = AccountingDocument::where('read_status', AccountingDocument::READ_PENDING)
            ->whereNotNull('queued_at')
            ->where('queued_at', '<', now()->subMinutes((int) config('accounting.queued_stale_minutes', 30)))
            ->get();
        foreach ($lost as $doc) {
            $attempts = (int) $doc->read_attempts + 1;
            $doc->update($attempts >= $max
                ? ['read_status' => AccountingDocument::READ_FAILED, 'read_error' => 'interrupted', 'queued_at' => null, 'read_attempts' => $attempts]
                : ['queued_at' => null, 'read_attempts' => $attempts]);
        }

        $settled = AccountingDocument::where('email_status', AccountingDocument::EMAIL_CLASSIFYING)
            ->whereIn('read_status', [AccountingDocument::READ_DONE, AccountingDocument::READ_FAILED])
            ->limit(200)
            ->get();
        foreach ($settled as $doc) {
            $capture->settle($doc);
        }

        $dispatched = 0;
        if (AccountingDocumentReader::configured() && ! AccountingExtraction::paused()) {
            $inFlight = AccountingDocument::where(fn ($q) => $q
                ->where('read_status', AccountingDocument::READ_PROCESSING)
                ->orWhere(fn ($q) => $q->where('read_status', AccountingDocument::READ_PENDING)->whereNotNull('queued_at')))
                ->count();
            $room = max(0, (int) config('accounting.reads_per_minute', 4) - $inFlight);

            $due = $room === 0 ? collect() : AccountingDocument::where('read_status', AccountingDocument::READ_PENDING)
                ->whereNull('queued_at')
                ->where(fn ($q) => $q->whereNull('read_not_before')->orWhere('read_not_before', '<=', now()))
                ->orderByRaw("source = 'email'")
                ->orderByRaw('read_not_before IS NOT NULL, read_not_before')->orderBy('id')
                ->limit($room)
                ->get();
            foreach ($due as $doc) {
                $doc->update(['queued_at' => now()]);
                ReadAccountingDocument::dispatch($doc->id)->onConnection(ReadAccountingDocument::CONNECTION)->onQueue(ReadAccountingDocument::CONNECTION);
                $dispatched++;
            }
        }

        if ($interrupted + $lost->count() + $dispatched > 0) {
            $this->info("despachados {$dispatched}, interrompidos {$interrupted}, perdidos {$lost->count()}");
        }

        return self::SUCCESS;
    }
}
