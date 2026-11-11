<?php

namespace App\Services\Accounting;

use App\Models\AccountingDocument;
use App\Models\User;
use App\Services\ProcessEmail\AttachmentStore;
use App\Services\ProcessEmail\ParsedEmail;
use App\Support\AccountingAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * LF-1657 — faturas a partir das caixas de email que a Diretora Financeira liga.
 *
 * Exceção estreita à regra do André de 07/10 (a plataforma não é uma cópia da
 * caixa): dos emails RECEBIDOS sem processo, que continuam só como linha de
 * índice, guardam-se os anexos que são fatura, recibo ou despesa — mais nada
 * (nem o texto do email).
 *
 * De quem: só das caixas de quem tem o cargo da Diretora Financeira
 * (CAPTURE_ROLE, «as caixas que ela liga»), com a flag do pacote e a IA
 * configurada — UMA regra, enabledFor(). A caixa do CEO (que também entra na
 * Contabilidade) nunca é captada: as faturas dele podem ser pessoais e
 * ficavam à vista de outra pessoa. Alargar é uma decisão do André.
 *
 *  1. Filtro barato, na leitura da caixa (MailboxPoller): só PDF/JPEG/PNG pelos
 *     BYTES (AttachmentStore::inspect, as regras do upload), não vazios, as
 *     imagens pequenas (logótipos, assinaturas) ficam de fora, e no máximo
 *     MAX_PER_MESSAGE por email.
 *  2. O que passa é guardado CIFRADO (AccountingDocumentStore) como `classifying`
 *     — invisível: nem na lista, nem para descarregar, nem o nome, o remetente
 *     ou o assunto — e vai para a MESMA fila de leitura do LF-1656
 *     (accounting:dispatch-reads → ReadAccountingDocument → AccountingExtraction):
 *     texto (camada de texto ou OCR local) → IA. O ficheiro nunca vai à IA.
 *  3. settle(), quando a leitura acaba: fatura/recibo/despesa (CAPTURE_TYPES) →
 *     «por confirmar» no mês da data do documento. Também «por confirmar», com o
 *     tipo em branco: a IA marcou «possível fatura», ou esgotaram-se as
 *     tentativas e uma das leituras sem tipo tinha campos de fatura
 *     (looksLikeInvoice; os campos ficam na linha escondida). Qualquer outra
 *     coisa sai do disco e fica só a marca. Uma falha do SERVIÇO (IA em baixo, leitura
 *     interrompida, OCR que rebenta) não mostra nada: o anexo continua
 *     escondido e volta à fila até accounting.max_attempts tentativas; depois
 *     sai também (ela vê só a contagem, «N anexos de email não puderam ser
 *     lidos», sem nomes).
 *  4. purgeHidden(): um anexo escondido há mais de HIDDEN_MAX_DAYS dias, ou com
 *     a flag desligada / a IA por configurar (incluindo um «a ler» parado), sai
 *     — bytes nunca ficam à espera de uma leitura que não vem.
 *
 * Idempotente: a chave única email_capture_key (Message-ID | sha256 do anexo),
 * gravada com createOrFirst — a mesma mensagem em duas caixas dela ou em duas
 * leituras ao mesmo tempo dá UM documento, e a marca de um rejeitado guarda a
 * chave (não volta a ser proposto). Um ficheiro com os mesmos bytes de um
 * documento que já está no pacote não é captado outra vez.
 */
class AccountingEmailCapture
{
    /** O cargo cujas caixas são captadas (decisão sobre o card: «as caixas que ela liga»). */
    public const CAPTURE_ROLE = 'FinancialDirector';

    /** Os tipos (AccountingDocument::TYPES) que contam como fatura, recibo ou despesa. */
    public const CAPTURE_TYPES = ['fatura', 'fatura-recibo', 'recibo', 'nota-credito', 'guia-imposto', 'aviso-cobranca'];

    /** Anexos captados por email, no máximo. */
    public const MAX_PER_MESSAGE = 10;

    /** Abaixo disto uma imagem é decoração (logótipo, assinatura), não uma fatura fotografada. */
    public const MIN_IMAGE_BYTES = 20 * 1024;

    /** Um anexo escondido (por classificar) nunca fica mais do que isto. */
    public const HIDDEN_MAX_DAYS = 14;

