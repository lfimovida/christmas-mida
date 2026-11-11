<?php

namespace App\Services\Mida\Attachments;

use App\Services\Fine\FineOcr;
use App\Services\Mida\Attachments\Contracts\MidaImageReader;
use App\Services\Mida\External\MidaExternalPdfExtractor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * LF-1661 — o texto de um anexo do chat, extraído no servidor. O ficheiro em
 * bruto nunca vai ao modelo do chat.
 *
 *  - PDF: MidaExternalPdfExtractor (pdftotext; OCR local FineOcr quando é
 *    digitalizado), só as primeiras MAX_PAGES páginas (OCR_MAX_PAGES no OCR);
 *    a primeira página de um digitalizado passa também pelo teste de CC da visão. Cifrado ou ilegível:
 *    texto vazio, o anexo fica na mesma.
 *  - Fotografia: primeiro o OCR local (tesseract) só para ver se é um CC; se
 *    não parecer, o modelo de visão do Azure (D1 b, MidaImageReader).
 *
 * CC (D5 b): sem $allowCitizenCard, um ficheiro que pareça um Cartão de
 * Cidadão sai com texto null e cc_suspected — o texto lido para o decidir é
 * deitado fora aqui e não chega a quem chama. Uma fotografia que o OCR local
 * já reconhece como CC nem vai ao Azure.
 */
class MidaAttachmentExtractor
{
    public const MAX_PAGES = 30;

    /** LF-1661 (revisão) — páginas lidas por OCR num PDF digitalizado do chat. */
    public const OCR_MAX_PAGES = 10;

    /** Teto do texto guardado (cifrado); o prompt só leva PROMPT_CHARS por ficheiro. */
    public const MAX_STORED_CHARS = 200000;

    public function __construct(
        private readonly MidaImageReader $images,
        private readonly MidaExternalPdfExtractor $pdf = new MidaExternalPdfExtractor,
    ) {}

