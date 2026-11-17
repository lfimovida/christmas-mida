<?php

namespace App\Services\Mida\Attachments;

use App\Models\MidaAttachment;
use App\Models\MidaConversation;
use App\Models\User;
use App\Services\DocumentStorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * LF-1661 — guardar, ler e apagar os anexos do chat da Mida.
 *
 * Higiene (decisão D4 a, sem antivírus na fase 1): o tipo real vem do finfo,
 * nunca da extensão nem do Content-Type; só PDF, JPEG e PNG (SVG, HTML,
 * executáveis e tudo o resto recusados); as imagens são decodificadas e
 * recodificadas (sai o EXIF/GPS, os chunks de texto e bytes colados no fim;
 * lado maior até MAX_IMAGE_SIDE). O ficheiro fica cifrado (Crypt) no disco
 * privado, 0600, como os documentos de identidade (DocumentStorageService).
 *
 * Apagar: ficheiro primeiro, linha depois. Os discos não lançam num delete
 * falhado (devolvem false): nesse caso a linha fica sem nome nem texto e com
 * expires_at = agora, para o mida:purge-attachments diário voltar a tentar.
 * Os logs levam ids, nunca o nome do ficheiro nem o texto.
 */
class MidaAttachmentStore
{
    public const DIRECTORY = 'mida-attachments';

    public const RETENTION_DAYS = 30;

    public const MAX_IMAGE_SIDE = 4096;

    /** Teto de pixels antes de decodificar (uma «bomba» de 1 KB pode pedir GBs ao GD). */
    private const MAX_SOURCE_PIXELS = 40_000_000;

    public const ALLOWED = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public const REFUSED_TYPE = 'Só aceito PDF, JPG ou PNG.';

    public const REFUSED_SIZE = 'Cada ficheiro pode ter até 15 MB.';

    public const REFUSED_IMAGE = 'Não consegui abrir esta imagem.';

    public function __construct(private readonly MidaAttachmentExtractor $extractor) {}

