<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Services\DocumentStorageService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Os anexos dos emails de processo (LF-100372).
 *
 * Só se guarda o que pode vir a ser um documento do processo — as regras do
 * upload de documentos (PDF, JPEG ou PNG, 16 MB), as mesmas dos ficheiros do
 * WhatsApp (#434): tipo pelos BYTES e não pelo que o email declara, extensão a
 * condizer, assinatura do formato no início do ficheiro, nada de executáveis
 * ou scripts. O resto fica só como nome e motivo; nunca chega ao disco.
 *
 * No disco privado, CIFRADO como os documentos do processo (Crypt, APP_KEY),
 * em process-emails/{proposal_id}/{uuid}.{ext}: o nome no disco é sempre
 * nosso; o que o remetente escreveu fica só na coluna, para mostrar.
 */
class AttachmentStore
{
    public const DIRECTORY = 'process-emails';

    public const MAX_BYTES = 16 * 1024 * 1024;

    /** Tipo aceite => extensões aceites (a 1.ª é a do ficheiro no disco). */
    public const ALLOWED = [
        'application/pdf' => ['pdf'],
        'image/jpeg'      => ['jpg', 'jpeg'],
        'image/png'       => ['png'],
    ];

    public const REFUSAL_REASONS = [
        'type_not_allowed'   => 'tipo de ficheiro não aceite (só PDF, JPG ou PNG)',
        'too_large'          => 'excede 16 MB',
        'extension_mismatch' => 'a extensão não corresponde ao conteúdo',
        'content_mismatch'   => 'o conteúdo não corresponde ao tipo',
        'executable'         => 'parece um programa ou um script',
        'empty'              => 'ficheiro vazio',
        // LF-100454: o processo passou o teto de anexos guardados.
        'process_quota'      => 'o processo passou o limite de anexos guardados; fica no servidor de email',
    ];

    /**
     * Decide se um anexo pode ser guardado. Devolve [tipo verificado, null] ou
     * [null, motivo da recusa].
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function inspect(string $content, ?string $filename): array
    {
        if ($content === '') {
            return [null, 'empty'];
        }

        $head = substr($content, 0, 8192);
        if (self::looksExecutable($head)) {
            return [null, 'executable'];
        }

        $mime = self::sniff($head);
        if ($mime === null) {
            return [null, self::looksLikeMarkup($head) ? 'executable' : 'type_not_allowed'];
        }

        if (strlen($content) > self::MAX_BYTES) {
            return [null, 'too_large'];
        }

        $ext = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));
        if ($ext !== '' && ! in_array($ext, self::ALLOWED[$mime], true)) {
            return [null, 'extension_mismatch'];
        }

        return [$mime, null];
    }

    /** O tipo pela assinatura dos bytes, só entre os aceites. */
    private static function sniff(string $head): ?string
    {
        return match (true) {
            str_starts_with($head, '%PDF-')             => 'application/pdf',
            str_starts_with($head, "\xFF\xD8\xFF")      => 'image/jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'image/png',
            default                                     => null,
        };
    }

    private static function looksExecutable(string $head): bool
    {
        foreach (['MZ', "\x7FELF", "\xCA\xFE\xBA\xBE", "\xFE\xED\xFA\xCE", "\xFE\xED\xFA\xCF", "\xCE\xFA\xED\xFE", "\xCF\xFA\xED\xFE", '#!'] as $magic) {
            if (str_starts_with($head, $magic)) {
                return true;
            }
        }

        return false;
    }

    /** HTML/SVG/script disfarçado: recusado com o motivo que diz o que é. */
    private static function looksLikeMarkup(string $head): bool
    {
        $lower = strtolower(ltrim($head, "\xEF\xBB\xBF \t\r\n"));

        return str_starts_with($lower, '<') || str_contains($lower, '<?php') || str_contains($lower, '<script');
    }

    /**
     * Grava as linhas dos anexos de um email acabado de guardar, e os ficheiros
     * dos que passam. Chamado DENTRO da transação que guarda o email (e que
     * bloqueou o processo contra a retirada de consentimento): se a transação
     * voltar atrás, o chamador apaga os ficheiros que devolvemos.
     *
     * @param  array<int, array{filename: ?string, mime: string, content: string}>  $attachments
     * @return array<int, string> caminhos escritos
     */
    public static function storeFor(ProcessEmail $email, array $attachments): array
    {
        $written = [];
        $disk = Storage::disk(DocumentStorageService::DISK);

        try {
            self::storeEach($email, $attachments, $disk, $written);
        } catch (\Throwable $e) {
            // The caller rolls the email back and never sees the paths of a
            // failed call: the files written so far go here, or they would
            // stay on disk with no row (client data no purge reaches).
            foreach ($written as $path) {
                $disk->delete($path);
            }
            throw $e;
        }

        return $written;
    }

    /** @param array<int, string> $written */
    private static function storeEach(ProcessEmail $email, array $attachments, $disk, array &$written): void
    {
        foreach (array_slice($attachments, 0, 30) as $attachment) {
            $name = self::safeDisplayName($attachment['filename'] ?? null);
            [$mime, $refusal] = self::inspect($attachment['content'], $name);

            $row = [
                'process_email_id' => $email->id,
                'proposal_id'      => $email->proposal_id,
                'original_name'    => $name,
                'mime'             => $mime ?? mb_substr((string) $attachment['mime'], 0, 100),
                'size'             => strlen($attachment['content']),
                'status'           => ProcessEmailAttachment::STATUS_REFUSED,
                'refusal_reason'   => $refusal,
            ];

            // LF-100454 — teto por processo (process_email.max_attachment_bytes_per_process):
            // acima dele o anexo não é guardado — fica no servidor de email e
            // a linha diz porquê.
            if ($mime !== null && self::overProcessQuota((int) $email->proposal_id, strlen($attachment['content']))) {
                Log::warning('Anexo de email não guardado: o processo passou o limite de anexos', [
                    'proposal_id' => $email->proposal_id,
                    'size'        => strlen($attachment['content']),
                ]);
                $row['refusal_reason'] = 'process_quota';
                $mime = null;
            }

            if ($mime !== null) {
                $path = self::DIRECTORY . '/' . (int) $email->proposal_id . '/' . Str::uuid() . '.' . self::ALLOWED[$mime][0];
                if ($disk->put($path, Crypt::encrypt($attachment['content'])) === false) {
                    throw new \RuntimeException('Não foi possível gravar um anexo de email no disco privado.');
                }
                $written[] = $path;
                @chmod($disk->path($path), 0600);
                self::giveToDiskOwner($path);

                $row = array_merge($row, [
                    'status'         => ProcessEmailAttachment::STATUS_STORED,
                    'refusal_reason' => null,
                    'sha256'         => hash('sha256', $attachment['content']),
                    'path'           => $path,
                ]);
            }

            ProcessEmailAttachment::create($row);
        }
    }

    /** Guardar mais $bytes passava o teto deste processo. */
    public static function overProcessQuota(int $proposalId, int $bytes): bool
    {
        $cap = (int) config('process_email.max_attachment_bytes_per_process');
        if ($cap <= 0 || $proposalId <= 0) {
            return false;
        }

        $used = (int) ProcessEmailAttachment::where('proposal_id', $proposalId)
            ->where('status', ProcessEmailAttachment::STATUS_STORED)
            ->sum('size');

        return $used + $bytes > $cap;
    }

    /** O conteúdo decifrado de um anexo guardado. */
    public static function read(ProcessEmailAttachment $attachment): ?string
    {
        $path = self::safePathFor($attachment);
        $disk = Storage::disk(DocumentStorageService::DISK);
        if ($attachment->status !== ProcessEmailAttachment::STATUS_STORED || $path === null || ! $disk->exists($path)) {
            return null;
        }

        return Crypt::decrypt($disk->get($path));
    }

    /**
     * O caminho do ficheiro, só se estiver dentro da pasta do processo do anexo.
     * Um caminho fora dali nunca é servido nem apagado a partir desta linha.
     */
    public static function safePathFor(ProcessEmailAttachment $attachment): ?string
    {
        $path = (string) $attachment->path;
        $prefix = self::DIRECTORY . '/' . (int) $attachment->proposal_id . '/';
        if ($path === '' || ! $attachment->proposal_id || ! str_starts_with($path, $prefix)
            || str_contains($path, '..') || str_contains($path, '\\') || str_contains(substr($path, strlen($prefix)), '/')) {
            return null;
        }

        return $path;
    }

    /** Nome para mostrar: sem diretorias, sem controlo, 200 caracteres. */
    public static function safeDisplayName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        $name = basename(str_replace('\\', '/', $name));
        $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '', " .\t");

        return $name === '' ? null : mb_substr($name, 0, 200);
    }

    /** O nome com que o anexo guardado é descarregado (com a extensão do tipo verificado). */
    public static function downloadName(ProcessEmailAttachment $attachment): string
    {
        $ext = self::ALLOWED[$attachment->mime][0] ?? 'bin';
        $name = self::safeDisplayName($attachment->original_name) ?? ('anexo-' . $attachment->id . '.' . $ext);

        return strtolower(pathinfo($name, PATHINFO_EXTENSION)) === '' ? $name . '.' . $ext : $name;
    }

    /** «850 KB», «1,5 MB». */
    public static function sizeLabel(?int $bytes): ?string
    {
        if ($bytes === null) {
            return null;
        }
        if ($bytes < 1024 * 1024) {
            return number_format(max(1, (int) round($bytes / 1024)), 0, ',', ' ') . ' KB';
        }

        return number_format($bytes / (1024 * 1024), 1, ',', ' ') . ' MB';
    }

    /**
     * Apaga os anexos de um processo (retirada de consentimento): a pasta
     * inteira, para apanhar também um ficheiro escrito sem linha. O disco tem
     * `throw => false`, por isso o resultado é verificado e fica em log de erro
     * (a armadilha do purgeFines, LF-100200).
     */
    /**
     * Deleting a process erases its email rows too: there is no foreign key
     * (MyISAM), so without this the emails, attachment rows and AI summaries
     * would outlive the process, unreachable by any screen or withdrawal.
     * Called inside the delete transaction; the files go with purgeFilesFor()
     * after the commit.
     */
    public static function deleteRowsFor(int $proposalId): void
    {
        // Erase derivatives before mutating sources that may be MyISAM.
        \App\Models\EmailAiSummary::purgeProposal($proposalId);
        ProcessEmailAttachment::where('proposal_id', $proposalId)->delete();
        ProcessEmail::where('proposal_id', $proposalId)->delete();
        \App\Models\ProcessEmailSummary::where('proposal_id', $proposalId)->delete();
        \App\Models\EmailAiSummary::purgeProposal($proposalId);
    }

    public static function purgeFilesFor(int $proposalId): void
    {
        $dir = self::DIRECTORY . '/' . $proposalId;

        try {
            $disk = Storage::disk(DocumentStorageService::DISK);
            if ($disk->directoryMissing($dir)) {
                return;
            }
            if (! $disk->deleteDirectory($dir) || ! $disk->directoryMissing($dir)) {
                Log::error('Expurgo RGPD: os anexos de email NÃO saíram do disco', ['proposal_id' => $proposalId]);
            }
        } catch (\Throwable $e) {
            Log::error('Falha ao expurgar os anexos de email', ['proposal_id' => $proposalId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * O dono do disco privado passa a ser o dono do ficheiro e das pastas.
     *
     * O poller corre no contentor do scheduler, como root, e o Apache serve
     * como www-data num disco privado (0600/0700). Um ficheiro — ou a pasta
     * process-emails/{processo} — criado por root ficava ilegível para a app e
     * impossível de apagar na retirada de consentimento. O entrypoint só acerta
     * os donos no arranque, por isso acerta-se aqui, no momento em que se cria
     * (mesma solução do #434 para o WhatsApp). Não faz nada quando não é root.
     */
    public static function giveToDiskOwner(string $path): void
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }

        $disk = Storage::disk(DocumentStorageService::DISK);
        $root = rtrim($disk->path(''), '/');
        $uid = @fileowner($root);
        $gid = @filegroup($root);
        if ($uid === false || $gid === false || $uid === 0) {
            return;
        }

        $targets = [$disk->path($path)];
        $dir = dirname($path);
        while ($dir !== '.' && $dir !== '' && $dir !== '/') {
            $targets[] = $disk->path($dir);
            $dir = dirname($dir);
        }
        foreach ($targets as $target) {
            @chown($target, $uid);
            @chgrp($target, $gid);
        }
    }
}
