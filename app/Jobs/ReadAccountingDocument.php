<?php

namespace App\Jobs;

use App\Models\AccountingDocument;
use App\Services\Accounting\AccountingExtraction;
use App\Support\Features;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * LF-1656 — a leitura por IA de um documento da contabilidade, fora do pedido
 * web (OCR + modelo podem levar mais de um minuto por documento, e ela carrega
 * dezenas de uma vez).
 *
 * Fila `accounting` (ligação database, como a dos tickets da Mida), drenada a
 * cada minuto pelo scheduler enquanto a flag estiver ligada (routes/console.php).
 * Uma tentativa: uma falha fica no documento («por ler», com «Ler outra vez»),
 * não em failed_jobs — que nunca guarda conteúdo do documento.
 */
class ReadAccountingDocument implements ShouldQueue
{
    use Queueable;

    public const CONNECTION = 'accounting';

    public int $tries = 1;

    public int $timeout = 280;

    public function __construct(public int $documentId) {}

    /** Põe o documento «por ler» e na fila (depois do commit de quem o criou). */
    public static function enqueue(AccountingDocument $doc): void
    {
        if ($doc->read_status !== AccountingDocument::READ_PENDING) {
            $doc->update(['read_status' => AccountingDocument::READ_PENDING, 'read_error' => null]);
        }
        self::dispatch($doc->id)->onConnection(self::CONNECTION)->onQueue(self::CONNECTION)->afterCommit();
    }

    public function handle(AccountingExtraction $extraction): void
    {
        if (! Features::accounting()) {
            return;
        }
        $doc = AccountingDocument::find($this->documentId);
        if ($doc === null || $doc->read_status === AccountingDocument::READ_DONE) {
            return;
        }

        $extraction->run($doc);
    }
}