    /**
     * @return array{text: ?string, page_count: ?int, detected_type: string, cc_suspected: bool}
     */
    public function extract(#[\SensitiveParameter] string $bytes, string $mime, bool $allowCitizenCard = false): array
    {
        [$text, $pages, $visionSaysCc, $visionType] = $mime === 'application/pdf'
            ? [...$this->pdfText($bytes, $allowCitizenCard), null]
            : $this->imageText($bytes, $mime, $allowCitizenCard);

        if ($text === null) {
            // Só imageText devolve null: o OCR local viu um CC e o Azure não foi chamado.
            return ['text' => null, 'page_count' => $pages, 'detected_type' => 'cc', 'cc_suspected' => true];
        }

        $cc = $visionSaysCc || MidaAttachmentClassifier::looksLikeCitizenCard($text, $pages);
        if ($cc && ! $allowCitizenCard) {
            return ['text' => null, 'page_count' => $pages, 'detected_type' => 'cc', 'cc_suspected' => true];
        }
        $type = $cc ? 'cc' : MidaAttachmentClassifier::detect($text, $pages);
        if ($type === 'other' && is_string($visionType) && $visionType !== 'cc') {
            $type = $visionType;
        }

        return [
            'text' => mb_substr(trim($text), 0, self::MAX_STORED_CHARS),
            'page_count' => $pages,
            'detected_type' => $type,
            'cc_suspected' => $cc,
        ];
    }

    /**
     * [texto, páginas, a visão diz CC]. Um PDF digitalizado (texto do OCR) leva
     * também a primeira página ao mesmo teste de CC das fotografias: o OCR pode
     * estragar o cabeçalho e a MRZ. Se essa verificação falhar, fica suspeito.
     *
     * @return array{0: string, 1: ?int, 2: bool}
     */
    private function pdfText(#[\SensitiveParameter] string $bytes, bool $allowCitizenCard): array
    {
        $dir = null;
        $cap = config('services.fine.vision_max_pages');
        try {
            $dir = rtrim(FineOcr::tmpDir(), '/\\').'/mida_attach_'.bin2hex(random_bytes(12));
            if (! @mkdir($dir, 0700)) {
                return ['', null, false];
            }
            $file = $dir.'/input.pdf';
            if (file_put_contents($file, $bytes) !== strlen($bytes)) {
                return ['', null, false];
            }
            @chmod($file, 0600);
            $pages = FineOcr::pdfPages($file);
            // O OCR da FINE lê até services.fine.vision_max_pages: no chat só as
            // primeiras OCR_MAX_PAGES (corre no pedido do upload e partilha as
            // vagas de OCR da FINE); reposto no finally.
            config(['services.fine.vision_max_pages' => min(self::OCR_MAX_PAGES, max(1, (int) ($cap ?: self::OCR_MAX_PAGES)))]);
            $result = $this->pdf->extract($file, self::MAX_PAGES);
            $text = (string) $result['text'];
            $visionCc = false;
            if (($result['ocr'] ?? false) && ! $allowCitizenCard && trim($text) !== ''
                && ! MidaAttachmentClassifier::looksLikeCitizenCard($text, $pages)) {
                $visionCc = $this->firstPageLooksLikeCitizenCard($file, $dir);
            }

            return [$text, $pages > 0 ? $pages : (int) $result['page_count'], $visionCc];
        } catch (Throwable $e) {
            // Cifrado com palavra-passe, corrompido, OCR indisponível: fica sem texto.
            Log::info('Mida: anexo PDF sem texto extraído', ['error_class' => $e::class]);

            return ['', null, false];
        } finally {
            config(['services.fine.vision_max_pages' => $cap]);
            if ($dir !== null) {
                foreach (glob($dir.'/*') ?: [] as $leftover) {
                    @unlink($leftover);
                }
                @rmdir($dir);
            }
        }
    }

    /** A primeira página de um PDF digitalizado vista pelo leitor de imagens: é um CC? Na dúvida, sim. */
    private function firstPageLooksLikeCitizenCard(string $file, string $dir): bool
    {
        try {
            $prefix = $dir.'/page-1';
            $render = Process::timeout(30)->run([(string) config('services.fine.pdftoppm_bin', 'pdftoppm') ?: 'pdftoppm',
                '-f', '1', '-l', '1', '-scale-to', '1600', '-png', '-singlefile', $file, $prefix]);
            $png = $prefix.'.png';
            if (! $render->successful() || ! is_file($png)) {
                return true;
            }
            @chmod($png, 0600);
            $read = $this->images->read((string) file_get_contents($png), 'image/png');

            return (bool) ($read['citizen_card'] ?? false);
        } catch (Throwable $e) {
            Log::info('Mida: verificação de CC de um PDF digitalizado falhou; fica suspeito', ['error_class' => $e::class]);

            return true;
        }
    }

    /** @return array{0: ?string, 1: int, 2: bool, 3: ?string} */
    private function imageText(#[\SensitiveParameter] string $bytes, string $mime, bool $allowCitizenCard): array
    {
        if (! $allowCitizenCard && MidaAttachmentClassifier::looksLikeCitizenCard($this->localOcr($bytes), 1)) {
            return [null, 1, true, 'cc'];
        }

        try {
            $read = $this->images->read($bytes, $mime);
        } catch (Throwable $e) {
            Log::info('Mida: fotografia anexada sem texto lido', ['error_class' => $e::class]);

            return ['', 1, false, null];
        }

        return [(string) $read['text'], 1, (bool) $read['citizen_card'], $read['detected_type'] ?? null];
    }

    /** Só para decidir «parece um CC»: o texto não sai daqui. */
    private function localOcr(#[\SensitiveParameter] string $bytes): string
    {
        try {
            $result = Process::timeout(60)
                ->env(['OMP_THREAD_LIMIT' => '1'])
                ->input($bytes)
                ->run([(string) config('services.fine.tesseract_bin', 'tesseract') ?: 'tesseract', 'stdin', 'stdout', '-l', 'por+eng']);

            return $result->successful() ? $result->output() : '';
        } catch (Throwable) {
            return '';
        }
    }
}
