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
 *    o CC procura-se página a página no texto. Cifrado ou ilegível: texto
 *    vazio, o anexo fica na mesma.
 *  - Fotografia: OCR local (tesseract).
 *
 * LF-1662 Q1 a) (17/11): antes de o documento estar ligado a um titular com o
 * consentimento RGPD assinado, NADA dele vai a um modelo, nem para o ler nem
 * para ver se é um CC: no upload ($allowCitizenCard = false) tudo corre no
 * servidor (pdftotext, tesseract). A visão do Azure (D1 b, MidaImageReader) só
 * é chamada com $allowCitizenCard, depois de quem chama ter verificado o
 * consentimento (MidaAttachmentController::linkCitizenCard). Um CC que o OCR
 * local não reconheça não sai por isso: o texto fica guardado, cifrado, e o
 * prompt (MidaAttachmentPrompt) só o mostra com o titular e o consentimento.
 *
 * Orçamento (#996, C1): com um MidaExtractionBudget, o tempo do pedido tem
 * teto (ficheiro fora de prazo = sem texto).
 *
 * CC (D5 b): sem $allowCitizenCard, um ficheiro que pareça um Cartão de
 * Cidadão sai com texto null e cc_suspected — o texto lido para o decidir é
 * deitado fora aqui e não chega a quem chama.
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
    public function extract(#[\SensitiveParameter] string $bytes, string $mime, bool $allowCitizenCard = false, ?MidaExtractionBudget $budget = null): array
    {
        if ($budget?->expired()) {
            // Começa depois do prazo do pedido: guarda-se sem texto (nada sai).
            Log::info('Mida: anexo guardado sem extração (orçamento do pedido esgotado)', ['mime' => $mime]);

            return ['text' => '', 'page_count' => null, 'detected_type' => 'other', 'cc_suspected' => false];
        }

        [$text, $pages, $visionSaysCc, $visionType] = $mime === 'application/pdf'
            ? [...array_slice($this->pdfText($bytes, $allowCitizenCard, $budget), 0, 3), null]
            : $this->imageText($bytes, $mime, $allowCitizenCard, $budget);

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
     * [texto, páginas, parece um CC]. O CC procura-se PÁGINA A PÁGINA (num
     * dossier, a frente do CC é uma página entre recibos): o texto de cada
     * página passa pelo classificador com o limite de um cartão. Sem visão
     * (LF-1662 Q1 a): uma página que o texto não mostre como CC fica como não
     * CC, e o seu texto só chega ao modelo com o titular e o consentimento.
     *
     * @return array{0: string, 1: ?int, 2: bool, 3: list<string>}
     */
    private function pdfText(#[\SensitiveParameter] string $bytes, bool $allowCitizenCard, ?MidaExtractionBudget $budget): array
    {
        $dir = null;
        $cap = config('services.fine.vision_max_pages');
        try {
            $dir = rtrim(FineOcr::tmpDir(), '/\\').'/mida_attach_'.bin2hex(random_bytes(12));
            if (! @mkdir($dir, 0700)) {
                return ['', null, false, []];
            }
            $file = $dir.'/input.pdf';
            if (file_put_contents($file, $bytes) !== strlen($bytes)) {
                return ['', null, false, []];
            }
            @chmod($file, 0600);
            $pages = FineOcr::pdfPages($file);
            // O OCR da FINE lê até services.fine.vision_max_pages: no chat só as
            // primeiras OCR_MAX_PAGES (corre no pedido do upload e partilha as
            // vagas de OCR da FINE); reposto no finally.
            config(['services.fine.vision_max_pages' => min(self::OCR_MAX_PAGES, max(1, (int) ($cap ?: self::OCR_MAX_PAGES)))]);
            $result = $this->pdf->extract($file, self::MAX_PAGES);
            $text = (string) $result['text'];
            $pageTexts = is_array($result['page_texts'] ?? null) ? array_values($result['page_texts']) : (preg_split('/\f/u', $text) ?: []);
            $cc = false;
            if (! $allowCitizenCard) {
                foreach ($pageTexts as $pageText) {
                    if (MidaAttachmentClassifier::looksLikeCitizenCard((string) $pageText, 1)) {
                        $cc = true;
                        break;
                    }
                }
            }

            return [$text, $pages > 0 ? $pages : (int) $result['page_count'], $cc, array_map('strval', $pageTexts)];
        } catch (Throwable $e) {
            // Cifrado com palavra-passe, corrompido, OCR indisponível: fica sem texto.
            Log::info('Mida: anexo PDF sem texto extraído', ['error_class' => $e::class]);

            return ['', null, false, []];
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

    /**
     * LF-1661 (M1) — o texto das páginas que parecem um CC, lido SÓ no servidor
     * (pdftotext / OCR local / tesseract), para confirmar o titular antes de
     * qualquer chamada ao Azure. Nada daqui vai a um modelo nem fica guardado.
     *
     * @return list<string>
     */
    public function citizenCardPages(#[\SensitiveParameter] string $bytes, string $mime): array
    {
        $texts = $mime === 'application/pdf' ? $this->pdfText($bytes, false, null)[3] : [$this->localOcr($bytes)];

        return array_values(array_filter($texts, fn (string $text) => MidaAttachmentClassifier::looksLikeCitizenCard($text, 1)));
    }

    /** @return array{0: ?string, 1: int, 2: bool, 3: ?string} */
    private function imageText(#[\SensitiveParameter] string $bytes, string $mime, bool $allowCitizenCard, ?MidaExtractionBudget $budget): array
    {
        if (! $allowCitizenCard) {
            // LF-1662 Q1 a): no upload, só o OCR local; nada vai ao Azure.
            $text = $this->localOcr($bytes);
            if (MidaAttachmentClassifier::looksLikeCitizenCard($text, 1)) {
                return [null, 1, true, 'cc'];
            }

            return [$text, 1, false, null];
        }

        $timeout = $budget ? $budget->takeVisionCall(AzureMidaImageReader::TIMEOUT_SECONDS) : null;
        if ($budget && $timeout === null) {
            // Sem orçamento para a visão: fica sem texto (nada sai).
            Log::info('Mida: fotografia anexada sem leitura (orçamento do pedido esgotado)');

            return ['', 1, false, null];
        }

        try {
            $read = $this->images->read($bytes, $mime, $timeout);
        } catch (Throwable $e) {
            Log::info('Mida: fotografia anexada sem texto lido', ['error_class' => $e::class]);

            return ['', 1, false, null];
        }

        return [(string) $read['text'], 1, (bool) $read['citizen_card'], $read['detected_type'] ?? null];
    }

    /** OCR local de uma fotografia (no servidor; nada vai a um modelo). */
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
