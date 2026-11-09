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
 * LF-1657 — faturas a partir das caixas de email ligadas por quem tem a
 * «Contabilidade» (AccountingAccess: flag ACCOUNTING_PACK_ENABLED + CEO/DF).
 *
 * Exceção estreita à regra do André de 07/10 (a plataforma não é uma cópia da
 * caixa): dos emails RECEBIDOS sem processo, que continuam só como linha de
 * índice, guardam-se os anexos que são fatura, recibo ou despesa — mais nada
 * (nem o texto do email).
 *
 *  1. Filtro barato, na leitura da caixa (MailboxPoller): só PDF/JPEG/PNG pelos
 *     BYTES (AttachmentStore::inspect, as regras do upload), não vazios, as
 *     imagens pequenas (logótipos, assinaturas) ficam de fora, e no máximo
 *     MAX_PER_MESSAGE por email.
 *  2. O que passa é guardado CIFRADO (AccountingDocumentStore) como `classifying`
 *     — invisível no pacote — e vai para a MESMA fila de leitura do LF-1656
 *     (accounting:dispatch-reads → ReadAccountingDocument → AccountingExtraction):
 *     texto (camada de texto ou OCR local) → IA. O ficheiro nunca vai à IA.
 *  3. settle(), quando a leitura acaba: fatura/recibo/despesa (CAPTURE_TYPES) →
 *     «por confirmar» no mês da data do documento; outra coisa, ou um ficheiro
 *     sem texto legível → o ficheiro sai do disco e fica só a marca.
 *     Uma falha do SERVIÇO (IA em baixo depois de todas as tentativas, leitura
 *     interrompida) não é «não é fatura»: fica «por confirmar» com o motivo,
 *     para ela decidir — nunca se perde uma fatura em silêncio.
 *
 * Idempotente: a chave email_capture_key (dona | Message-ID | sha256 do anexo)
 * é única, e um ficheiro com os mesmos bytes de um documento que já está no
 * pacote não é captado outra vez (a verificação «ficheiros iguais» do pacote).
 */
class AccountingEmailCapture
{
    /** Os tipos (AccountingDocument::TYPES) que contam como fatura, recibo ou despesa. */
    public const CAPTURE_TYPES = ['fatura', 'fatura-recibo', 'recibo', 'nota-credito', 'guia-imposto', 'aviso-cobranca'];

    /** Anexos captados por email, no máximo. */
    public const MAX_PER_MESSAGE = 10;

    /** Abaixo disto uma imagem é decoração (logótipo, assinatura), não uma fatura fotografada. */
    public const MIN_IMAGE_BYTES = 20 * 1024;

    /** Leituras que falharam por causa do ficheiro: não é um documento que se leia. */
    private const DOCUMENT_FAILURES = ['empty', 'no_pages', 'no_text', 'ai_invalid', 'missing_file'];

    public function __construct(private readonly AccountingDocumentStore $store) {}

    /** A caixa desta pessoa entra na captação? (com a flag desligada, nunca). */
    public static function enabledFor(?User $owner): bool
    {
        return AccountingAccess::allows($owner);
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
     * Guarda os candidatos de um email recebido, `classifying`.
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
            // têm sha256: um ficheiro rejeitado que volte a chegar volta a ser
            // proposto.
            if (AccountingDocument::where('sha256', $sha)->whereNull('excluded_at')->exists()) {
                continue;
            }
            $key = sha1($owner->id.'|'.$messageHash.'|'.$sha);
            if (AccountingDocument::where('email_capture_key', $key)->exists()) {
                continue;
            }

            [, $created] = $this->store->storeEmailAttachment($candidate['content'], $candidate['mime'], [
                'email_capture_key' => $key,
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
            $keep = in_array($doc->doc_type, self::CAPTURE_TYPES, true);
        } elseif ($doc->read_status === AccountingDocument::READ_FAILED) {
            $keep = ! in_array($doc->read_error, self::DOCUMENT_FAILURES, true);
        } else {
            return; // ainda na fila ou a ler
        }

        if ($keep) {
            AccountingDocument::whereKey($doc->id)->where('email_status', AccountingDocument::EMAIL_CLASSIFYING)
                ->update(['email_status' => AccountingDocument::EMAIL_PENDING, 'updated_at' => now()]);

            return;
        }

        Log::info('Contabilidade: anexo de email não é fatura/recibo/despesa — ficheiro descartado', ['accounting_document_id' => $doc->id, 'code' => $doc->read_error ?? $doc->doc_type ?? 'none']);
        $this->forget($doc, AccountingDocument::EMAIL_DISCARDED, null);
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
        return $this->forget($doc, AccountingDocument::EMAIL_REJECTED, $userId);
    }

    /**
     * Ficheiro fora do disco e a linha reduzida à marca: o estado, a chave de
     * captação e as datas. Nada do email nem do documento (nome, remetente,
     * assunto, campos lidos) fica. Se o ficheiro não sair, a linha fica como
     * estava (e o erro em log).
     */
    private function forget(AccountingDocument $doc, string $status, ?int $userId): bool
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
            'read_error' => null,
            'queued_at' => null,
            'read_not_before' => null,
            'updated_at' => now(),
        ]));
    }
}