    /** Espera antes de uma nova tentativa depois de uma falha do serviço. */
    public const RETRY_MINUTES = 15;

    /**
     * Leituras que falharam por causa do ficheiro, sem dúvida: vazio, ou sem
     * ficheiro no disco. Tudo o resto não prova que o anexo não é uma fatura e
     * volta à fila escondido; esgotadas as tentativas, sai com a contagem que
     * ela vê no mês («N anexos de email não puderam ser lidos»):
     *  - «ai_invalid»: a IA respondeu sem um resultado válido (Vitor 10/11);
     *  - «no_pages» / «no_text»: saem também de falhas das ferramentas — pdfinfo
     *    que falha, tesseract que rebenta ou esgota o orçamento de OCR, /tmp
     *    cheio (AccountingTextReader) — não só de um ficheiro sem texto
     *    (revisão adversarial 10/11: uma fatura digitalizada saía logo).
     */
    public const DOCUMENT_FAILURES = ['empty', 'missing_file'];

    /** Marca de um anexo descartado depois de todas as tentativas falharem (contagem no mês). */
    public const UNREADABLE = 'email_unreadable';

    public function __construct(private readonly AccountingDocumentStore $store) {}

    /**
     * A caixa desta pessoa entra na captação? Só a da Diretora Financeira, com
     * a flag ligada e a IA configurada (sem IA nada se classificava e os
     * ficheiros ficavam à espera).
     */
    public static function enabledFor(?User $owner): bool
    {
        return AccountingAccess::allows($owner)
            && $owner->hasRole(self::CAPTURE_ROLE)
            && AccountingDocumentReader::configured();
    }

    /**
     * O filtro barato: os anexos que podem ser uma fatura, com o tipo
     * verificado pelos bytes.
     *
     * @param  array<int, array{filename: ?string, mime: string, content: string}>  $attachments
     * @return list<array{name: string, mime: string, content: string}>
     */
    public static function candidates(array $attachments): array
    {
        $out = [];
        foreach ($attachments as $attachment) {
            $content = (string) ($attachment['content'] ?? '');
            $name = AttachmentStore::safeDisplayName($attachment['filename'] ?? null);
            [$mime] = AttachmentStore::inspect($content, $name);
            if ($mime === null) {
                continue;
            }
            if ($mime !== 'application/pdf' && strlen($content) < self::MIN_IMAGE_BYTES) {
                continue;
            }
            $out[] = ['name' => $name ?? 'anexo.'.AttachmentStore::ALLOWED[$mime][0], 'mime' => $mime, 'content' => $content];
            if (count($out) >= self::MAX_PER_MESSAGE) {
                break;
            }
        }

        return $out;
    }

    /**
     * A leitura tem campos de fatura: total, NIF da outra parte ou número do
     * documento. Usado só quando a IA não deu um tipo reconhecido.
     *
     * @param  array<string, mixed>  $fields  saída de AccountingDocumentReader::normalise
     */
    public static function looksLikeInvoice(array $fields): bool
    {
        return ($fields['total'] ?? null) !== null
            || ($fields['entity_nif'] ?? null) !== null
            || ($fields['doc_number'] ?? null) !== null;
    }

    /** A chave única de um anexo de um email (sem a dona: o mesmo email em duas caixas é um documento). */
    public static function captureKey(string $messageHash, string $sha256): string
    {
        return sha1($messageHash.'|'.$sha256);
    }

