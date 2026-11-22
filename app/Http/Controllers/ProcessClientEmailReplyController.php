<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\ProcessClientEmail;
use App\Models\ProcessClientEmailAttachment;
use App\Models\ProcessClientEmailLink;
use App\Models\Proposal;
use App\Services\EmailNotificationService;
use App\Services\ProcessClientEmailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Responder com o documento assinado» (LF-1459): a página pública, sem login,
 * aberta pelo botão do email que UM titular recebeu.
 *
 * A mecânica é a da página de documentos (DocumentUploadController): o token é
 * o acesso; com o consentimento RGPD retirado o link morre (404, não há
 * processo para explicar); num processo fechado, ou com um titular por assinar
 * o RGPD, a página explica e não aceita ficheiros; a escrita é feita debaixo
 * do bloqueio da linha do processo, que a retirada também toma.
 *
 * Cada titular tem o seu link (revisão B do #529): o que entra fica nos
 * documentos do processo DESSE titular, como «Documento assinado — <nome>»,
 * pendente de validação (review_status pending, sem created_by: veio do
 * cliente), e a gestora é avisada pelo aviso que já existe para «o cliente
 * submeteu documentos» (funding_documents_submitted — sino + email, nas
 * Definições de Email), com o texto de uma resposta assinada.
 *
 * O link aceita várias respostas (até MAX_REPLY_FILES de cada vez e
 * ProcessClientEmailLink::MAX_LINK_FILES no total) até expirar ou até a
 * gestora o fechar.
 */
class ProcessClientEmailReplyController extends Controller
{
    /** @return array{0: ProcessClientEmailLink, 1: ProcessClientEmail, 2: Proposal} */
    private function findLink(string $token): array
    {
        $link = ProcessClientEmailLink::where('token', $token)
            ->where('status', ProcessClientEmailLink::STATUS_SENT)
            ->firstOrFail();
        $email = ProcessClientEmail::whereKey($link->process_client_email_id)->whereNull('purged_at')->firstOrFail();
        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($link->proposal_id);
        if ($proposal->rgpdWithdrawn()) {
            abort(404);
        }
        // O titular do link tem de continuar no processo.
        $proposal->loadProposalDetails();
        if (! collect($proposal->proposalDetails?->accountHolders ?? [])->contains('id', $link->account_holder_id)) {
            abort(404);
        }

        return [$link, $email, $proposal];
    }

    /** O estado da página, decidido pelo servidor. */
    private static function state(ProcessClientEmailLink $link, Proposal $proposal): string
    {
        return match (true) {
            $link->closed_at !== null => 'closed',
            in_array($proposal->stage, Proposal::COMPLETED_STAGES, true) => 'closed',
            $link->expired() => 'expired',
            $proposal->documentsBlockedByPendingRgpd() => 'awaiting_rgpd',
            (int) $link->files_count >= ProcessClientEmailLink::MAX_LINK_FILES => 'full',
            default => 'open',
        };
    }

    private static function refusalFor(string $state): ?string
    {
        return match ($state) {
            'closed' => 'Este link já foi encerrado. Se precisares de enviar mais alguma coisa, responde ao email ou fala com a tua gestora.',
            'expired' => 'Este link já expirou. Pede à tua gestora que te envie um novo.',
            'awaiting_rgpd' => 'Ainda falta a assinatura do RGPD de um dos titulares. Assim que estiver assinada, podes enviar os documentos.',
            'full' => 'Este link já recebeu o número máximo de ficheiros. Se precisares de enviar mais, fala com a tua gestora.',
            default => null,
        };
    }

    public function show(string $token): Response
    {
        [$link, $email, $proposal] = $this->findLink($token);
        $state = self::state($link, $proposal);
        $sender = $proposal->clientCreditSender();

        $received = $link->replies()->orderBy('id')->pluck('original_name')->filter()->values()->all();

        return Inertia::render('Public/ClientEmailReply', [
            'token'         => $token,
            'state'         => $state,
            'message'       => self::refusalFor($state),
            'processNumber' => $proposal->number ?: ('GC ' . $proposal->id),
            'subject'       => $state === 'open' ? $email->subject : null,
            'recipientName' => $state === 'open' ? $link->recipient_name : null,
            'senderName'    => $sender['name'] ?? null,
            'expiresAt'     => $link->expires_at?->format('d-m-Y'),
            'lastReplyAt'   => $link->last_reply_at?->format('d-m-Y H:i'),
            'received'      => $received,
            'remaining'     => max(0, ProcessClientEmailLink::MAX_LINK_FILES - (int) $link->files_count),
            'limits'        => [
                'label'           => ProcessClientEmailService::limitsLabel(),
                'max_files'       => ProcessClientEmailService::MAX_REPLY_FILES,
                'max_file_bytes'  => ProcessClientEmailService::MAX_FILE_KB * 1024,
                'max_total_bytes' => ProcessClientEmailService::MAX_TOTAL_BYTES,
                'accept'          => '.pdf,.jpg,.jpeg,.png',
            ],
        ]);
    }

    public function upload(Request $request, string $token)
    {
        [$link, $email, $proposal] = $this->findLink($token);

        if ($refusal = self::refusalFor(self::state($link, $proposal))) {
            return back()->withErrors(['files' => $refusal]);
        }

        $request->validate([
            'files'   => 'required|array|min:1|max:' . ProcessClientEmailService::MAX_REPLY_FILES,
            'files.*' => 'required|file|mimes:' . ProcessClientEmailService::MIMES . '|max:' . ProcessClientEmailService::MAX_FILE_KB,
        ], [
            'files.required'  => 'Escolhe o documento assinado.',
            'files.min'       => 'Escolhe o documento assinado.',
            'files.max'       => 'Podes enviar até ' . ProcessClientEmailService::MAX_REPLY_FILES . ' ficheiros de cada vez.',
            'files.*.mimes'   => 'Os documentos têm de ser PDF ou fotografia (JPG ou PNG).',
            'files.*.max'     => 'Cada ficheiro pode ter até 10 MB.',
            'files.*.file'    => 'Um dos ficheiros não chegou inteiro. Tenta de novo.',
            'files.*.required' => 'Um dos ficheiros não chegou inteiro. Tenta de novo.',
        ]);

        $files = $request->file('files', []);
        if (array_sum(array_map(fn ($f) => (int) $f->getSize(), $files)) > ProcessClientEmailService::MAX_TOTAL_BYTES) {
            return back()->withErrors(['files' => 'Os ficheiros somam mais de 20 MB. Envia menos de cada vez.']);
        }

        $written = [];
        try {
            $result = DB::transaction(function () use ($link, $email, $proposal, $files, &$written) {
                // A mesma guarda dentro da escrita, debaixo do bloqueio do
                // processo (a retirada bloqueia a mesma linha) e do link (dois
                // envios em simultâneo pelo mesmo link contam um a seguir ao outro).
                $locked = Proposal::whereKey($proposal->id)->lockForUpdate()->first();
                if (! $locked || $locked->rgpdWithdrawn()) {
                    abort(404);
                }
                $fresh = ProcessClientEmailLink::whereKey($link->id)->lockForUpdate()->first();
                if (! $fresh || $fresh->token === null || ProcessClientEmail::whereKey($email->id)->whereNull('purged_at')->doesntExist()) {
                    abort(404);
                }
                if ($refusal = self::refusalFor(self::state($fresh, $locked))) {
                    return ['refusal' => $refusal];
                }
                if ((int) $fresh->files_count + count($files) > ProcessClientEmailLink::MAX_LINK_FILES) {
                    return ['refusal' => 'Este link só aceita mais ' . (ProcessClientEmailLink::MAX_LINK_FILES - (int) $fresh->files_count) . ' ficheiro(s).'];
                }

                // O titular DESTE link — se ainda for do processo; senão o 1.º.
                $locked->loadProposalDetails();
                $holders = collect($locked->proposalDetails?->accountHolders ?? []);
                // O titular DESTE link, e só ele: um titular removido do processo
                // não deixa os ficheiros cair noutro titular (revisão A, ronda 3).
                $holder = $holders->firstWhere('id', $fresh->account_holder_id);
                if (! $holder) {
                    abort(404);
                }

                $documents = [];
                // LF-100659 — uma resposta = um instante. A cronologia junta os
                // ficheiros de uma resposta por «mesmo link + mesmo segundo»
                // (ClientReplySource); com um now() por ficheiro, um envio que
                // passe a fronteira de um segundo (ficheiros grandes, servidor
                // carregado) aparecia como duas respostas e contava duas vezes.
                $batchAt = now();
                foreach ($files as $file) {
                    $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension());
                    $extension = $extension === 'jpeg' ? 'jpg' : $extension;
                    $path = ProcessClientEmail::directoryFor($locked) . '/' . $email->id . '/respostas/' . Str::uuid() . '.' . $extension;
                    $contents = file_get_contents($file->getRealPath());
                    if ($contents === false || Storage::disk('private')->put($path, Crypt::encrypt($contents)) === false) {
                        throw new \RuntimeException("Falha ao guardar a resposta do cliente em {$path}");
                    }
                    $written[] = $path;
                    @chmod(Storage::disk('private')->path($path), 0600);

                    $original = ProcessClientEmailService::safeName($file->getClientOriginalName(), $extension);
                    $document = Document::create([
                        'name'              => 'Documento assinado — ' . $original,
                        'path'              => $path,
                        'size'              => (int) $file->getSize(),
                        'url'               => null,
                        'proposal_id'       => $locked->id,
                        'account_holder_id' => $holder?->id,
                        'document_type'     => 'client_signed_reply',
                        'is_sensitive'      => true,
                        'encrypted'         => true,
                        'submitted_at'      => $batchAt,
                        'review_status'     => 'pending',
                        'created_by'        => null, // veio do cliente
                    ]);

                    ProcessClientEmailAttachment::create([
                        'process_client_email_id'      => $email->id,
                        'process_client_email_link_id' => $fresh->id,
                        'proposal_id'                  => $locked->id,
                        'source'                       => ProcessClientEmailAttachment::SOURCE_REPLY,
                        'document_id'                  => $document->id,
                        'original_name'                => $original,
                        'mime'                         => ProcessClientEmailService::mimeForExtension($extension),
                        'size'                         => (int) $file->getSize(),
                        'created_at'                   => $batchAt,
                        'updated_at'                   => $batchAt,
                    ]);
                    $documents[] = $document;
                }

                $fresh->update([
                    'last_reply_at' => $batchAt,
                    'files_count'   => (int) $fresh->files_count + count($documents),
                ]);

                \App\Models\ProposalStatusHistory::create([
                    'proposal_id'        => $locked->id,
                    'proposal_status_id' => $locked->proposal_status_id,
                    'user_id'            => $locked->creator_id,
                    'description'        => ($holder?->name ?: 'Cliente') . ' respondeu ao email «' . Str::limit($email->subject, 120) . '» com '
                        . count($documents) . (count($documents) === 1 ? ' documento assinado' : ' documentos assinados') . ' — aguarda validação.',
                ]);

                return ['documents' => $documents, 'holder' => $holder, 'proposal' => $locked];
            });
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            ProcessClientEmailService::deletePaths($written);
            throw $e;
        } catch (\Throwable $e) {
            ProcessClientEmailService::deletePaths($written);
            Log::error('Falha ao guardar a resposta do cliente ao email do processo', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);

            return back()->withErrors(['files' => 'Falha ao guardar os ficheiros. Tenta novamente.']);
        }

        if (isset($result['refusal'])) {
            return back()->withErrors(['files' => $result['refusal']]);
        }

        // O aviso que já existe para «o cliente submeteu documentos»: sino e
        // email à gestora, pelas Definições de Email. Best effort.
        try {
            EmailNotificationService::send(
                'funding_documents_submitted',
                [
                    'proposal_id'            => $result['proposal']->id,
                    'proposal_number'        => $result['proposal']->number,
                    'client_name'            => $result['holder']?->name,
                    'signed_reply'           => true,
                    'email_subject'          => $email->subject,
                    'documents_count'        => count($result['documents']),
                    'submitted_at_formatted' => now()->format('d-m-Y H:i'),
                    'proposal_detail_url'    => url("/processos/detalhe/{$result['proposal']->detailKey()}"),
                ],
                $result['proposal'],
                null,
                null
            );
        } catch (\Throwable $e) {
            Log::warning('Falha ao avisar a gestora da resposta assinada do cliente', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);
        }

        return redirect()->route('public.client-email-reply.show', ['token' => $token]);
    }
}
