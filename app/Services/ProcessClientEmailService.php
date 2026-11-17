<?php

namespace App\Services;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\ProcessClientEmail;
use App\Models\ProcessClientEmailAttachment;
use App\Models\Proposal;
use App\Models\User;
use App\Support\IdentityDocumentAccess;
use App\Support\ProcessManagementAccess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * As regras do «Enviar email ao cliente» (LF-1459) que mais de um sítio usa:
 * os limites, os destinatários possíveis, que documentos do processo uma
 * pessoa pode anexar, e os ficheiros no disco (guardar, ler, expurgar).
 */
final class ProcessClientEmailService
{
    /** O tipo em Administração → Definições de Email (o interruptor). */
    public const TYPE_KEY = 'process_client_email';

    /** Limites (dúvida 2 do card, assumidos como a especificação os propõe). */
    public const MIMES = 'pdf,jpg,jpeg,png';
    public const MAX_FILE_KB = 10240;          // 10 MB por ficheiro
    public const MAX_TOTAL_BYTES = 20971520;   // 20 MB por email (anexos todos)
    public const MAX_FILES = 10;
    public const MAX_REPLY_FILES = 5;          // por resposta

    /** Mime de saída pelo conteúdo verificado, nunca pelo que o browser declarou. */
    private const MIME_BY_EXTENSION = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
    ];

    public static function limitsLabel(): string
    {
        return 'PDF, JPG ou PNG, até 10 MB cada e 20 MB no total';
    }

    /**
     * Os destinatários que o compositor oferece: o 1.º titular, o 2.º (se
     * existir) e o consultor responsável — o mesmo «consultor» das notas
     * (atribuído, ou o criador sem ninguém atribuído).
     *
     * LF-1494: a company process offers every managing partner, as holder1,
     * holder2, holder3… («Sócio-gerente N»), in the order the process page
     * numbers them. A private-person process keeps holder1/holder2.
     *
     * @return array{holder1: ?array, holder2: ?array, consultant: ?array}
     */
    public static function recipientOptions(Proposal $proposal): array
    {
        $proposal->loadProposalDetails();
        $holders = collect($proposal->proposalDetails?->accountHolders ?? [])
            ->sortBy([['first_holder', 'desc'], ['id', 'asc']])->values();
        $isCompany = \App\Support\FinancingType::isCompany($proposal->proposalDetails?->financing_type);
        $first = $holders->first();
        $second = $holders->get(1);

        $holderRow = fn (?AccountHolder $h, string $label) => $h ? [
            'id' => $h->id,
            'label' => $label,
            'name' => $h->name,
            'email' => self::validEmail($h->email),
        ] : null;

        $proposal->loadMissing('creator', 'assignee');
        $consultant = $proposal->assignee ?? $proposal->creator;

        $options = [
            'holder1' => $holderRow($first, $isCompany ? 'Sócio-gerente 1' : '1.º titular'),
            'holder2' => $holderRow($second, $isCompany ? 'Sócio-gerente 2' : '2.º titular'),
        ];
        if ($isCompany) {
            foreach ($holders->slice(2)->values() as $i => $holder) {
                $options['holder' . ($i + 3)] = $holderRow($holder, 'Sócio-gerente ' . ($i + 3));
            }
        }

        return $options + [
            'consultant' => $consultant ? [
                'id' => $consultant->id,
                'label' => 'Consultor responsável',
                'name' => $consultant->name,
                'email' => self::validEmail($consultant->email),
            ] : null,
        ];
    }

    /** @return array<int, string> id do titular => «1.º titular» / «2.º titular» */
    public static function holderLabels(array $recipientOptions): array
    {
        $labels = [];
        foreach (array_keys($recipientOptions) as $key) {
            if (preg_match('/^holder\d+$/', $key) && ! empty($recipientOptions[$key]['id'])) {
                $labels[(int) $recipientOptions[$key]['id']] = $recipientOptions[$key]['label'];
            }
        }

        return $labels;
    }

    public static function validEmail(?string $email): ?string
    {
        $email = trim((string) $email);

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /**
     * Os documentos do processo que ESTA pessoa pode anexar — a regra que o
     * detalhe usa para mostrar os documentos (ProcessManagementAccess::
     * canViewDocuments) e, nos de identidade, a regra única que os serve
     * (IdentityDocumentAccess, LF-100415). Quem não vê não anexa: o servidor
     * decide por esta lista, o compositor só a mostra.
     *
     * Do processo = ligados a ele (proposal_id) ou documentos de identidade de
     * um dos seus titulares. Expurgados e sem ficheiro ficam de fora.
     */
    public static function attachableDocuments(User $user, Proposal $proposal): Collection
    {
        if (! ProcessManagementAccess::canViewDocuments($user, $proposal)) {
            return new Collection();
        }

        $proposal->loadProposalDetails();
        $holderIds = collect($proposal->proposalDetails?->accountHolders ?? [])->pluck('id')->all();

        $docs = Document::query()
            ->where(function ($q) use ($proposal, $holderIds) {
                $q->where('proposal_id', $proposal->id);
                if ($holderIds) {
                    $q->orWhere(fn ($s) => $s->whereIn('account_holder_id', $holderIds)->where('is_sensitive', true));
                }
            })
            ->whereNull('purged_at')
            ->whereNotNull('path')
            // Um upload do cliente ainda por submeter (staging da página de
            // documentos) não existe para a equipa: o detalhe esconde-o.
            ->where(fn ($q) => $q->whereNull('funding_required_document_id')->orWhereNotNull('submitted_at'))
            ->whereNull('real_estate_process_id')
            ->orderBy('id')
            ->get();

        $identityAllowed = IdentityDocumentAccess::allows($user, $proposal);

        return $docs->filter(fn (Document $d) => $identityAllowed || ! IdentityDocumentAccess::isIdentityDocument($d))->values();
    }

    /** Como o documento se chama na lista do compositor e no anexo. */
    public static function documentLabel(Document $document, array $holderLabels = []): string
    {
        $base = $document->fieldLabel() ?: $document->identityLabel() ?: ($document->name ?: 'Documento');
        $holder = $document->account_holder_id ? ($holderLabels[$document->account_holder_id] ?? null) : null;

        return $holder ? "{$base} · {$holder}" : $base;
    }

    /** O nome com que um documento do processo segue em anexo (com a extensão do ficheiro). */
    public static function documentAttachmentName(Document $document): string
    {
        return Str::limit(str_replace(['/', '\\'], '-', $document->presentationFilename()), 150, '');
    }

    public static function mimeForExtension(string $extension): ?string
    {
        return self::MIME_BY_EXTENSION[strtolower($extension)] ?? null;
    }

    /**
     * Guarda um ficheiro carregado na hora, cifrado, na pasta do processo no
     * disco privado. O disco tem `throw => false`: uma escrita falhada volta
     * como `false`, e é verificada (a lição do storeUploadedDocument).
     *
     * @return array{path: string, name: string, mime: string, size: int}
     */
    public static function storeUpload(Proposal $proposal, ProcessClientEmail $email, UploadedFile $file): array
    {
        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension());
        $mime = self::mimeForExtension($extension);
        if ($mime === null) {
            throw new \RuntimeException('Tipo de ficheiro não suportado.');
        }

        $path = ProcessClientEmail::directoryFor($proposal) . '/' . $email->id . '/' . Str::uuid() . '.' . ($extension === 'jpeg' ? 'jpg' : $extension);
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false || Storage::disk('private')->put($path, Crypt::encrypt($contents)) === false) {
            throw new \RuntimeException("Falha ao guardar o anexo no disco privado em {$path}");
        }
        if (! @chmod(Storage::disk('private')->path($path), 0600)) {
            Log::warning('Anexo de email ao cliente guardado sem as permissões 0600', ['proposal_id' => $proposal->id, 'path' => $path]);
        }

        return [
            'path' => $path,
            'name' => self::safeName($file->getClientOriginalName(), $extension),
            'mime' => $mime,
            'size' => (int) $file->getSize(),
        ];
    }

    /** Os bytes de um anexo carregado na hora, ou null se o ficheiro não existe. */
    public static function readUpload(ProcessClientEmailAttachment $attachment): ?string
    {
        if (! $attachment->path || ! Storage::disk('private')->exists($attachment->path)) {
            return null;
        }

        try {
            return Crypt::decrypt(Storage::disk('private')->get($attachment->path));
        } catch (\Throwable $e) {
            Log::warning('Anexo de email ao cliente ilegível', ['attachment_id' => $attachment->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Apaga ficheiros soltos (de uma gravação desfeita), com o retorno verificado. */
    public static function deletePaths(array $paths): void
    {
        foreach ($paths as $path) {
            if ($path && Storage::disk('private')->exists($path) && ! Storage::disk('private')->delete($path)) {
                Log::error('Ficheiro de um email ao cliente que não chegou a existir ficou no disco', ['path' => $path]);
            }
        }
    }

    /** Apaga do disco os ficheiros carregados de um envio que não saiu. Verifica o retorno. */
    public static function deleteUploads(ProcessClientEmail $email): void
    {
        foreach ($email->attachments()->where('source', ProcessClientEmailAttachment::SOURCE_UPLOAD)->get() as $a) {
            if ($a->path && Storage::disk('private')->exists($a->path) && ! Storage::disk('private')->delete($a->path)) {
                Log::error('Anexo de um email ao cliente que não saiu ficou no disco', ['attachment_id' => $a->id, 'path' => $a->path]);
            }
            $a->update(['path' => null]);
        }
    }

    public static function safeName(string $original, string $extension): string
    {
        $name = trim(str_replace(['/', '\\', "\0"], '-', basename($original)));
        if ($name === '') {
            $name = 'anexo';
        }
        if (! str_ends_with(strtolower($name), '.' . strtolower($extension))) {
            $name .= '.' . $extension;
        }

        return Str::limit($name, 150, '');
    }

    /**
     * Expurgo RGPD (LF-1459): os ficheiros carregados para estes emails vivem
     * fora da tabela `documents` — a pasta inteira sai, com o retorno
     * verificado (o disco não lança). O texto, os destinatários e o link morrem;
     * a linha fica (quando, quantos anexos), como os outros registos de envio.
     * Os documentos do processo anexados e as respostas do cliente são linhas
     * de `documents` e saem com o purgeDocuments().
     */
    public static function purgeFor(Proposal|int $proposal): void
    {
        $proposalId = $proposal instanceof Proposal ? $proposal->id : $proposal;

        self::deleteFilesFor($proposalId);

        DB::table('process_client_emails')->where('proposal_id', $proposalId)->update([
            'subject'     => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
            'body'        => null,
            'recipients'  => null,
            'error'       => null,
            'purged_at'   => now(),
            'updated_at'  => now(),
        ]);

        // Os links morrem: sem token não há página, e o endereço do titular sai.
        DB::table('process_client_email_links')->where('proposal_id', $proposalId)->update([
            'token'           => null,
            'recipient_email' => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
            'recipient_name'  => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
            'error'           => null,
            'closed_at'       => DB::raw('COALESCE(closed_at, NOW())'),
            'updated_at'      => now(),
        ]);

        DB::table('process_client_email_attachments')->where('proposal_id', $proposalId)->update([
            'path'          => null,
            'original_name' => null,
            'purged_at'     => now(),
            'updated_at'    => now(),
        ]);
    }

    /** Eliminar o processo (CEO): as linhas vão com ele — não há chave estrangeira. */
    public static function deleteRowsFor(int $proposalId): void
    {
        DB::table('process_client_email_attachments')->where('proposal_id', $proposalId)->delete();
        DB::table('process_client_email_links')->where('proposal_id', $proposalId)->delete();
        DB::table('process_client_emails')->where('proposal_id', $proposalId)->delete();
    }

    /** A pasta dos anexos carregados do processo, com o retorno verificado. */
    public static function deleteFilesFor(int $proposalId): void
    {
        $directory = ProcessClientEmail::directoryFor($proposalId);

        try {
            $deleted = Storage::disk('private')->deleteDirectory($directory);
            if (! $deleted || ! Storage::disk('private')->directoryMissing($directory)) {
                Log::error('Expurgo RGPD: os anexos dos emails ao cliente NÃO saíram do disco', [
                    'proposal_id' => $proposalId,
                    'directory'   => $directory,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Falha ao expurgar os anexos dos emails ao cliente', [
                'proposal_id' => $proposalId,
                'directory'   => $directory,
                'error'       => $e->getMessage(),
            ]);
        }
    }
}