    /**
     * Guarda os candidatos de um email recebido, `classifying`. Uma falha de
     * base de dados ou de disco sobe: o chamador não grava a linha de índice e
     * a próxima leitura tenta outra vez.
     *
     * @return int quantos documentos novos
     */
    public function capture(User $owner, ParsedEmail $parsed, string $messageHash): int
    {
        $received = $parsed->date !== null ? CarbonImmutable::instance($parsed->date)->setTimezone(config('app.timezone')) : CarbonImmutable::now();
        if ($received->gt(now()->addDay()) || $received->year < 2000) {
            $received = CarbonImmutable::now();
        }

        $added = 0;
        foreach (self::candidates($parsed->attachments) as $candidate) {
            $sha = hash('sha256', $candidate['content']);
            // Já no pacote, ou a caminho dele (o mesmo ficheiro carregado por
            // ela, ou noutro email). As marcas de rejeitados/descartados não
            // têm sha256: um ficheiro rejeitado que chegue noutro email volta
            // a ser proposto (o MESMO email não: a chave fica na marca).
            if (AccountingDocument::where('sha256', $sha)->whereNull('excluded_at')->exists()) {
                continue;
            }

            [, $created] = $this->store->storeEmailAttachment($candidate['content'], $candidate['mime'], [
                'email_capture_key' => self::captureKey($messageHash, $sha),
                'email_status' => AccountingDocument::EMAIL_CLASSIFYING,
                'email_owner_id' => $owner->id,
                'email_from' => $parsed->fromEmail !== null ? mb_substr($parsed->fromEmail, 0, 255) : null,
                'email_subject' => AccountingDocumentReader::text($parsed->subject, 255),
                'email_message_id' => $parsed->messageId !== null ? mb_substr($parsed->messageId, 0, 255) : null,
                'email_received_at' => $received,
                // O mês do email até a IA ler a data do documento.
                'period_year' => $received->year,
                'period_month' => $received->month,
                'period_follows_date' => true,
                'original_name' => mb_substr($candidate['name'], 0, 200),
                'uploaded_by' => null,
            ]);
            $added += $created ? 1 : 0;
        }

        return $added;
    }

    /**
     * Decide, depois da leitura, o que fica de um documento `classifying`.
     * Sem efeito em qualquer outro (um «Ler outra vez» de um já «por
     * confirmar» não o volta a classificar).
     */
    public function settle(AccountingDocument $doc): void
    {
        $doc = $doc->fresh();
        if ($doc === null || $doc->email_status !== AccountingDocument::EMAIL_CLASSIFYING) {
            return;
        }

        if ($doc->read_status === AccountingDocument::READ_DONE) {
            // Tipo em branco numa leitura acabada: a IA marcou «possível
            // fatura» (o AccountingExtraction devolve ai_invalid em todos os
            // outros casos sem tipo). Ela decide (revisão do #951).
            if ($doc->doc_type === null || in_array($doc->doc_type, self::CAPTURE_TYPES, true)) {
                AccountingDocument::whereKey($doc->id)->where('email_status', AccountingDocument::EMAIL_CLASSIFYING)
                    ->update(['email_status' => AccountingDocument::EMAIL_PENDING, 'updated_at' => now()]);

                return;
            }
            $this->discard($doc, null);

            return;
        }
        if ($doc->read_status !== AccountingDocument::READ_FAILED) {
            return; // ainda na fila ou a ler
        }

        if (in_array($doc->read_error, self::DOCUMENT_FAILURES, true)) {
            $this->discard($doc, null);

            return;
        }

        // Falha do serviço: continua escondido e volta à fila, até ao limite.
        $attempts = (int) $doc->read_attempts + 1;
        if ($attempts < (int) config('accounting.max_attempts', 4)) {
            AccountingDocument::whereKey($doc->id)->where('email_status', AccountingDocument::EMAIL_CLASSIFYING)->update([
                'read_status' => AccountingDocument::READ_PENDING,
                'read_error' => null,
                'queued_at' => null,
                'read_not_before' => now()->addMinutes(self::RETRY_MINUTES),
                'read_attempts' => $attempts,
                'updated_at' => now(),
            ]);

            return;
        }

        // Tentativas esgotadas. Se uma leitura anterior sem tipo tinha campos de
        // fatura (guardados pelo AccountingExtraction), ela decide: «por
        // confirmar» com o tipo em branco, mesmo que a última falha tenha sido
        // a IA em baixo ou uma leitura interrompida (revisão do #951).
        if (self::looksLikeInvoice($doc->only(['total', 'entity_nif', 'doc_number']))) {
            $offered = AccountingDocument::whereKey($doc->id)->where('email_status', AccountingDocument::EMAIL_CLASSIFYING)->update([
                'email_status' => AccountingDocument::EMAIL_PENDING,
                'read_status' => AccountingDocument::READ_DONE,
                'read_error' => null,
                'read_at' => now(),
                'queued_at' => null,
                'read_not_before' => null,
                'read_attempts' => $attempts,
                'updated_at' => now(),
            ]);
            if ($offered === 1 && ($fresh = $doc->fresh()) !== null) {
                AccountingExtraction::followDate($fresh);
            }

            return;
        }

        $this->discard($doc, self::UNREADABLE);
    }

