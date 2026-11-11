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
 *    o CC procura-se página a página (texto e, nas páginas curtas ou só de imagem, a visão). Cifrado ou ilegível:
 *    texto vazio, o anexo fica na mesma.
 *  - Fotografia: primeiro o OCR local (tesseract) só para ver se é um CC; se
 *    não parecer, o modelo de visão do Azure (D1 b, MidaImageReader).
 *
 * Orçamento (#996, C1): com um MidaExtractionBudget, as chamadas à visão e o
 * tempo do pedido têm teto. Sem orçamento falha-se para o lado seguro: página
 * por verificar = CC suspeito; fotografia ou ficheiro fora de prazo = sem texto.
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

    /**
     * LF-1661 (revisão) — uma página de um PDF com camada de texto com menos do
     * que isto (texto colapsado) é tratada como página só de imagem: vai à visão.
     */
    public const IMAGE_PAGE_MAX_CHARS = 50;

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
            ? [...$this->pdfText($bytes, $allowCitizenCard, $budget), null]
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
     * página passa pelo classificador com o limite de um cartão, e as páginas
     * que podem ser um cartão sem o texto o mostrar vão ao teste de CC da visão,
     * nas primeiras OCR_MAX_PAGES:
     *  - digitalizado: cada página curta (texto do OCR ≤ CARD_MAX_CHARS, ou vazio);
     *  - com camada de texto: cada página só de imagem (< IMAGE_PAGE_MAX_CHARS).
     * Se a visão falhar, fica suspeito.
     *
     * @return array{0: string, 1: ?int, 2: bool}
     */
    private function pdfText(#[\SensitiveParameter] string $bytes, bool $allowCitizenCard, ?MidaExtractionBudget $budget): array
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
            $pageTexts = is_array($result['page_texts'] ?? null) ? array_values($result['page_texts']) : (preg_split('/\f/u', $text) ?: []);
            $ocr = (bool) ($result['ocr'] ?? false);
            $cc = false;
            if (! $allowCitizenCard) {
                foreach ($pageTexts as $pageText) {
                    if (MidaAttachmentClassifier::looksLikeCitizenCard((string) $pageText, 1)) {
                        $cc = true;
                        break;
                    }
                }
                if (! $cc) {
                    $cc = $this->visionFindsCitizenCard($file, $dir, $pageTexts, $ocr, $pages > 0 ? $pages : count($pageTexts), $budget);
                }
            }

            return [$text, $pages > 0 ? $pages : (int) $result['page_count'], $cc];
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

    /**
     * As páginas que podem ser um cartão (ver pdfText), vistas pelo leitor de
     * imagens, até OCR_MAX_PAGES. Pára no primeiro CC. Na dúvida, sim.
     *
     * @param  list<string>  $pageTexts
     */
    private function visionFindsCitizenCard(string $file, string $dir, array $pageTexts, bool $ocr, int $pageCount, ?MidaExtractionBudget $budget): bool
    {
        $last = min(self::OCR_MAX_PAGES, $pageCount);
        for ($page = 1; $page <= $last; $page++) {
            $chars = mb_strlen(trim((string) preg_replace('/\s+/u', ' ', (string) ($pageTexts[$page - 1] ?? ''))));
            $candidate = $ocr ? $chars <= MidaAttachmentClassifier::CARD_MAX_CHARS : $chars < self::IMAGE_PAGE_MAX_CHARS;
            if (! $candidate) {
                continue;
            }
            $timeout = $budget ? $budget->takeVisionCall(AzureMidaImageReader::TIMEOUT_SECONDS) : AzureMidaImageReader::TIMEOUT_SECONDS;
            if ($timeout === null) {
                // Sem orçamento para a verificar: na dúvida, CC (o texto não sai).
                Log::info('Mida: página de PDF por verificar (orçamento do pedido esgotado); fica suspeito');

                return true;
            }
            if ($this->pageLooksLikeCitizenCard($file, $dir, $page, $timeout)) {
                return true;
            }
        }

        return false;
    }

    private function pageLooksLikeCitizenCard(string $file, string $dir, int $page, int $timeout): bool
    {
        try {
            $prefix = $dir.'/page-'.$page;
            $render = Process::timeout(30)->run([(string) config('services.fine.pdftoppm_bin', 'pdftoppm') ?: 'pdftoppm',
                '-f', (string) $page, '-l', (string) $page, '-scale-to', '1600', '-png', '-singlefile', $file, $prefix]);
            $png = $prefix.'.png';
            if (! $render->successful() || ! is_file($png)) {
                return true;
            }
            @chmod($png, 0600);
            $read = $this->images->read((string) file_get_contents($png), 'image/png', $timeout);
            @unlink($png);

            return (bool) ($read['citizen_card'] ?? false);
        } catch (Throwable $e) {
            Log::info('Mida: verificação de CC de uma página de PDF falhou; fica suspeito', ['error_class' => $e::class]);

            return true;
        }
    }

    /** @return array{0: ?string, 1: int, 2: bool, 3: ?string} */
    private function imageText(#[\SensitiveParameter] string $bytes, string $mime, bool $allowCitizenCard, ?MidaExtractionBudget $budget): array
    {
        if (! $allowCitizenCard && MidaAttachmentClassifier::looksLikeCitizenCard($this->localOcr($bytes), 1)) {
            return [null, 1, true, 'cc'];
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