    /**
     * Verifica um ficheiro antes de gastar o limite diário. null = aceite,
     * senão a razão (pt-PT).
     */
    public static function refusal(UploadedFile $file): ?string
    {
        if (! $file->isValid()) {
            return self::REFUSED_SIZE;
        }
        $size = (int) $file->getSize();
        if ($size < 1 || $size > \App\Support\MidaUploadLimit::MAX_FILE_BYTES) {
            return self::REFUSED_SIZE;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        if (! is_string($mime) || ! isset(self::ALLOWED[$mime])) {
            return self::REFUSED_TYPE;
        }
        if ($mime !== 'application/pdf') {
            $info = @getimagesize($file->getRealPath());
            if (! $info || ($info['mime'] ?? null) !== $mime || $info[0] < 1 || $info[1] < 1
                || $info[0] * $info[1] > self::MAX_SOURCE_PIXELS) {
                return self::REFUSED_IMAGE;
            }
        }

        return null;
    }

    /** Guarda um ficheiro já aceite por refusal(), extrai o texto e devolve a linha. */
    public function store(UploadedFile $file, MidaConversation $conversation, User $user, ?MidaExtractionBudget $budget = null): MidaAttachment
    {
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $bytes = (string) file_get_contents($file->getRealPath());
        if ($mime !== 'application/pdf') {
            $bytes = self::reencode($bytes, $mime);
        }
        $extracted = $this->extractor->extract($bytes, $mime, budget: $budget);

        $path = self::DIRECTORY.'/'.$conversation->id.'/'.Str::random(40).'.'.self::ALLOWED[$mime];
        $disk = Storage::disk(DocumentStorageService::DISK);
        if ($disk->put($path, Crypt::encrypt($bytes)) === false) {
            throw new RuntimeException('Não foi possível guardar o ficheiro.');
        }
        if (! @chmod($disk->path($path), 0600)) {
            Log::warning('Mida: anexo guardado sem permissões 0600', ['conversation_id' => (int) $conversation->id]);
        }

        try {
            return MidaAttachment::create([
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
                'original_name' => self::safeName($file->getClientOriginalName(), self::ALLOWED[$mime]),
                'mime' => $mime,
                'size' => strlen($bytes),
                'sha256' => hash('sha256', $bytes),
                'path' => $path,
                'encrypted' => true,
                // D5 b: um CC sai do extrator com texto null; nada a guardar.
                'extracted_text' => $extracted['text'],
                'page_count' => $extracted['page_count'],
                'detected_type' => $extracted['detected_type'],
                'cc_suspected' => $extracted['cc_suspected'],
                'expires_at' => now()->addDays(self::RETENTION_DAYS),
            ]);
        } catch (\Throwable $e) {
            if ($disk->delete($path) === false) {
                Log::warning('Mida: anexo sem linha ficou no disco', ['conversation_id' => (int) $conversation->id]);
            }
            throw $e;
        }
    }

    /** Os bytes originais (decifrados) para a descarga do dono. */
    public static function contents(MidaAttachment $attachment): ?string
    {
        if (! $attachment->path) {
            return null;
        }
        $disk = Storage::disk(DocumentStorageService::DISK);
        $raw = $disk->exists($attachment->path) ? $disk->get($attachment->path) : null;
        if (! is_string($raw)) {
            return null;
        }

        return $attachment->encrypted ? Crypt::decrypt($raw) : $raw;
    }

    /**
     * LF-1661 (M1) — as páginas que parecem um CC, lidas só no servidor, para
     * confirmar o titular antes do Azure.
     *
     * @return list<string>
     */
    public function citizenCardPages(MidaAttachment $attachment): array
    {
        $bytes = self::contents($attachment);

        return $bytes === null ? [] : $this->extractor->citizenCardPages($bytes, $attachment->mime);
    }

    /**
     * D5 b: lê o CC (fora de qualquer lock: a visão do Azure pode demorar).
     * O texto só fica guardado por saveCitizenCard, depois de a regra do
     * consentimento ser verificada outra vez com lock.
     *
     * $matchedPages: as páginas que citizenCardPages leu e que confirmaram o
     * titular. Num PDF fica SÓ o texto dessas páginas (um dossier pode ter
     * documentos de outras pessoas); um PDF nunca vai à visão.
     *
     * @param  list<string>  $matchedPages
     * @return array{text: string, page_count: ?int}
     */
    public function readCitizenCard(MidaAttachment $attachment, #[\SensitiveParameter] array $matchedPages): array
    {
        if ($attachment->mime === 'application/pdf') {
            return ['text' => mb_substr(trim(implode("\f", $matchedPages)), 0, MidaAttachmentExtractor::MAX_STORED_CHARS), 'page_count' => $attachment->page_count];
        }
        $bytes = self::contents($attachment);
        if ($bytes === null) {
            return ['text' => '', 'page_count' => $attachment->page_count];
        }
        $extracted = $this->extractor->extract($bytes, $attachment->mime, allowCitizenCard: true);

        return ['text' => (string) ($extracted['text'] ?? ''), 'page_count' => $extracted['page_count'] ?? $attachment->page_count];
    }

    /** Guarda o titular e o texto lido. Quem chama tem o lock e verificou a regra. */
    public static function saveCitizenCard(MidaAttachment $attachment, int $proposalId, int $holderId, #[\SensitiveParameter] array $read): MidaAttachment
    {
        $attachment->forceFill([
            'proposal_id' => $proposalId,
            'account_holder_id' => $holderId,
            'cc_unlocked_at' => now(),
            'extracted_text' => $read['text'],
            'page_count' => $read['page_count'],
            'detected_type' => 'cc',
        ])->save();

        return $attachment;
    }

    // ------------------------------------------------------------- apagar --

    public static function purgeForConversation(int $conversationId): int
    {
        return self::purge(MidaAttachment::where('conversation_id', $conversationId)->get());
    }

    /** @param  iterable<int>  $messageIds */
    public static function purgeForMessages(iterable $messageIds): int
    {
        $ids = collect($messageIds)->map(fn ($id) => (int) $id)->filter()->values()->all();

        return $ids === [] ? 0 : self::purge(MidaAttachment::whereIn('message_id', $ids)->get());
    }

    /** RGPD: o CC de um titular deste processo (ligado ao processo em D5 b). */
    public static function purgeForProposal(int $proposalId): int
    {
        return self::purge(MidaAttachment::where('proposal_id', $proposalId)->get());
    }

    public static function purgeForUser(int $userId): int
    {
        return self::purge(MidaAttachment::where('user_id', $userId)->get());
    }

    /**
     * D2: os que passaram expires_at sem nunca terem sido arquivados, e os que
     * ficaram sem conversa (uma limpeza anterior que não conseguiu apagar).
     */
    public static function purgeExpired(): int
    {
        $expired = MidaAttachment::whereNull('filed_at')->where('expires_at', '<=', now())->get();
        $orphans = MidaAttachment::whereNotExists(fn ($q) => $q->selectRaw('1')->from('mida_conversations')
            ->whereColumn('mida_conversations.id', 'mida_attachments.conversation_id'))->get();

        return self::purge($expired->merge($orphans)->unique('id'));
    }

    /**
     * @param  Collection<int, MidaAttachment>  $attachments
     * @return int quantos ficaram por apagar do disco (voltam a ser tentados)
     */
    public static function purge(Collection $attachments): int
    {
        $failed = 0;
        foreach ($attachments as $attachment) {
            $deleted = true;
            if ($attachment->path) {
                try {
                    $deleted = DocumentStorageService::deleteFile($attachment->path);
                } catch (\Throwable $e) {
                    $deleted = false;
                }
            }
            if ($deleted) {
                DB::table('mida_attachments')->where('id', $attachment->id)->delete();

                continue;
            }
            $failed++;
            Log::warning('Mida: ficheiro anexado ficou no disco; a linha fica para nova tentativa', ['attachment_id' => (int) $attachment->id]);
            DB::table('mida_attachments')->where('id', $attachment->id)->update([
                'original_name' => Crypt::encryptString('Removido'),
                'extracted_text' => null,
                'expires_at' => now(),
                'filed_at' => null,
                'updated_at' => now(),
            ]);
        }

        return $failed;
    }

    // ----------------------------------------------------------- higiene --

    /** Decodifica e recodifica: sem EXIF/GPS, orientação aplicada, lado maior ≤ MAX_IMAGE_SIDE. */
    public static function reencode(#[\SensitiveParameter] string $bytes, string $mime): string
    {
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new RuntimeException(self::REFUSED_IMAGE);
        }
        try {
            if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
                $rotated = match ((int) ($exif['Orientation'] ?? 1)) {
                    3 => imagerotate($image, 180, 0),
                    6 => imagerotate($image, -90, 0),
                    8 => imagerotate($image, 90, 0),
                    default => null,
                };
                if ($rotated instanceof \GdImage) {
                    imagedestroy($image);
                    $image = $rotated;
                }
            }
            $w = imagesx($image);
            $h = imagesy($image);
            $longest = max($w, $h);
            if ($longest > self::MAX_IMAGE_SIDE) {
                $scale = self::MAX_IMAGE_SIDE / $longest;
                $resized = imagescale($image, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
                if ($resized instanceof \GdImage) {
                    imagedestroy($image);
                    $image = $resized;
                }
            }
            ob_start();
            try {
                if ($mime === 'image/png') {
                    imagesavealpha($image, true);
                    $ok = imagepng($image, null, 6);
                } else {
                    $ok = imagejpeg($image, null, 88);
                }
                $clean = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            if (! $ok || ! is_string($clean) || $clean === '') {
                throw new RuntimeException(self::REFUSED_IMAGE);
            }

            return $clean;
        } finally {
            imagedestroy($image);
        }
    }

    /** O nome mostrado ao dono: sem caminho nem controlos, com a extensão do tipo real. */
    private static function safeName(string $name, string $extension): string
    {
        $base = pathinfo(str_replace('\\', '/', $name), PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $base));
        $base = mb_substr($base !== '' ? $base : 'documento', 0, 150);

        return $base.'.'.$extension;
    }
}