    /**
     * Os anexos escondidos que não podem ficar: há mais de HIDDEN_MAX_DAYS
     * dias por classificar, ou todos quando a flag está desligada ou a IA não
     * está configurada (nenhuma leitura os vai classificar).
     *
     * @return int quantos saíram
     */
    public function purgeHidden(bool $all): int
    {
        $docs = AccountingDocument::where('email_status', AccountingDocument::EMAIL_CLASSIFYING)
            ->when(! $all, fn ($q) => $q->where('created_at', '<', now()->subDays(self::HIDDEN_MAX_DAYS)))
            // Um que está a ser lido agora acaba primeiro (o settle decide).
            // Com a flag desligada / sem IA, nada tira um «a ler» parado desse
            // estado (o varrimento dos parados só corre com a flag): passado o
            // prazo dos parados sai também (Vitor 10/11). Com a flag ligada o
            // varrimento passa-o a «por ler» e o settle decide.
            ->where(fn ($q) => $q->where('read_status', '<>', AccountingDocument::READ_PROCESSING)
                ->when($all, fn ($q) => $q->orWhere('updated_at', '<', now()->subMinutes((int) config('accounting.processing_stale_minutes', 15)))))
            ->limit(500)
            ->get();
        $purged = 0;
        foreach ($docs as $doc) {
            $purged += $this->discard($doc, self::UNREADABLE) ? 1 : 0;
        }

        return $purged;
    }

    /** Confirmado por ela: entra no pacote (totais, verificações, exportação). */
    public function confirm(AccountingDocument $doc, int $userId): bool
    {
        return AccountingDocument::whereKey($doc->id)->where('email_status', AccountingDocument::EMAIL_PENDING)
            ->update(['email_status' => AccountingDocument::EMAIL_CONFIRMED, 'email_decided_at' => now(), 'email_decided_by' => $userId, 'updated_at' => now()]) === 1;
    }

    /** Rejeitado por ela: o ficheiro sai do disco, fica a marca. */
    public function reject(AccountingDocument $doc, int $userId): bool
    {
        return $this->forget($doc, AccountingDocument::EMAIL_REJECTED, $userId, null);
    }

    private function discard(AccountingDocument $doc, ?string $code): bool
    {
        Log::info('Contabilidade: anexo de email descartado', ['accounting_document_id' => $doc->id, 'code' => $code ?? $doc->read_error ?? $doc->doc_type ?? 'none']);

        return $this->forget($doc, AccountingDocument::EMAIL_DISCARDED, null, $code);
    }

    /**
     * Ficheiro fora do disco e a linha reduzida à marca: o estado, a chave de
     * captação, o mês e as datas (e, num descartado por falha, o código, para
     * a contagem do mês). Nada do email nem do documento (nome, remetente,
     * assunto, campos lidos) fica. Se o ficheiro não sair, a linha fica como
     * estava (e o erro em log). A escrita é por query, não pelo modelo: o
     * AccountingDocument recusa escritas Eloquent numa marca (ver booted()).
     */
    private function forget(AccountingDocument $doc, string $status, ?int $userId, ?string $code): bool
    {
        if (! $this->store->discardFile($doc)) {
            return false;
        }

        return (bool) DB::transaction(fn () => AccountingDocument::whereKey($doc->id)->update([
            'email_status' => $status,
            'email_decided_at' => now(),
            'email_decided_by' => $userId,
            'email_from' => null,
            'email_subject' => null,
            'email_message_id' => null,
            'path' => null,
            'original_name' => null,
            'sha256' => null,
            'doc_type' => null,
            'direction' => null,
            'entity_name' => null,
            'entity_nif' => null,
            'doc_number' => null,
            'doc_date' => null,
            'total' => null,
            'vat' => null,
            'confidence' => null,
            'reviewed_fields' => null,
            'read_status' => AccountingDocument::READ_DONE,
            'read_error' => $code,
            'queued_at' => null,
            'read_not_before' => null,
            'updated_at' => now(),
        ]));
    }
}
