<?php

namespace App\Services\Fine;

use App\Services\Mida\Contracts\MidaDeadlineProvider;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaProviderException;
use App\Support\BankNameMatcher;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

/**
 * Turns an uploaded FINE PDF into normalized, per-field-confident values ready
 * to prefill a Mapa de Simulações bank row.
 *
 * Pipeline: PDF -> plain text (pdftotext -layout) -> Azure OpenAI (the same
 * deployment Mida uses — no second AI stack) with a strict-JSON prompt built
 * from the canonical FINE schema -> FineFieldMapper normalization + column map.
 *
 * LF-100447 — when the text layer is unreadable (FineTextLayer: empty, scanned,
 * or Type 3 fonts without ToUnicode that come out as scrambled letters) the
 * pages go to the same deployment as JPEG images instead (pdftoppm), with the
 * same system prompt and the same JSON contract.
 */
class FineExtractionService
{
    /** LF-100211 (M1) — um PDF com FINEs de bancos diferentes. */
    public const MULTIPLE_BANKS_MESSAGE = 'Este PDF tem FINEs de mais do que um banco — carrega uma FINE por banco.';

    /** LF-100211 (S1) — a extração não encontrou nenhum dos números de uma FINE. */
    public const NOT_A_FINE_MESSAGE = 'Este PDF não parece uma FINE — não foi encontrado montante, prazo, taxa nem prestação. Confirma o ficheiro.';

    /** O modelo não devolveu JSON que se leia. */
    public const INVALID_RESPONSE_MESSAGE = 'O serviço de IA não devolveu um resultado válido para a FINE.';

    /** LF-1165 — o modelo esgotou o limite de resposta (finish_reason=length). */
    public const TRUNCATED_MESSAGE = 'A resposta do serviço de IA foi cortada antes do fim (a FINE tem mais cenários do que o limite de resposta permite). Avisa a equipa técnica — limite FINE_MAX_TOKENS.';

    /**
     * LF-100447 — nem o texto nem as imagens das páginas deram uma FINE: o que
     * a GC pode fazer a seguir.
     */
    public const UNREADABLE_PDF_MESSAGE = 'O PDF da FINE não tem texto legível e não foi possível lê-lo como imagem; peça a FINE original ao banco ou preencha o Mapa à mão.';

    /**
     * LF-100447 — a leitura por imagem esbarrou no limite por minuto do
     * serviço de IA (as páginas como imagem gastam muito mais do que o texto).
     */
    public const VISION_RATE_LIMITED_MESSAGE = 'O PDF da FINE não tem texto legível e a leitura das páginas como imagem esbarrou no limite de utilização do serviço de IA. Tenta novamente dentro de um minuto; se voltar a falhar, peça a FINE original ao banco ou preencha o Mapa à mão.';

    /**
     * Os campos sem os quais nenhuma FINE existe: montante, prazo, as taxas
     * (TAN, taxa fixa, spread — o esquema não tem TAEG) e a prestação.
     */
    public const KEY_FIELDS = ['montante_credito', 'prazo_meses', 'tan', 'taxa_fixa_taxa', 'spread', 'prestacao'];

    /**
     * Revisão P-3 — nomes normalizados que não dizem que banco é: «Caixa» é a
     * CGD, o Crédito Agrícola ou o Montepio (ver BankNameMatcher::ALIASES).
     */
    private const AMBIGUOUS_BANK_NAMES = ['caixa'];

    /** Palavras de FINE no texto do OCR a partir das quais um «não é FINE» ainda se confirma pelas imagens. */
    private const OCR_ANCHORS_TO_RETRY = 3;


    /**
     * LF-100212 — o que o processo diz, só durante uma extração: o tipo de
     * crédito (intervalos plausíveis) e o montante pedido (nota).
     */
    private array $process = [];

    /**
     * LF-1524 — até quando (microtime) pode correr esta extração: o pedido web
     * tem 300 s (Apache) e não há fila de trabalhos em produção. Uma parte nova
     * (texto, OCR ou imagens) só começa se couber; senão a extração acaba com o
     * que leu e diz que páginas ficaram por ler.
     */
    private float $deadline = INF;

    /** @var Closure(float): void */
    private readonly Closure $sleeper;

    /**
     * LF-100612 — quem lê agora: $provider até ele falhar, depois
     * $fallbackProvider até ao fim desta extração (as partes seguintes já não
     * voltam ao primeiro: uma FINE lida por dois modelos às fatias seria
     * pior do que uma lida por um).
     */
    private MidaProvider $reader;

    /** LF-100612 — o $provider falhou nesta extração e o $fallbackProvider leu o resto. */
    private bool $fellBack = false;

    /** LF-100612 — esta extração chegou a chamar um modelo (antes disso, ninguém leu). */
    private bool $called = false;

    /**
     * LF-100612 (revisão #879) — segundos gastos na tentativa falhada do
     * $provider: não contam como tempo de leitura (duração das partes, janela
     * das imagens depois do OCR), só o prazo total da extração os vê.
     */
    private float $wastedSeconds = 0.0;

    /** Segundos da última chamada que DEU resposta (sem a tentativa falhada). */
    private float $lastCallSeconds = 0.0;

    /**
     * @param  Closure(float): void|null  $sleeper  Espera em segundos entre partes
     *   (FINE_TOKENS_PER_MINUTE); os testes injetam um que só regista.
     * @param  MidaProvider|null  $fallbackProvider  LF-100612 — quem repete a
     *   leitura quando o $provider falha (resposta cortada, erro HTTP ou de
     *   ligação, tempo esgotado, JSON inválido). null = sem recurso, como antes.
     */
    public function __construct(
        private readonly MidaProvider $provider,
        private readonly FineFieldMapper $mapper,
        ?Closure $sleeper = null,
        private readonly ?MidaProvider $fallbackProvider = null,
    ) {
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            usleep((int) round(max(0.0, $seconds) * 1_000_000));
        };
        $this->reader = $provider;
    }

    /**
     * LF-100612 — quem leu a última extração (também depois de uma falha):
     * o nome do provider (`fireworks`, `azure`), ou `<recurso>_fallback`
     * (`azure_fallback`) quando o primeiro falhou e o recurso leu. Fica em
     * fine_extractions.ai_provider.
     */
    public function providerUsed(): ?string
    {
        if (! $this->called) {
            // Falhou antes de qualquer chamada (PDF ilegível, OCR…): ninguém leu.
            return null;
        }

        return $this->fellBack ? $this->reader->name() . '_fallback' : $this->reader->name();
    }

    /**
     * @param  array  $process  ['loan_amount' => float|null, 'financing_type' => ?string]
     *                          — o pedido e o tipo de crédito do processo (LF-100212).
     * @return array{extracted: array, confidence: array, mapped: array, scenarios: array, raw_response: string}
     *
     * @throws RuntimeException on any unrecoverable failure (caller surfaces it).
     */
    public function extractFromPdf(string $absolutePath, array $process = []): array
    {
        $this->process = $process;
        $this->reader = $this->provider;
        $this->fellBack = false;
        $this->called = false;
        $this->wastedSeconds = 0.0;
        $this->lastCallSeconds = 0.0;
        $budget = (int) config('services.fine.total_budget_seconds', 240);
        $this->deadline = $budget > 0 ? microtime(true) + $budget : INF;
        // Revisão #762 (MED) — o prazo vale também DENTRO de cada pedido: o
        // provider limita o tempo limite HTTP e as esperas de 429 ao que falta.
        foreach ($this->providers() as $provider) {
            if ($provider instanceof MidaDeadlineProvider) {
                $provider->setDeadline(is_finite($this->deadline) ? $this->deadline : null);
            }
        }
        try {
            $result = $this->read($absolutePath);
            $result['ai_provider'] = $this->providerUsed();

            return $result;
        } finally {
            $this->process = [];
            $this->deadline = INF;
            foreach ($this->providers() as $provider) {
                if ($provider instanceof MidaDeadlineProvider) {
                    $provider->setDeadline(null);
                }
            }
        }
    }

    /** @return list<MidaProvider> */
    private function providers(): array
    {
        return array_values(array_filter([$this->provider, $this->fallbackProvider]));
    }

    /** O caminho de leitura (texto, OCR ou imagens) de extractFromPdf. */
    private function read(string $absolutePath): array
    {
        if (! is_readable($absolutePath)) {
            throw new RuntimeException('Ficheiro FINE não encontrado ou ilegível.');
        }

        $started = microtime(true);
        // Páginas de clientes que um crash deixou em /tmp (OCR e imagens): varre-se
        // a cada extração, não só quando o OCR corre.
        FineOcr::sweepStale();
        $text = $this->pdfToText($absolutePath);

        // LF-100447 — o texto só serve se se ler. Um PDF digitalizado sem OCR dá
        // só form feeds; um PDF impresso pelo PDFCreator/Ghostscript com fontes
        // Type 3 sem ToUnicode dá letras trocadas. Nos dois casos as páginas
        // leem-se como imagem: vão ao mesmo modelo, com o mesmo contrato JSON.
        $layer = FineTextLayer::assess($text);
        $path = 'text';
        // Páginas do PDF quando o texto (do OCR) não as tem todas; null = as do texto.
        $pagesTotal = null;
        if (! $layer['usable']) {
            Log::warning('FINE extraction: unreadable text layer — trying local OCR', [
                'text_chars' => mb_strlen($text),
            ] + $layer);

            // Primeiro o OCR local (rápido, um só pedido ao modelo); só se não
            // der texto que se leia é que as páginas vão como imagens.
            $ocr = new FineOcr();
            $ocrText = $ocr->searchableText($absolutePath, fn (string $ocrPdf) => $this->pdfToText($ocrPdf), $this->ocrDeadline($started));
            $ocrLayer = $ocrText === null ? null : FineTextLayer::assess($ocrText);
            $pagesTotal = $ocr->pagesTotal();
            if ($ocrLayer === null || ! $ocrLayer['usable']) {
                Log::warning('FINE extraction: OCR gave no usable text — reading the pages as images', [
                    'ocr' => $ocrLayer === null ? 'failed' : $ocrLayer['reason'],
                    'seconds' => round(microtime(true) - $started, 1),
                ]);
                $this->assertTimeForImages($started);

                return $this->extractFromImages($absolutePath);
            }

            $text = $ocrText;
            $layer = $ocrLayer;
            $path = 'ocr';
        }

        if ($path === 'text') {
            return $this->extractText($text, $layer, 'text', null);
        }

        // O OCR pode ter lido mal uma FINE verdadeira: se o modelo não devolveu
        // JSON, ou o texto tem cara de FINE (3+ palavras de FINE) e mesmo assim
        // não deu nenhum número, ainda se tentam as páginas como imagem. Um texto
        // sem palavras de FINE é outro documento: NOT_A_FINE, sem gastar uma
        // segunda leitura (e sem a mensagem de «ilegível», que seria falsa).
        try {
            return $this->extractText($text, $layer, 'ocr', $pagesTotal, $ocr->pagesRead());
        } catch (RuntimeException $e) {
            $retry = $e->getMessage() === self::INVALID_RESPONSE_MESSAGE
                || ($e->getMessage() === self::NOT_A_FINE_MESSAGE && $layer['anchors'] >= self::OCR_ANCHORS_TO_RETRY);
            if (! $retry) {
                throw $e;
            }
            $this->assertTimeForImages($started);
            Log::warning('FINE extraction: OCR text gave no FINE — reading the pages as images');

            return $this->extractFromImages($absolutePath);
        }
    }

    /**
     * Passados FINE_VISION_AFTER_OCR_SECONDS desde o início da extração já não
     * cabe uma leitura por imagem (2–4 min) nos 300 s do pedido web: antes de
     * esperar por ela, a GC fica com a mensagem que diz o que fazer.
     */
    private function assertTimeForImages(float $started): void
    {
        // LF-100612 — a tentativa falhada do Fireworks não conta: a janela é a
        // do tempo de leitura; o prazo total da extração continua a valer.
        $elapsed = microtime(true) - $started - $this->wastedSeconds;
        if ($elapsed > (int) config('services.fine.vision_after_ocr_seconds', 90)) {
            Log::warning('FINE extraction: no time left for the images', ['seconds' => round($elapsed, 1)]);

            throw new RuntimeException(self::UNREADABLE_PDF_MESSAGE);
        }
    }

    /**
     * LF-1524 — até quando pode correr o OCR: FINE_OCR_TOTAL_BUDGET_SECONDS
     * desde o início da extração, e nunca para lá do prazo da extração (o
     * modelo ainda tem de ler o texto a seguir).
     */
    private function ocrDeadline(float $started): float
    {
        $budget = max(1, (int) config('services.fine.ocr_total_budget_seconds', 150));

        return min($started + $budget, $this->deadline);
    }

    /**
     * O caminho do texto (camada de texto do PDF ou OCR).
     *
     * Um texto que cabe num pedido (FINE_CHUNK_MAX_CHARS) vai como sempre: um
     * pedido, o mesmo prompt, o texto tal e qual. LF-1524 — um texto maior lê-se
     * TODO, por partes (FineTextChunker), uma a seguir à outra e ao mesmo ritmo
     * da quota por minuto; as respostas juntam-se em mergeChunks. Antes ia só
     * o princípio (FINE_MAX_CHARS, 200 000 caracteres) e o resto perdia-se sem
     * aviso. Agora o que não se ler (o limite de segurança FINE_MAX_CHARS, o
     * prazo do pedido web) fica em `coverage` e o ecrã de revisão diz-o.
     *
     * @param  int|null  $pagesTotal  páginas do PDF quando o texto (do OCR) não as tem todas
     * @param  int|null  $pagesRead  páginas 1..N que o OCR leu (null = as do texto)
     */
    private function extractText(string $text, array $layer, string $path, ?int $pagesTotal, ?int $pagesRead = null): array
    {
        $pages = FineTextChunker::pages($text);
        $allRead = $pagesRead ?? count($pages);
        $total = max($pagesTotal ?? 0, $allRead);
        $chunkChars = max(1000, (int) config('services.fine.chunk_max_chars', 150000));
        $maxChars = (int) config('services.fine.max_chars', 1500000);
        $length = mb_strlen($text);

        if ($length <= $chunkChars && ($maxChars <= 0 || $length <= $maxChars)) {
            Log::info('FINE extraction: ' . $path . ' path', ['text_chars' => $length] + $layer);

            return $this->extract([
                ['role' => 'system', 'content' => $this->systemPrompt()],
                ['role' => 'user', 'content' => $this->userPrompt($text)],
            ], ['path' => $path, 'text_chars' => strlen($text)], self::coverage($allRead, $total));
        }

        // As páginas só de plano financeiro (quadros de amortização) não vão ao
        // modelo: não têm ofertas e o prompt manda ignorar projeções. Só num texto
        // que não cabe num pedido — uma FINE normal fica exatamente como estava.
        $kept = [];
        $skipped = [];
        $skipTables = (bool) config('services.fine.skip_repayment_tables', true);
        foreach ($pages as $index => $page) {
            if ($skipTables && FineTextChunker::isRepaymentTablePage($page)) {
                $skipped[] = $index + 1;

                continue;
            }
            $kept[$index] = $page;
        }
        if ($kept === []) {
            // Só quadros? Então não se omite nada: na dúvida a página vai.
            $kept = $pages;
            $skipped = [];
        }

        // FINE_MAX_CHARS passa a ser só um limite de segurança do total: o que
        // passar dele não se lê, e diz-se.
        $read = $allRead;
        if ($maxChars > 0) {
            $sum = 0;
            foreach ($kept as $index => $page) {
                $size = mb_strlen($page) + 1;
                if ($sum + $size <= $maxChars) {
                    $sum += $size;

                    continue;
                }
                $read = min($read, $index);
                $kept = array_filter($kept, fn (int $i) => $i < $index, ARRAY_FILTER_USE_KEY);
                if ($sum === 0) {
                    // Nem a primeira página cabe: vai o princípio dela, como antes.
                    $kept[$index] = mb_substr($page, 0, $maxChars);
                }
                Log::warning('FINE extraction: FINE_MAX_CHARS reached — later pages not read', [
                    'max_chars' => $maxChars, 'pages_read' => $read, 'pages_total' => $total,
                ]);
                break;
            }
        }

        $chunks = FineTextChunker::chunks($kept, $chunkChars);
        Log::info('FINE extraction: ' . $path . ' path', [
            'text_chars' => $length,
            'sent_chars' => array_sum(array_map(fn (array $c) => mb_strlen($c['text']), $chunks)),
            'parts' => count($chunks),
            'skipped_table_pages' => count($skipped),
        ] + $layer);

        if (count($chunks) === 1) {
            return $this->extract([
                ['role' => 'system', 'content' => $this->systemPrompt()],
                ['role' => 'user', 'content' => $this->userPrompt($chunks[0]['text'])],
            ], ['path' => $path, 'text_chars' => strlen($chunks[0]['text'])], self::coverage($read, $total, 1, 1, $skipped));
        }

        $documents = [];
        $raws = [];
        $tokens = ['prompt_tokens' => 0, 'completion_tokens' => 0];
        $durations = [];
        $notBefore = 0.0;
        $charsPerToken = max(0.5, (float) config('services.fine.chars_per_token', 3.0));
        $done = 0;
        foreach ($chunks as $n => $chunk) {
            $messages = [
                ['role' => 'system', 'content' => $this->systemPrompt()],
                ['role' => 'user', 'content' => $this->chunkPrompt($chunk, $n, count($chunks), $total, $skipped)],
            ];
            $estimate = (int) ceil(mb_strlen($messages[0]['content'] . $messages[1]['content']) / $charsPerToken)
                + max(0, (int) config('services.fine.max_tokens', 4000));

            if ($n > 0 && ! $this->timeForAnotherPart($durations)) {
                break;
            }
            // A 1.ª parte começa mesmo sem lugar na quota (o 429 trata-se no provider).
            if (! $this->pace($estimate, $this->partSeconds($durations), $notBefore) && $n > 0) {
                break;
            }

            $call = $this->callPart($messages, ['path' => $path, 'part' => $n + 1, 'parts' => count($chunks), 'pages' => $chunk['from'] . '-' . $chunk['to']], $n, $estimate, $notBefore);
            if ($call === null) {
                break;
            }
            // LF-100612 — só a chamada que respondeu (sem uma tentativa falhada do Fireworks).
            $durations[] = $this->lastCallSeconds;

            $prompt = (int) ($call['response']['prompt_tokens'] ?? 0);
            if ($prompt > 0) {
                // A próxima estimativa usa o rácio real deste texto (2,8–4,8 caracteres por token).
                $charsPerToken = max(0.5, mb_strlen($messages[0]['content'] . $messages[1]['content']) / $prompt);
            }
            $tokens['prompt_tokens'] += $prompt;
            $tokens['completion_tokens'] += (int) ($call['response']['completion_tokens'] ?? 0);

            $documents[] = self::withPages(self::unifyScenariosKey($call['fields']), $chunk);
            $raws[] = $call['raw'];
            $done = $n + 1;
        }

        if ($done < count($chunks)) {
            $next = $chunks[$done];
            // A parte seguinte pode ser o resto de uma página enorme já começada.
            $read = min($read, $next['from'] - 1);
            Log::warning('FINE extraction: time budget reached — later pages not read', [
                'parts_read' => $done, 'parts' => count($chunks), 'pages_read' => $read, 'pages_total' => $total,
                'seconds_left' => is_finite($this->deadline) ? round($this->deadline - microtime(true), 1) : null,
            ]);
        }

        $merged = $this->mergeChunks($documents);

        return $this->finish(
            $merged,
            json_encode(['fields' => $merged, 'parts' => $raws], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $tokens,
            ['path' => $path, 'parts' => count($chunks), 'parts_read' => $done, 'text_chars' => $length],
            self::coverage($read, $total, $done, count($chunks), $skipped),
        );
    }

    /** A mensagem de utilizador de uma parte do texto: que páginas são e o que fazer com elas. */
    private function chunkPrompt(array $chunk, int $index, int $count, int $total, array $skipped): string
    {
        $omitted = array_values(array_filter($skipped, fn (int $p) => $p >= $chunk['from'] && $p <= $chunk['to']));

        return 'Este PDF tem ' . $total . ' páginas e é lido por partes, porque não cabe num só pedido. '
            . 'Segue o texto das páginas ' . $chunk['from'] . ' a ' . $chunk['to'] . ' (parte ' . ($index + 1) . ' de ' . $count . ')'
            . ($omitted !== [] ? '; as páginas ' . implode(', ', $omitted) . ' foram omitidas porque só têm o plano financeiro (quadros de amortização)' : '')
            . ".\nEstas páginas podem ter só parte de uma FINE, várias FINEs, ou nenhuma oferta. "
            . 'Extrai apenas o que ESTAS páginas mostram: um campo que aqui não aparece fica a null com confidence 0, '
            . 'e não inventes cenários. As partes juntam-se depois, pelo banco e pela oferta.'
            . "\n\nTexto destas páginas da FINE:\n\n" . $chunk['text'] . self::outorgaNote($chunk['text'])
            . "\n\nDevolve o JSON com os campos extraídos.";
    }

    /**
     * Os cenários de uma parte, cada um com as páginas de onde veio
     * (`_pages`, só para o ecrã de revisão; o mapper não o lê como campo). Um
     * documento sem lista de cenários é, como no mapper, um único cenário.
     */
    private static function withPages(array $document, array $chunk): array
    {
        $scenarios = $document['cenarios'] ?? null;
        if (! is_array($scenarios) || ! array_is_list($scenarios)) {
            $scenarios = [array_diff_key($document, FineFieldMapper::DOCUMENT_FIELDS + ['cenarios' => true])];
            $document = array_intersect_key($document, FineFieldMapper::DOCUMENT_FIELDS);
        }
        $range = $chunk['from'] === $chunk['to'] ? (string) $chunk['from'] : $chunk['from'] . '–' . $chunk['to'];
        $document['cenarios'] = array_values(array_map(
            fn ($scenario) => is_array($scenario) ? $scenario + ['_pages' => [$range]] : $scenario,
            array_filter($scenarios, 'is_array'),
        ));

        return $document;
    }

    /**
     * As respostas das partes num só documento, sempre da mesma maneira:
     *  - bancos: a regra de um PDF = um banco é a mesma de uma resposta só
     *    (bankCheck); uma parte sem mutuante junta-se, mas vai para «Rever»;
     *  - campos do documento: o primeiro valor encontrado, pela ordem das partes;
     *  - cenários: mergeSameOffers.
     */
    private function mergeChunks(array $documents): array
    {
        [$banks, $looseMerge] = self::bankCheck($documents);

        $merged = [];
        $scenarios = [];
        foreach ($documents as $document) {
            $own = $document['cenarios'] ?? [];
            unset($document['cenarios'], $document['scenarios']);

            $unnamed = BankNameMatcher::canonical(self::scalarValue($document['mutuante_nome'] ?? null)) === '';
            if ($looseMerge || ($banks !== [] && $unnamed)) {
                $document = self::capConfidence($document);
                $own = array_map(fn ($scenario) => is_array($scenario) ? self::capConfidence($scenario) : $scenario, $own);
            }
            foreach ($own as $scenario) {
                if (is_array($scenario)) {
                    $scenarios[] = $scenario;
                }
            }
            foreach ($document as $key => $entry) {
                if (! array_key_exists($key, $merged) || self::scalarValue($merged[$key]) === null) {
                    $merged[$key] = $entry;
                }
            }
        }

        $merged['cenarios'] = $this->mergeSameOffers($scenarios);

        return $merged;
    }

    /** Campos numéricos que distinguem duas ofertas (os de KEY_FIELDS e a duração da taxa fixa). */
    private const OFFER_IDENTITY_FIELDS = [
        'montante_credito' => 'money', 'prazo_meses' => 'months', 'tan' => 'percent', 'taxa_fixa_taxa' => 'percent',
        'spread' => 'percent', 'prestacao' => 'money', 'taxa_fixa_meses' => 'months',
    ];

    /**
     * A mesma oferta vista em duas partes (uma FINE partida entre partes, ou a
     * mesma FINE repetida no PDF) fica uma só: o mesmo tipo de cenário e
     * nenhum número que as distinga (montante, prazo, TAN, taxa fixa, spread,
     * prestação, meses de taxa fixa — quando os dois os têm, são iguais). Os
     * valores juntam-se como nas partes da leitura por imagem (keepFound: o
     * primeiro encontrado fica) e as páginas somam-se. Duas ofertas com um
     * número diferente ficam as duas.
     *
     * Primeiro as que têm algum número de oferta, pela ordem; depois os
     * pedaços sem nenhum (só seguro, só despesas…): juntam-se à ÚNICA oferta
     * compatível, ou saem (não são uma oferta). Nada é escolhido ao acaso.
     *
     * Revisão #762 (MED) — «compatível» não chega para juntar: é preciso uma
     * TAXA em comum (TAN, taxa fixa, spread, prestação ou meses de taxa fixa —
     * o montante e o prazo são iguais em todas as ofertas de uma FINE) e uma só
     * oferta que a tenha. Sem isso (duas ofertas candidatas, ou nenhuma taxa
     * que as ligue) o cenário fica à parte e vai para «Rever» (confiança ≤ 0,5):
     * duas ofertas de taxa fixa com o mesmo montante nunca se fundem só porque
     * a uma falta a TAN, e uma prestação solta não vai para a 1.ª de duas.
     */
    private function mergeSameOffers(array $scenarios): array
    {
        $offers = [];
        $fragments = [];
        $ambiguous = 0;
        $continuations = [];
        foreach ($scenarios as $scenario) {
            if (! self::hasOfferNumber($scenario)) {
                $fragments[] = $scenario;

                continue;
            }
            if (self::isUntypedWithoutRate($scenario)) {
                $continuations[] = $scenario;

                continue;
            }
            $candidates = array_keys(array_filter($offers, fn (array $offer) => $this->sameOffer($offer, $scenario)));
            $identified = array_values(array_filter($candidates, fn (int $k) => $this->sharesRate($offers[$k], $scenario)));
            if (count($identified) === 1) {
                $offers[$identified[0]] = self::joinOffer($offers[$identified[0]], $scenario);

                continue;
            }
            if ($candidates !== []) {
                $ambiguous++;
                $scenario = self::capConfidence($scenario);
            }
            $offers[] = $scenario;
        }
        if ($ambiguous > 0) {
            Log::warning('FINE extraction: offers of the same type that could not be told apart kept separate for review', ['offers' => $ambiguous]);
        }

        $dropped = 0;
        foreach ($fragments as $fragment) {
            $matches = array_keys(array_filter($offers, fn (array $offer) => $this->sameOffer($offer, $fragment)));
            if (count($matches) === 1) {
                $offers[$matches[0]] = self::joinOffer($offers[$matches[0]], $fragment);
            } elseif (self::hasAnyValue($fragment)) {
                $dropped++;
            }
        }
        if ($dropped > 0) {
            Log::info('FINE extraction: scenario fragments without an offer number left out', ['fragments' => $dropped]);
        }

        // LF-101074 — as secções 6–8 de uma FINE longa (prestação, seguros) numa
        // parte sem o resto da oferta: o modelo devolve um cenário sem tipo e sem
        // nenhuma taxa (fine-15 sintética, 81 páginas: prazo + prestação +
        // multirriscos). Não é outra oferta: junta-se à ÚNICA oferta lida noutras
        // páginas cujos números não a contradizem, e vai para «Rever» (≤ 0,5).
        // Com duas candidatas, ou nenhuma, fica como antes (à parte). Um cenário
        // com tipo ou com taxa segue a regra da revisão #762.
        foreach ($continuations as $continuation) {
            $matches = array_keys(array_filter($offers, fn (array $offer) => $this->numbersAgree($offer, $continuation)
                && array_intersect($offer['_pages'] ?? [], $continuation['_pages'] ?? []) === []));
            if (count($matches) === 1) {
                $offers[$matches[0]] = self::joinOffer($offers[$matches[0]], self::capConfidence($continuation));
            } else {
                $offers[] = $continuation;
            }
        }

        // Sem nenhuma oferta, o mapper (e o NOT_A_FINE) decidem como numa resposta só.
        return $offers === [] ? array_values(array_filter($fragments, [self::class, 'hasAnyValue'])) : $offers;
    }

    private function sameOffer(array $a, array $b): bool
    {
        $type = static function (array $s): ?string {
            $value = self::scalarValue($s['tipo_cenario'] ?? null);

            return $value === null ? null : mb_strtolower($value);
        };
        if ($type($a) !== $type($b) && $type($a) !== null && $type($b) !== null) {
            return false;
        }
        if (($type($a) === null) !== ($type($b) === null) && self::hasOfferNumber($a) && self::hasOfferNumber($b)) {
            return false;
        }

        return $this->numbersAgree($a, $b);
    }

    /** Nenhum número de oferta (OFFER_IDENTITY_FIELDS) diferente entre os dois. */
    private function numbersAgree(array $a, array $b): bool
    {
        foreach (self::OFFER_IDENTITY_FIELDS as $field => $kind) {
            $va = $this->mapper->normalizeValue(is_array($a[$field] ?? null) ? ($a[$field]['value'] ?? null) : ($a[$field] ?? null), $kind);
            $vb = $this->mapper->normalizeValue(is_array($b[$field] ?? null) ? ($b[$field]['value'] ?? null) : ($b[$field] ?? null), $kind);
            if ($va !== null && $vb !== null && abs((float) $va - (float) $vb) > 0.000001) {
                return false;
            }
        }

        return true;
    }

    /**
     * LF-101074 — sem tipo de cenário e sem nenhuma taxa (TAN, taxa fixa, spread, meses de taxa fixa).
     * «outros» conta como sem tipo: é o tipo de recurso do prompt, e o DeepSeek (DEV, 19/11) põe-no
     * nas secções 6–8 da fine-15 onde o Azure deixava o tipo vazio. Uma oferta «outros» a sério traz taxa.
     */
    private static function isUntypedWithoutRate(array $scenario): bool
    {
        $type = self::scalarValue($scenario['tipo_cenario'] ?? null);
        if ($type !== null && mb_strtolower(trim((string) $type)) !== 'outros') {
            return false;
        }
        foreach (['tan', 'taxa_fixa_taxa', 'spread', 'taxa_fixa_meses'] as $field) {
            if (self::scalarValue($scenario[$field] ?? null) !== null) {
                return false;
            }
        }

        return true;
    }

    /** Campos de taxa que identificam uma oferta dentro de uma FINE. */
    private const OFFER_RATE_FIELDS = ['tan', 'taxa_fixa_taxa', 'spread', 'prestacao', 'taxa_fixa_meses'];

    /** As duas têm pelo menos uma taxa igual (sameOffer já garantiu que nenhuma é diferente). */
    private function sharesRate(array $a, array $b): bool
    {
        foreach (self::OFFER_RATE_FIELDS as $field) {
            $kind = self::OFFER_IDENTITY_FIELDS[$field];
            $va = $this->mapper->normalizeValue(is_array($a[$field] ?? null) ? ($a[$field]['value'] ?? null) : ($a[$field] ?? null), $kind);
            $vb = $this->mapper->normalizeValue(is_array($b[$field] ?? null) ? ($b[$field]['value'] ?? null) : ($b[$field] ?? null), $kind);
            if ($va !== null && $vb !== null && abs((float) $va - (float) $vb) <= 0.000001) {
                return true;
            }
        }

        return false;
    }

    /** $offer completado com $more (o que $offer já tem fica), com as páginas das duas. */
    private static function joinOffer(array $offer, array $more): array
    {
        $pages = array_values(array_unique(array_merge($offer['_pages'] ?? [], $more['_pages'] ?? [])));
        unset($offer['_pages'], $more['_pages']);
        $joined = self::keepFound($offer, $more);
        $joined['_pages'] = $pages;

        return $joined;
    }

    /** Algum número de oferta (KEY_FIELDS) com um algarismo diferente de zero, como hasKeyFineField. */
    private static function hasOfferNumber(array $scenario): bool
    {
        foreach (self::KEY_FIELDS as $field) {
            $raw = is_array($scenario[$field] ?? null) ? ($scenario[$field]['value'] ?? null) : ($scenario[$field] ?? null);
            if (is_scalar($raw) && preg_match('/[1-9]/', (string) $raw)) {
                return true;
            }
        }

        return false;
    }

    private static function hasAnyValue(array $scenario): bool
    {
        foreach (FineFieldMapper::SCENARIO_FIELDS as $field => $_) {
            if ($field !== 'tipo_cenario' && self::scalarValue($scenario[$field] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cabe outra parte no prazo da extração? A estimativa é a parte mais lenta
     * até agora (no mínimo FINE_PART_MIN_SECONDS): uma parte que começasse sem
     * tempo para acabar seria cortada pelo pedido web, e perdia-se tudo.
     */
    private function timeForAnotherPart(array $durations): bool
    {
        return ! is_finite($this->deadline) || microtime(true) + $this->partSeconds($durations) <= $this->deadline;
    }

    /** Quanto se conta que demore a próxima parte: a mais lenta até agora, no mínimo FINE_PART_MIN_SECONDS. */
    private function partSeconds(array $durations): float
    {
        return max((float) config('services.fine.part_min_seconds', 30), $durations === [] ? 0.0 : max($durations));
    }

    /** Chave de cache da janela de tokens partilhada por todas as análises (revisão #762). */
    private const QUOTA_WINDOW_KEY = 'fine:tokens-per-minute-window';

    /**
     * LF-1524 — o ritmo das partes. Com FINE_TOKENS_PER_MINUTE (a fatia da
     * quota por minuto do deployment que as FINEs podem usar; 0 = desligado),
     * antes de cada parte espera-se até os tokens reservados no último minuto
     * mais os desta parte caberem nela, em vez de bater num 429.
     *
     * Revisão #762 (MED) — a janela é PARTILHADA entre pedidos (cache, com um
     * lock): duas FINEs ao mesmo tempo dividem a mesma fatia, em vez de cada
     * uma contar a quota toda. Em prod o `thecalendar-openai` é partilhado com o
     * TheCalendar, por isso a omissão (100 000) fica abaixo dos 150 000.
     * A reserva faz-se ANTES do pedido, com a estimativa (prompt + resposta máxima).
     * O 429 continua tratado no provider (Retry-After / x-ratelimit-reset-*).
     *
     * false = a espera e a parte a seguir ($partSeconds) já não cabiam no prazo
     * da extração (live run de 26/10: sem contar a parte, a 3.ª começou aos
     * 233 s e acabou aos 255 s, depois dos 240).
     *
     * @param  float  $notBefore  relógio virtual (com um sleeper de teste o microtime não anda)
     */
    private function pace(int $estimate, float $partSeconds, float &$notBefore): bool
    {
        $tpm = (int) config('services.fine.tokens_per_minute', 0);
        // LF-100612 — a fatia é da quota do deployment do AZURE: com o
        // Fireworks a ler só acrescentava esperas (fine-benchmark de 04/11).
        // LF-101134 (a1 t40) — o mesmo para qualquer provider aberto (Mistral
        // como recurso do Azure): só as leituras do Azure entram na janela.
        if ($tpm <= 0 || $this->reader->name() !== 'azure') {
            return true;
        }

        while (true) {
            try {
                $step = Cache::lock(self::QUOTA_WINDOW_KEY . ':lock', 10)->block(5, function () use ($tpm, $estimate, $notBefore) {
                    $now = max(microtime(true), $notBefore);
                    $window = array_values(array_filter((array) Cache::get(self::QUOTA_WINDOW_KEY, []), fn ($entry) => is_array($entry) && $entry[0] > $now - 60));
                    $used = array_sum(array_column($window, 1));
                    if ($window === [] || $used + $estimate <= $tpm) {
                        $window[] = [$now, $estimate];
                        Cache::put(self::QUOTA_WINDOW_KEY, $window, 120);

                        return ['go' => true];
                    }

                    return ['go' => false, 'now' => $now, 'wait' => $window[0][0] + 60 - $now + 1, 'used' => $used];
                });
            } catch (\Throwable $e) {
                // Sem cache/lock, não se trava a análise: fica o 429 do provider.
                Log::warning('FINE extraction: the shared quota window is unavailable — not pacing', ['error' => $e::class]);

                return true;
            }
            if ($step['go']) {
                return true;
            }

            $wait = $step['wait'];
            if (max(microtime(true), $notBefore) + $wait + $partSeconds > $this->deadline) {
                return false;
            }
            Log::info('FINE extraction: waiting for the per-minute quota before the next part', [
                'wait_s' => round($wait, 1), 'reserved_tokens' => $step['used'], 'next_tokens' => $estimate, 'tokens_per_minute' => $tpm,
            ]);
            ($this->sleeper)($wait);
            $notBefore = $step['now'] + $wait;
        }
    }

    /**
     * O que se leu do PDF. pages_read = as páginas 1..N lidas (ou julgadas só
     * plano financeiro); o ecrã de revisão avisa quando é menos do que pages_total.
     *
     * @return array{pages_read: int, pages_total: int, parts_read: int, parts: int, skipped_table_pages: list<int>}
     */
    private static function coverage(int $read, int $total, int $partsRead = 1, int $parts = 1, array $skipped = []): array
    {
        $total = max(1, $total);

        return [
            'pages_read' => max(0, min($read, $total)),
            'pages_total' => $total,
            'parts_read' => $partsRead,
            'parts' => $parts,
            'skipped_table_pages' => array_values(array_filter($skipped, fn (int $p) => $p <= $read)),
        ];
    }

    /**
     * LF-100447 — o caminho por imagem: as páginas em JPEG, como partes de
     * imagem da mesma mensagem, ao mesmo deployment. Uma falha que seja da
     * leitura (as páginas não se converteram, o modelo não devolveu JSON ou não
     * encontrou nenhum número de FINE) dá a mensagem que diz à GC o que fazer;
     * 429, ligação, resposta cortada e bancos diferentes ficam com a sua.
     */
    private function extractFromImages(string $absolutePath): array
    {
        $images = $this->pdfToImages($absolutePath);
        $parts = $this->visionParts(count($images));
        // LF-1524 — páginas do PDF, para dizer quantas ficaram por ler. Só o
        // limite FINE_VISION_MAX_PAGES deixa páginas por converter; abaixo dele o
        // pdftoppm deu-as todas e não é preciso perguntar ao pdfinfo.
        $total = count($images) >= max(1, (int) config('services.fine.vision_max_pages', 200))
            ? max(count($images), FineOcr::pdfPages($absolutePath))
            : count($images);

        try {
            if (count($parts) === 1) {
                return $this->extract([
                    ['role' => 'system', 'content' => $this->systemPrompt()],
                    ['role' => 'user', 'content' => $this->imageContent($images, 0, count($images))],
                ], ['path' => 'vision', 'pages' => count($images), 'parts' => 1, 'image_bytes' => array_sum(array_map('strlen', $images))],
                    self::coverage(count($images), $total));
            }

            return $this->extractInParts($images, $parts, $total);
        } catch (MidaProviderException $e) {
            // Cada página conta ~1250 tokens na quota por minuto do deployment:
            // uma FINE longa pode não caber nela de todo, e «tenta dentro de um
            // minuto» sozinho mandava a GC repetir sem fim.
            if ($e->status === 429) {
                Log::warning('FINE vision: rate limited', ['pages' => count($images), 'parts' => count($parts)]);
                throw new MidaProviderException(self::VISION_RATE_LIMITED_MESSAGE, 429);
            }

            throw $e;
        } catch (RuntimeException $e) {
            if (in_array($e->getMessage(), [self::NOT_A_FINE_MESSAGE, self::INVALID_RESPONSE_MESSAGE], true)) {
                throw new RuntimeException(self::UNREADABLE_PDF_MESSAGE, 0, $e);
            }

            throw $e;
        }
    }

    /** A mensagem de utilizador com as páginas [$from, $to) como imagens. */
    private function imageContent(array $images, int $from, int $to, ?array $previous = null): array
    {
        $count = $to - $from;
        $intro = 'O texto deste PDF não se consegue extrair (fontes sem mapa de caracteres ou páginas digitalizadas). ';
        if ($previous === null && $from === 0) {
            $intro .= 'Seguem as ' . $count . ' páginas da FINE como imagens, pela ordem do documento. '
                . 'Lê-as e devolve o JSON com os campos extraídos.';
        } else {
            $intro .= 'A FINE é lida por partes, porque as páginas todas não cabem num só pedido. '
                . 'Seguem as páginas ' . ($from + 1) . ' a ' . $to . ' como imagens'
                . ($from > 0 ? ' (a primeira repete a última da parte anterior, para não cortar uma tabela)' : '') . '.';
            if ($previous !== null) {
                $intro .= "\n\nJá foi extraído das páginas anteriores (JSON):\n"
                    . json_encode(['fields' => $previous], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    . "\n\nDevolve o JSON COMPLETO atualizado. Mantém tal e qual todos os valores já extraídos: "
                    . 'NUNCA substituas nem apagues um valor já encontrado. Preenche apenas os campos que estão a null ou em falta, '
                    . 'e acrescenta (depois dos existentes, sem reordenar) os cenários que estas páginas descrevam e ainda não estejam no JSON. '
                    . 'Um campo que estas páginas não mostram fica como está (ou null); não inventes.';
            }
        }

        $content = [['type' => 'text', 'text' => $intro]];
        for ($i = $from; $i < $to; $i++) {
            $content[] = [
                'type' => 'image_url',
                'image_url' => ['url' => 'data:image/jpeg;base64,' . base64_encode($images[$i]), 'detail' => 'high'],
            ];
        }

        return $content;
    }

    /**
     * Estima os tokens de entrada (páginas + prompt + resposta máxima, que a
     * quota por minuto do Azure reserva à cabeça) e devolve as partes em que
     * a FINE se lê: UMA se cabe em FINE_VISION_MAX_INPUT_TOKENS, senão
     * intervalos [de, até) de páginas que se sobrepõem numa página.
     *
     * Nenhuma parte leva mais do que FINE_VISION_MAX_PAGES_PER_PART páginas,
     * mesmo que no orçamento coubessem mais: em dev a 01/10 (novobanco, 27
     * pp.), 20 imagens num só pedido voltaram vazias e 3 páginas leram-se bem.
     *
     * @return list<array{0:int,1:int}>
     */
    private function visionParts(int $pages): array
    {
        $perPage = max(1, (int) config('services.fine.vision_tokens_per_page', 1250));
        $budget = max(1, (int) config('services.fine.vision_max_input_tokens', 36000));
        $maxTokens = max(0, (int) config('services.fine.max_tokens', 4000));
        $fixed = (int) ceil(strlen($this->systemPrompt()) / 3) + 400 + $maxTokens;
        // Mínimo 2, pela sobreposição de uma página (com 1 a janela nunca avançava).
        $perPart = max(2, (int) config('services.fine.vision_max_pages_per_part', 6));

        if ($pages <= $perPart && $pages * $perPage + $fixed <= $budget) {
            return [[0, $pages]];
        }

        // Da segunda parte em diante vai também o JSON já extraído (no máximo
        // uma resposta, ou seja, $maxTokens). Pelo menos 2 páginas por parte,
        // senão a sobreposição de uma página nunca avançava.
        $capacity = min($perPart, max(2, intdiv($budget - $fixed - $maxTokens, $perPage)));

        $parts = [];
        for ($start = 0; ; $start = $end - 1) {
            $end = min($pages, $start + $capacity);
            $parts[] = [$start, $end];
            if ($end >= $pages) {
                return $parts;
            }
        }
    }

    /**
     * LF-100447 — a FINE em partes: cada uma recebe o JSON da anterior e só
     * o completa. Em série (a quota por minuto do Azure repõe-se; o 429 já
     * espera no provider). Qualquer parte que falhe falha a extração toda:
     * nunca uma FINE meio preenchida.
     */
    private function extractInParts(array $images, array $parts, int $total): array
    {
        $previous = null;
        $last = null;
        $tokens = ['prompt_tokens' => 0, 'completion_tokens' => 0];
        // LF-1524 — as partes leem-se todas enquanto houver tempo no pedido web:
        // uma parte que não cabe já não começa, e a revisão diz até que página se leu.
        $durations = [];
        $notBefore = 0.0;
        $read = 0;
        $done = 0;
        $perPage = max(1, (int) config('services.fine.vision_tokens_per_page', 1250));
        $fixed = (int) ceil(strlen($this->systemPrompt()) / 3) + 400 + 2 * max(0, (int) config('services.fine.max_tokens', 4000));

        foreach ($parts as $index => [$from, $to]) {
            $estimate = ($to - $from) * $perPage + $fixed;
            $call = null;
            if ($index === 0 || ($this->timeForAnotherPart($durations) && $this->pace($estimate, $this->partSeconds($durations), $notBefore))) {
                if ($index === 0) {
                    $this->pace($estimate, 0.0, $notBefore);
                }
                $call = $this->callPart([
                    ['role' => 'system', 'content' => $this->systemPrompt()],
                    ['role' => 'user', 'content' => $this->imageContent($images, $from, $to, $previous)],
                ], ['path' => 'vision', 'part' => $index + 1, 'parts' => count($parts), 'pages' => $to - $from], $index, $estimate, $notBefore);
            }
            if ($call === null) {
                Log::warning('FINE vision: time budget reached — later pages not read', [
                    'parts_read' => $done, 'parts' => count($parts), 'pages_read' => $read, 'pages_total' => $total,
                ]);
                break;
            }
            $last = $call;
            $durations[] = $this->lastCallSeconds;
            $read = $to;
            $done = $index + 1;

            $fields = self::unifyScenariosKey($last['fields']);
            if ($previous !== null) {
                // Rede de segurança do «nunca substituas»: o prompt pede-o, isto garante-o.
                $fields = self::keepFound($previous, $fields);
            }
            $previous = $fields;
            $tokens['prompt_tokens'] += (int) ($last['response']['prompt_tokens'] ?? 0);
            $tokens['completion_tokens'] += (int) ($last['response']['completion_tokens'] ?? 0);
        }

        return $this->finish($previous, json_encode(['fields' => $previous], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $tokens, [
            'path' => 'vision', 'pages' => count($images), 'parts' => count($parts), 'parts_read' => $done,
            'image_bytes' => array_sum(array_map('strlen', $images)),
        ], self::coverage($read, $total, $done, count($parts)));
    }

    /** O mapper aceita `scenarios` como `cenarios`; entre partes tem de ser uma só chave. */
    private static function unifyScenariosKey(array $fields): array
    {
        if (isset($fields['scenarios']) && is_array($fields['scenarios'])) {
            $existing = isset($fields['cenarios']) && is_array($fields['cenarios']) ? $fields['cenarios'] : [];
            $fields['cenarios'] = array_merge(array_values($existing), array_values($fields['scenarios']));
            unset($fields['scenarios']);
        }

        return $fields;
    }

    /**
     * $next com tudo o que $previous já tinha (valor não vazio) reposto: um
     * campo `{value, confidence}` já encontrado nunca muda; objetos juntam-se
     * chave a chave; nas listas (cenários) cada elemento anterior casa com o
     * de $next do mesmo `tipo_cenario` (ou, se nenhum tem tipo, da mesma
     * posição) — nunca só pela posição, que misturava as taxas de ofertas
     * diferentes quando o modelo reordenava —, e o que a parte acrescentou
     * vem depois. Um cenário que a parte não repete fica como estava.
     */
    private static function keepFound(mixed $previous, mixed $next): mixed
    {
        if (! is_array($previous)) {
            return $previous === null || $previous === '' ? $next : $previous;
        }
        if (array_key_exists('value', $previous)) {
            $found = $previous['value'] !== null && $previous['value'] !== '';

            return $found ? $previous : (is_array($next) ? $next : $previous);
        }
        if (! is_array($next)) {
            return $previous;
        }

        if (array_is_list($previous)) {
            $next = array_is_list($next) ? $next : [];
            $type = static fn (mixed $item): ?string => is_array($item) && is_scalar($item['tipo_cenario']['value'] ?? null)
                ? (string) $item['tipo_cenario']['value'] : null;

            $used = [];
            $merged = [];
            foreach ($previous as $i => $item) {
                $match = null;
                foreach ($next as $j => $candidate) {
                    if (isset($used[$j])) {
                        continue;
                    }
                    $sameType = $type($item) !== null && $type($item) === $type($candidate);
                    $samePosition = $type($item) === null && $type($candidate) === null && $i === $j;
                    if ($sameType || $samePosition) {
                        $match = $j;
                        break;
                    }
                }
                if ($match === null) {
                    $merged[] = $item;

                    continue;
                }
                $used[$match] = true;
                $merged[] = self::keepFound($item, $next[$match]);
            }
            foreach ($next as $j => $candidate) {
                if (! isset($used[$j])) {
                    $merged[] = $candidate;
                }
            }

            return $merged;
        }

        foreach ($previous as $key => $value) {
            $next[$key] = self::keepFound($value, $next[$key] ?? null);
        }

        return $next;
    }

    /**
     * Uma chamada ao modelo e tudo o que vem depois, igual para o texto e para
     * as imagens. $context vai para o log (contagens, nunca conteúdo).
     */
    private function extract(array $messages, array $context, ?array $coverage = null): array
    {
        $call = $this->callModel($messages, $context);

        return $this->finish($call['fields'], $call['raw'], [
            'prompt_tokens' => $call['response']['prompt_tokens'] ?? null,
            'completion_tokens' => $call['response']['completion_tokens'] ?? null,
        ], $context, $coverage);
    }

    /**
     * Revisão #762 — uma parte de uma leitura por partes. Na 1.ª parte qualquer
     * falha é a da extração, como sempre. Numa parte seguinte, o prazo esgotado
     * (408 do provider: o pedido não cabia, foi cortado pelo prazo, ou o 429
     * pedia uma espera que já não cabia) acaba a leitura AQUI: fica o que se
     * leu, e o resultado diz até que página (null). Qualquer outra falha —
     * incluindo um 429 com tempo, já esperado no provider — falha tudo, como antes.
     */
    private function callPart(array $messages, array $context, int $index, ?int $estimate = null, ?float &$notBefore = null): ?array
    {
        try {
            return $this->callModel($messages, $context, $estimate, $notBefore);
        } catch (MidaProviderException $e) {
            if ($index === 0 || $e->status !== 408) {
                throw $e;
            }
            Log::warning('FINE extraction: a later part stopped by the deadline or the quota — later pages not read', $context + ['status' => $e->status]);

            return null;
        }
    }

    /**
     * Uma chamada ao modelo: a resposta, cortada ou não, e o JSON descodificado.
     *
     * @param  int|null  $estimate  tokens da parte, quando quem chama a mede na
     *   quota por minuto (leitura por partes): o recurso (Azure) reserva-os antes
     *   de ler — com o Fireworks a ler, pace() não reservou nada.
     * @return array{fields: array, raw: string, response: array}
     */
    private function callModel(array $messages, array $context, ?int $estimate = null, ?float &$notBefore = null): array
    {
        $this->called = true;
        $startedAt = microtime(true);
        try {
            $call = $this->callModelOn($this->reader, $messages, $context);
            $this->lastCallSeconds = microtime(true) - $startedAt;

            return $call;
        } catch (\Throwable $e) {
            // LF-100612 (decisão André, 04/11) — o primeiro falhou (resposta
            // cortada, erro HTTP ou de ligação, 429, tempo esgotado, JSON
            // inválido, sem chave): a MESMA leitura repete-se no recurso, que
            // fica até ao fim desta extração. Nada aqui depende do conteúdo da
            // FINE («não é uma FINE», bancos diferentes): isso decide-se depois.
            // O prazo da extração esgotado (408) vale para os dois: o recurso
            // também não teria tempo, e uma parte seguinte acaba aqui (callPart).
            if ($this->fallbackProvider === null || $this->fellBack || self::isDeadline($e)) {
                throw $e;
            }
            Log::warning('FINE extraction: provider failed — reading again with the fallback', $context + [
                'from_provider' => $this->reader->name(),
                'to_provider' => $this->fallbackProvider->name(),
                'error' => $e::class,
                'status' => $e instanceof MidaProviderException ? $e->status : null,
                'truncated' => $e->getMessage() === self::TRUNCATED_MESSAGE,
                'invalid_json' => $e->getMessage() === self::INVALID_RESPONSE_MESSAGE,
            ]);
            $this->wastedSeconds += microtime(true) - $startedAt;
            $this->reader = $this->fallbackProvider;
            $this->fellBack = true;

            // Revisão #879 — o deployment do Azure é partilhado: esta parte entra
            // na janela de FINE_TOKENS_PER_MINUTE como qualquer outra parte do Azure.
            // LF-101134: pace() só reserva quando o recurso é o Azure.
            if ($estimate !== null) {
                $clock = $notBefore ?? 0.0;
                $this->pace($estimate, 0.0, $clock);
                $notBefore = $clock;
            }
            $startedAt = microtime(true);
            $call = $this->callModelOn($this->reader, $messages, $context);
            $this->lastCallSeconds = microtime(true) - $startedAt;

            return $call;
        }
    }

    private static function isDeadline(\Throwable $e): bool
    {
        return $e instanceof MidaProviderException && $e->status === 408
            && $e->getMessage() === \App\Services\Mida\AzureOpenAIProvider::DEADLINE_MESSAGE;
    }

    /** @return array{fields: array, raw: string, response: array} */
    private function callModelOn(MidaProvider $provider, array $messages, array $context): array
    {
        $response = $provider->chat($messages);

        $raw = (string) ($response['content'] ?? '');

        // LF-1165 — o modelo parou por ter esgotado o limite de resposta: o
        // JSON chega sem o fim e o erro genérico «não devolveu um resultado
        // válido» escondia a causa (Liliana, prod, 09/09, três tentativas).
        if (($response['finish_reason'] ?? 'stop') === 'length') {
            Log::error('FINE extraction truncated by the model output limit', [
                'completion_tokens' => $response['completion_tokens'] ?? null,
                'raw_chars' => strlen($raw),
                'provider' => $provider->name(),
            ] + $context);
            throw new RuntimeException(self::TRUNCATED_MESSAGE);
        }

        return ['fields' => $this->decodeStrictJson($raw), 'raw' => $raw, 'response' => $response];
    }

    /** Tudo o que vem depois do modelo: normalizar, exigir uma FINE, registar. */
    private function finish(array $fields, string $raw, array $tokens, array $context, ?array $coverage = null): array
    {
        // LF-1524 — o que se leu do PDF vai sempre no resultado (e no log).
        $coverage ??= self::coverage(1, 1);
        $normalized = $this->mapper->normalize($fields, $this->process);

        // LF-100211 (S1): um PDF que não é uma FINE (processo 215, stress test
        // de 10/09) voltava como SUCESSO com todos os campos vazios, e o diálogo
        // oferecia «Aplicar e submeter FINE» sobre nada.
        if (! self::hasKeyFineField($normalized)) {
            Log::warning('FINE extraction: no key FINE field found — not a FINE?', $context);
            throw new RuntimeException(self::NOT_A_FINE_MESSAGE);
        }

        Log::info('FINE extraction completed', $context + $tokens + [
            'pages_read' => $coverage['pages_read'], 'pages_total' => $coverage['pages_total'],
            'provider' => $this->providerUsed(),
        ]);

        $normalized['raw_response'] = $raw;
        // De onde veio o texto que o modelo leu: text (camada de texto do PDF),
        // ocr (reconhecimento de texto local) ou vision (páginas como imagem).
        // Só para o ecrã de revisão avisar a GC; não entra no prompt nem no mapper.
        $normalized['source'] = $context['path'] ?? 'text';
        // LF-1524 — páginas lidas / total: «Só foram lidas as páginas 1–N de M».
        $normalized['coverage'] = $coverage;

        return $normalized;
    }

    /**
     * Some scenario (or the flat view) has at least one KEY_FIELDS value as
     * the MODEL returned it (raw, non-empty).
     *
     * Revisão L-15: decidia sobre os valores já normalizados, por isso uma FINE
     * verdadeira cujos números o mapper estrito recusa («200,000», «30 anos
     * (300 meses)») era dada como «não parece uma FINE». O que conta é o modelo
     * ter encontrado os campos; os que não se leem ficam vazios para a GC.
     */
    private static function hasKeyFineField(array $normalized): bool
    {
        $views = array_merge([$normalized['extracted'] ?? []], array_column($normalized['scenarios'] ?? [], 'extracted'));
        foreach ($views as $extracted) {
            foreach (self::KEY_FIELDS as $field) {
                $raw = $extracted[$field]['raw'] ?? null;
                // Revisão P-5: «n/d», «-», «não aplicável» ou 0 nos campos-chave
                // não são números de uma FINE — só conta um valor com um
                // algarismo diferente de zero.
                if ($raw !== null && preg_match('/[1-9]/', (string) $raw)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Run pdftotext -layout on the PDF and return the plain text. */
    private function pdfToText(string $absolutePath): string
    {
        $bin = (string) config('services.fine.pdftotext_bin', 'pdftotext') ?: 'pdftotext';

        $process = new Process([$bin, '-layout', '-enc', 'UTF-8', $absolutePath, '-']);
        $process->setTimeout(60);

        try {
            $process->mustRun();
        } catch (ProcessFailedException $e) {
            // Só o código de saída: a mensagem da exceção traz o stdout (o texto da FINE).
            Log::error('FINE pdftotext failed', ['exit_code' => $process->getExitCode()]);
            throw new RuntimeException('Falha ao converter o PDF da FINE em texto. Verifique que o Poppler está instalado no servidor (apt install poppler-utils).');
        }

        return $process->getOutput();
    }

    /**
     * LF-100447 — as páginas do PDF em JPEG (pdftoppm, do poppler-utils, como o
     * pdftotext), no máximo FINE_VISION_MAX_PAGES. `-scale-to` fixa o lado
     * maior em píxeis, seja qual for o tamanho da página: o gpt-4o reduz uma
     * imagem «high» até o lado menor ter 768 px, por isso uma A4 a 1024 px
     * (724 × 1024, 4 blocos de 512 ≈ 765 tokens) já é quase a resolução que o
     * modelo usa — mais píxeis só gastam quota por minuto.
     *
     * @return list<string> o conteúdo de cada JPEG, pela ordem das páginas
     */
    private function pdfToImages(string $absolutePath): array
    {
        $bin = (string) config('services.fine.pdftoppm_bin', 'pdftoppm') ?: 'pdftoppm';
        $maxPages = max(1, (int) config('services.fine.vision_max_pages', 30));
        $scaleTo = max(256, (int) config('services.fine.vision_scale_to', 1024));

        // #691 F5: the shared OCR temp dir, which the hourly sweep can reach.
        // No usable shared temp dir: the page images are not written anywhere.
        try {
            $base = FineOcr::tmpDir();
        } catch (RuntimeException) {
            throw new RuntimeException(self::UNREADABLE_PDF_MESSAGE);
        }
        $dir = $base . '/fine_vision_' . bin2hex(random_bytes(8));
        if (! @mkdir($dir, 0700)) {
            throw new RuntimeException(self::UNREADABLE_PDF_MESSAGE);
        }

        try {
            $process = new Process([
                $bin, '-jpeg', '-jpegopt', 'quality=80', '-scale-to', (string) $scaleTo,
                '-f', '1', '-l', (string) $maxPages, $absolutePath, $dir . '/p',
            ]);
            $process->setTimeout(120);

            try {
                $process->mustRun();
            } catch (ProcessFailedException $e) {
                Log::error('FINE pdftoppm failed', ['exit_code' => $process->getExitCode()]);
                throw new RuntimeException(self::UNREADABLE_PDF_MESSAGE);
            }

            $files = glob($dir . '/p-*.jpg') ?: [];
            sort($files, SORT_NATURAL);
            $images = array_map(fn (string $file) => (string) file_get_contents($file), $files);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }

        if ($images === []) {
            Log::error('FINE pdftoppm produced no pages');
            throw new RuntimeException(self::UNREADABLE_PDF_MESSAGE);
        }
        if (count($images) >= $maxPages) {
            Log::warning('FINE vision: page cap reached — later pages not sent', ['max_pages' => $maxPages]);
        }

        return $images;
    }

    /**
     * Parse the model output as JSON, tolerating a ```json fence or leading prose.
     * Returns the "fields" object (or the top-level object if not wrapped).
     *
     * LF-100211 (M1 + O1) — além do objeto único:
     *  - VÁRIAS FINEs: `{…},{…}` (duas FINEs no mesmo PDF, stress test 10/09),
     *    uma lista `[{…},{…}]` ou `{"fines": […]}`. Do mesmo banco juntam-se os
     *    cenários; de bancos diferentes é um erro que diz o que fazer. O antigo
     *    recurso `/\{.*\}/s` era guloso e apanhava os dois objetos de uma vez.
     *  - JSON quase-válido (reparado, nunca avaliado como código): contas com
     *    números literais (`354.14 / 12`, `30 * 12`, parênteses), decimal PT sem
     *    aspas (`2,955`), `€` sem aspas, NaN, vírgula final, comentários `//`.
     */
    private function decodeStrictJson(string $raw): array
    {
        $json = trim($raw);

        // Strip a markdown code fence if present.
        if (str_starts_with($json, '```')) {
            $json = preg_replace('/^```[a-zA-Z]*\s*/', '', $json);
            $json = preg_replace('/\s*```$/', '', $json);
        }

        $decoded = json_decode(trim($json), true);
        if (is_array($decoded)) {
            return $this->mergeDocuments(self::documentsFrom($decoded));
        }

        $documents = [];
        foreach (self::topLevelJsonValues($json) as $chunk) {
            $value = json_decode($chunk, true);
            if (! is_array($value)) {
                $repaired = self::repairJson($chunk);
                $value = $repaired !== $chunk ? json_decode($repaired, true) : null;
                if (is_array($value)) {
                    // 10/09 (prod, processo 185): a soma `3542.02 + 1600 + 1080`
                    // no value foi a primeira destas reparações.
                    Log::warning('FINE extraction: malformed JSON repaired', ['chars' => strlen($raw)]);
                }
            }
            if (! is_array($value)) {
                $documents = [];
                break;
            }
            array_push($documents, ...self::documentsFrom($value));
        }

        if ($documents === []) {
            // Só contagens: a resposta do modelo tem dados do cliente (RGPD).
            Log::error('FINE extraction returned non-JSON', [
                'chars' => strlen($raw),
                'json_error' => json_last_error_msg(),
            ]);
            throw new RuntimeException(self::INVALID_RESPONSE_MESSAGE);
        }

        if (count($documents) > 1) {
            Log::warning('FINE extraction: several FINE documents in one response', ['documents' => count($documents)]);
        }

        return $this->mergeDocuments($documents);
    }

    /**
     * Os documentos FINE de um valor JSON de topo: uma lista, `{"fines": […]}`
     * ou um objeto único; cada um desembrulhado do seu `fields`.
     *
     * @return list<array>
     */
    private static function documentsFrom(array $value): array
    {
        $items = match (true) {
            array_is_list($value) => $value,
            isset($value['fines']) && is_array($value['fines']) && array_is_list($value['fines']) => $value['fines'],
            default => [$value],
        };

        $documents = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $documents[] = isset($item['fields']) && is_array($item['fields']) ? $item['fields'] : $item;
        }

        return $documents;
    }

    /**
     * Vários documentos → um só. Bancos diferentes (canonicamente, pelo
     * mutuante) → erro claro; o mesmo banco (ou mutuante ilegível) → os
     * cenários de todos, campos do documento do primeiro que os tiver.
     */
    private function mergeDocuments(array $documents): array
    {
        if (count($documents) <= 1) {
            return $documents[0] ?? [];
        }

        [$banks, $looseMerge] = self::bankCheck($documents);

        $merged = [];
        $scenarios = [];
        foreach ($documents as $document) {
            $own = $document['cenarios'] ?? $document['scenarios'] ?? null;
            unset($document['cenarios'], $document['scenarios']);

            // Revisão L-5: um documento sem mutuante juntava-se em silêncio ao
            // banco com nome — pode ser de outro banco. Junta-se, mas os seus
            // campos vão para «Rever».
            // Revisão P-4: um mutuante que se normaliza para nada («Banco»,
            // «Portugal») também é um documento sem nome.
            $unnamed = BankNameMatcher::canonical(self::scalarValue($document['mutuante_nome'] ?? null)) === '';
            if ($looseMerge || ($banks !== [] && $unnamed)) {
                Log::warning($looseMerge
                    ? 'FINE extraction: FINE documents merged by a partial or ambiguous bank name'
                    : 'FINE extraction: a FINE document without mutuante merged with a named one');
                $document = self::capConfidence($document);
                if (is_array($own)) {
                    $own = array_map(fn ($scenario) => is_array($scenario) ? self::capConfidence($scenario) : $scenario, $own);
                }
            }

            if (is_array($own) && $own !== []) {
                foreach ($own as $scenario) {
                    $scenarios[] = $scenario;
                }
            } else {
                // Documento plano = um único cenário.
                $scenarios[] = array_diff_key($document, FineFieldMapper::DOCUMENT_FIELDS);
            }

            foreach ($document as $key => $entry) {
                if (! array_key_exists($key, $merged) || self::scalarValue($merged[$key]) === null) {
                    $merged[$key] = $entry;
                }
            }
        }

        $merged['cenarios'] = $scenarios;

        return $merged;
    }

    /**
     * A regra de um PDF = um banco, para os documentos de uma resposta e (LF-1524)
     * para as respostas das partes de um PDF longo: bancos diferentes →
     * MULTIPLE_BANKS_MESSAGE. Devolve os bancos com nome e se algum foi juntado
     * por um nome parcial ou ambíguo (aí tudo vai para «Rever»).
     *
     * @return array{0: list<array{0: string, 1: string}>, 1: bool}
     */
    private static function bankCheck(array $documents): array
    {
        // Revisão L-4: o mesmo banco escrito de duas maneiras que não estão na
        // tabela de aliases («Banco Exemplo» / «Banco Exemplo Atlântico, S.A.»)
        // dava «mais do que um banco». Ver sameBank().
        $banks = [];
        // Revisão P-3: um banco juntado por um nome contido no outro («Banco
        // Atlântico» / «Banco Exemplo Atlântico»), ou por um nome ambíguo
        // («Caixa»), pode ser outro banco — junta-se, mas vai tudo para «Rever».
        // Só o mesmo código (o nome exato ou um alias) mantém a confiança.
        $looseMerge = false;
        foreach ($documents as $document) {
            $name = self::scalarValue($document['mutuante_nome'] ?? null);
            $code = BankNameMatcher::canonical($name);
            if ($code === '') {
                continue;
            }
            $normalized = BankNameMatcher::normalize($name);
            foreach ($banks as [$otherCode, $otherNormalized]) {
                if (self::sameBank($code, $normalized, $otherCode, $otherNormalized)) {
                    if ($code !== $otherCode || array_intersect([$normalized, $otherNormalized], self::AMBIGUOUS_BANK_NAMES) !== []) {
                        $looseMerge = true;
                    }
                    continue 2;
                }
            }
            $banks[] = [$code, $normalized];
        }
        if (count($banks) > 1) {
            Log::warning('FINE extraction: FINEs from more than one bank in one PDF', ['banks' => count($banks)]);
            throw new RuntimeException(self::MULTIPLE_BANKS_MESSAGE);
        }

        return [$banks, $looseMerge];
    }

    /**
     * Dois mutuantes são o mesmo banco quando têm o mesmo código canónico, ou —
     * se pelo menos um NÃO é um banco da tabela de aliases — quando um nome
     * normalizado está contido, palavra a palavra, no outro. Dois bancos
     * conhecidos com códigos diferentes são sempre bancos diferentes.
     */
    private static function sameBank(string $codeA, string $nameA, string $codeB, string $nameB): bool
    {
        if ($codeA === $codeB) {
            return true;
        }

        $known = array_values(BankNameMatcher::lookup());
        if (in_array($codeA, $known, true) && in_array($codeB, $known, true)) {
            return false;
        }

        [$short, $long] = strlen($nameA) <= strlen($nameB) ? [$nameA, $nameB] : [$nameB, $nameA];

        return $short !== '' && str_contains(' ' . $long . ' ', ' ' . $short . ' ');
    }

    /** Confiança ≤ $cap em cada campo `{value, confidence}` de um objeto. */
    private static function capConfidence(array $fields, float $cap = 0.5): array
    {
        foreach ($fields as $key => $entry) {
            if (is_array($entry) && (array_key_exists('value', $entry) || array_key_exists('confidence', $entry))) {
                $fields[$key]['confidence'] = min((float) ($entry['confidence'] ?? $cap), $cap);
            }
        }

        return $fields;
    }

    /** O valor de um campo `{value, confidence}` ou escalar; vazio → null. */
    private static function scalarValue($entry): ?string
    {
        $value = is_array($entry) ? ($entry['value'] ?? null) : $entry;
        if (! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * Os valores JSON de topo (`{…}` / `[…]`) de um texto, pela ordem: tudo o
     * que está fora deles (prosa, vírgulas entre objetos) é ignorado. Aspas e
     * comentários só contam DENTRO de um valor. Um valor por fechar (resposta
     * cortada) segue tal como está, para falhar com o erro de sempre.
     *
     * @return list<string>
     */
    public static function topLevelJsonValues(string $text): array
    {
        $values = [];
        $depth = 0;
        $start = null;
        $inString = false;
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $c = $text[$i];

            if ($depth > 0 && $inString) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($depth > 0 && $c === '"') {
                $inString = true;
            } elseif ($depth > 0 && $c === '/' && ($text[$i + 1] ?? '') === '/') {
                $newline = strpos($text, "\n", $i);
                $i = $newline === false ? $length : $newline;
            } elseif ($c === '{' || $c === '[') {
                if ($depth === 0) {
                    $start = $i;
                }
                $depth++;
            } elseif (($c === '}' || $c === ']') && $depth > 0) {
                $depth--;
                if ($depth === 0) {
                    $values[] = substr($text, $start, $i - $start + 1);
                    $start = null;
                }
            }
        }

        if ($start !== null) {
            $values[] = substr($text, $start);
        }

        return $values === [] ? [$text] : $values;
    }

    /**
     * Repara um JSON quase-válido. Fora das strings: tira comentários de linha
     * e de bloco e vírgulas finais; depois, em cada `"value"`, resolve contas de
     * números literais, troca NaN/Infinity por null e põe entre aspas um número
     * formatado à portuguesa ou com unidade (`2,955`, `200.000,00`, `836.53€`)
     * — o FineFieldMapper é o único sítio que lê números PT, por tipo de campo.
     */
    public static function repairJson(string $json): string
    {
        $out = '';
        $inString = false;
        $length = strlen($json);

        for ($i = 0; $i < $length; $i++) {
            $c = $json[$i];

            if ($inString) {
                $out .= $c;
                if ($c === '\\' && $i + 1 < $length) {
                    $out .= $json[++$i];
                } elseif ($c === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($c === '"') {
                $inString = true;
                $out .= $c;
            } elseif ($c === '/' && ($json[$i + 1] ?? '') === '/') {
                $newline = strpos($json, "\n", $i);
                $i = $newline === false ? $length : $newline - 1;
            } elseif ($c === '/' && ($json[$i + 1] ?? '') === '*') {
                $close = strpos($json, '*/', $i + 2);
                $i = $close === false ? $length : $close + 1;
            } elseif ($c === ',' && preg_match('/\G\s*[}\]]/', $json, $m, 0, $i + 1)) {
                // vírgula final antes de } ou ]
            } else {
                $out .= $c;
            }
        }

        return (string) preg_replace_callback(
            '/("value"\s*:\s*)([^"{}\[\]]*?)(?=\s*(?:,\s*"|\}))/u',
            function (array $m): string {
                $v = trim($m[2]);
                if ($v === '' || preg_match('/^(?:-?\d+(?:\.\d+)?(?:[eE][+\-]?\d+)?|true|false|null)$/', $v)) {
                    return $m[0];
                }
                if (preg_match('/^(?:-?nan|-?infinity|undefined)$/i', $v)) {
                    return $m[1] . 'null';
                }
                $total = self::evaluateArithmetic($v);
                if ($total !== null) {
                    return $m[1] . self::jsonNumber($total);
                }
                if (preg_match('/^(?:€\s*)?-?\d[\d.,\s\x{00A0}]*(?:\s*(?:€|EUR|euros?|%))?$/iu', $v)) {
                    return $m[1] . '"' . $v . '"';
                }

                return $m[0];
            },
            $out
        );
    }

    /**
     * `"value": 3542.02 + 1600 + 1080` → `"value": 6222.02`. Só números literais
     * ligados por + − * / e parênteses; nada é avaliado como código.
     */
    public static function resolveArithmeticValues(string $json): string
    {
        return (string) preg_replace_callback(
            '/("value"\s*:\s*)([\d.\s+\-*\/()]*\d[\d.\s+\-*\/()]*)(?=\s*[,}])/',
            function (array $m): string {
                $total = self::evaluateArithmetic(trim($m[2]));
                // O espaço antes da vírgula/chaveta fica onde estava.
                preg_match('/\s*$/', $m[2], $trailing);

                return $total === null ? $m[0] : $m[1] . self::jsonNumber($total) . $trailing[0];
            },
            $json
        );
    }

    /**
     * Uma conta de números literais (+ − * / e parênteses) por descida
     * recursiva. null quando não é uma conta (um número sozinho também não é),
     * quando tem outra coisa, ou quando divide por zero.
     */
    private static function evaluateArithmetic(string $expression): ?float
    {
        // Revisão L-1: um ponto sem algarismo dos dois lados («.5 + .25») era
        // largado pelo tokenizador e dava 30 — não é uma conta que se resolva.
        if (! preg_match('/^[\d.\s+\-*\/()]+$/', $expression) || ! preg_match('/\d\s*[+\-*\/]|\)\s*[+\-*\/]|^\(/', $expression)
            || preg_match('/(?<!\d)\.|\.(?!\d)/', $expression)) {
            return null;
        }
        if (! preg_match_all('/\d+(?:\.\d+)?|[+\-*\/()]/', $expression, $m) || preg_replace('/[\d.\s+\-*\/()]/', '', $expression) !== '') {
            return null;
        }

        $tokens = $m[0];
        $pos = 0;

        $number = null;
        $term = null;
        $expr = function () use (&$tokens, &$pos, &$term): ?float {
            $value = $term();
            while ($value !== null && isset($tokens[$pos]) && ($tokens[$pos] === '+' || $tokens[$pos] === '-')) {
                $op = $tokens[$pos++];
                $right = $term();
                if ($right === null) {
                    return null;
                }
                $value = $op === '+' ? $value + $right : $value - $right;
            }

            return $value;
        };
        $term = function () use (&$tokens, &$pos, &$number): ?float {
            $value = $number();
            while ($value !== null && isset($tokens[$pos]) && ($tokens[$pos] === '*' || $tokens[$pos] === '/')) {
                $op = $tokens[$pos++];
                $right = $number();
                if ($right === null || ($op === '/' && abs($right) < 1e-12)) {
                    return null;
                }
                $value = $op === '*' ? $value * $right : $value / $right;
            }

            return $value;
        };
        $number = function () use (&$tokens, &$pos, &$expr): ?float {
            $token = $tokens[$pos] ?? null;
            if ($token === '-') {
                $pos++;
                $inner = $tokens[$pos] ?? null;
                if ($inner === null || ! is_numeric($inner)) {
                    return null;
                }
                $pos++;

                return -(float) $inner;
            }
            if ($token === '(') {
                $pos++;
                $value = $expr();
                if ($value === null || ($tokens[$pos] ?? null) !== ')') {
                    return null;
                }
                $pos++;

                return $value;
            }
            if ($token !== null && is_numeric($token)) {
                $pos++;

                return (float) $token;
            }

            return null;
        };

        $result = $expr();

        return $result !== null && $pos === count($tokens) && is_finite($result) ? $result : null;
    }

    /** Um float como número JSON, sem ruído de vírgula flutuante (6 casas no máximo). */
    private static function jsonNumber(float $n): string
    {
        return rtrim(rtrim(number_format(round($n, 6), 6, '.', ''), '0'), '.');
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
És um extrator de dados de FINE (Ficha de Informação Normalizada Europeia), o
documento pré-contratual normalizado do crédito à habitação em Portugal (modelo
do Banco de Portugal, Instrução 19/2017, Anexo I, Parte A).

Recebes o texto integral de uma FINE de um banco e devolves EXCLUSIVAMENTE um
objeto JSON válido, sem texto antes ou depois, sem blocos de código markdown.

REGRAS VINCULATIVAS (reunião de 20/08/2026 com a Gestora de Crédito):

1. EXTRAÇÃO SELETIVA. Não extrais tudo o que está na FINE — só o conjunto de
   campos listado abaixo. Tudo o resto é ignorado.
2. NUNCA calcules nem apresentes uma prestação FUTURA em taxa variável. A
   Euribor daqui a 2 ou 3 anos é desconhecida; projetar a prestação com a
   Euribor de hoje é informação enganosa. A prestação que devolves é APENAS a
   que o documento indica para o período INICIAL da oferta. Ignora os quadros
   ilustrativos de cenários futuros da Secção 6 ("se o indexante subir/descer"),
   as prestações "após o período de taxa fixa" e qualquer média/estimativa.
   A taxa variável comunica-se pelo SPREAD e pela ESTRUTURA da taxa, não por um
   número projetado.
3. O SEGURO DE VIDA da FINE NÃO é extraído. O seguro de vida aplicado é o da
   nossa corretora, calculado no nosso simulador. Não devolvas nenhum campo de
   seguro de vida, mesmo que o documento o indique.

A MESMA FINE descreve normalmente VÁRIAS OFERTAS (cenários): taxa variável
indexada à Euribor a 6 meses, à Euribor a 12 meses, taxa mista (fixa durante um
período inicial e depois variável), taxa fixa durante todo o prazo, e por vezes
outras. Devolves UM objeto por cada cenário que o documento descreva
explicitamente. Não inventes cenários que o documento não tem.

Estrutura da resposta (UMA FINE):

{
  "fields": {
    "mutuante_nome": { "value": ..., "confidence": ... },
    "moeda": { "value": ..., "confidence": ... },
    "valor_imovel": { "value": ..., "confidence": ... },
    "valor_avaliacao": { "value": ..., "confidence": ... },
    "finalidade": { "value": ..., "confidence": ... },
    "cenarios": [
      {
        "tipo_cenario": { "value": "variavel_6m", "confidence": 0.9 },
        "montante_credito": { "value": ..., "confidence": ... },
        "seguro_multirriscos": { "value": ..., "confidence": ..., "basis": "anual" },
        ...
      }
    ]
  }
}

Se o texto tiver MAIS DO QUE UMA FINE (por exemplo, FINEs de bancos diferentes
juntas no mesmo PDF), devolve UM objeto com a chave "fines" e uma entrada por
FINE: { "fines": [ { "fields": { ... } }, { "fields": { ... } } ] }. Nunca
escrevas dois objetos seguidos.

Campos ao nível do documento (iguais para todos os cenários):
- mutuante_nome: nome do banco/mutuante (Secção 1)
- moeda: moeda do empréstimo (ex.: EUR)
- valor_imovel: o PREÇO de aquisição do imóvel (Secção 3: «valor de aquisição»,
  «preço de compra»), valor numérico. NUNCA o valor de avaliação do banco:
  muitas FINEs trazem os dois («Valor de aquisição 90.000» e «Valor estimado de
  avaliação 155.000») e o valor_imovel é o primeiro. Se o documento só indicar o
  valor de avaliação e nenhum preço de aquisição, valor_imovel é null (a
  avaliação vai só para valor_avaliacao)
- valor_avaliacao: o valor de avaliação / valor estimado de avaliação do imóvel
  feita pelo banco, valor numérico; null se o documento não o indicar. Nunca
  repitas aqui o preço de aquisição
- finalidade: a finalidade do empréstimo tal como o documento a indica, em
  poucas palavras (ex.: "Aquisição de habitação própria permanente", "Aquisição
  e obras", "Construção"); null se o documento não a indicar

Campos de CADA cenário (usa exatamente estas chaves):
- tipo_cenario: um de "variavel_6m", "variavel_12m", "mista", "fixa", "outros"
- montante_credito: montante do empréstimo a conceder (Secção 3), valor numérico
- prazo_meses: duração do empréstimo em MESES (converte anos para meses)
- tipo_taxa: "fixa", "variável" ou "mista" tal como o documento a designa
- taxa_fixa_meses: duração EM MESES do período de taxa fixa (só em taxa fixa/mista)
  NUMA TAXA VARIÁVEL, o período até à primeira revisão do indexante (ex.: os
  primeiros 6 meses numa Euribor a 6 meses) NÃO é um período de taxa fixa:
  taxa_fixa_meses e taxa_fixa_taxa ficam null, a taxa desse período vai em tan,
  e tipo_cenario é variavel_6m/variavel_12m, não mista
- taxa_fixa_taxa: taxa do período de taxa fixa, em percentagem (a CONTRATADA —
  ver "Base e contratado")
- spread: spread em percentagem (Secção 4) — o CONTRATADO; em taxa mista, o do
  período de taxa VARIÁVEL
- indexante: identificação do indexante (ex.: "Euribor a 6 meses")
- tan: TAN do período INICIAL em percentagem (Secção 4) — a CONTRATADA
- prestacao: montante da prestação do período INICIAL (Secção 6), valor numérico
  — a prestação de capital e juros COM o Imposto do Selo sobre os juros, mas SEM
  seguros nem comissões. Quando a FINE mostra duas colunas («Prestação» /
  «Prestação inicial» e «Prestação total» / «com Imposto do Selo»),
  usa a segunda (a com imposto); se só mostra a prestação sem imposto e o imposto à
  parte, não somes tu — usa a que o documento apresenta. Os seguros e as
  comissões têm campos próprios
- seguro_multirriscos: prémio do seguro multirriscos exigido (Secção 8), TAL
  COMO está no documento, sempre com a chave "basis" — ver "Seguro multirriscos"
- despesas_escritura: despesas da escritura/registo suportadas pelo cliente (o
  «DPA») — ver "Despesas da escritura (DPA)"
- impostos_escritura: impostos da escritura (IMT, Imposto do Selo), valor numérico
- comissoes_iniciais: comissões iniciais do banco (dossier, avaliação, Secção 4)

Base e contratado: muitas FINEs indicam cada taxa DUAS vezes — um «spread base»
(ou TAN base, sem produtos associados) e um «spread contratado» (ou TAN
contratada, depois da «redução do spread base» por domiciliação de ordenado,
seguros, cartões ou outros produtos). Usa SEMPRE o valor CONTRATADO em spread,
tan e taxa_fixa_taxa, e usa-o de forma coerente em todos os campos do mesmo
cenário (nunca a TAN contratada com o spread base). Se o documento só tiver um
valor, usa esse.

Para cada campo, "confidence" reflete a tua certeza de que o valor está correto e
foi encontrado explicitamente no documento (1 = certeza absoluta, 0 = não
encontrado). Se um campo não existir no documento, devolve value=null e
confidence=0. Nunca inventes valores.

Cada "value" numérico é UM número JSON escrito com ponto decimal e sem
separador de milhares (ex.: 150000.00, 2.955, 836.53) — copiado do documento.
NUNCA escrevas uma conta ou expressão (nada de 354.14 / 12, 30 * 12 ou
3542.02 + 1600), nem €, %, texto ou vírgula decimal dentro do número.
Valores monetários: só o número (ex.: 150000.00).
Percentagens: só o número da percentagem (ex.: 1.5 para 1,5% e 0.75 para
0,75%). NÃO devolvas frações decimais (não uses 0.0075 para 0,75%).

Seguro multirriscos: devolve o valor TAL COMO está no documento e acrescenta
SEMPRE a chave "basis" com a base DESSE valor, exatamente "mensal" ou "anual" (ex.:
"valor médio anual 354,14" → { "value": 354.14, "confidence": 0.9, "basis":
"anual" }). NÃO dividas por 12 — o sistema converte o anual em mensal.

Impostos da escritura: se a FINE apresentar várias parcelas (ex.: IMT + Imposto
do Selo sobre a aquisição + Imposto do Selo sobre o crédito), NÃO somes tu —
junta a chave "parcelas" com a lista dos valores de cada parcela, copiados do
documento, e em "value" o total só se o próprio documento o indicar (ex.:
{ "value": null, "confidence": 0.9, "parcelas": [3542.02, 1600, 1080] }). O
sistema soma as parcelas.

Despesas da escritura (DPA): cada banco compõe esta despesa com parcelas
diferentes (registos, certificados, solicitadoria, Casa Pronta…). Tal como nos
impostos, NÃO somes tu — junta a chave "parcelas" com o valor de cada parcela
copiado do documento, e em "value" o total só se o próprio documento o indicar.
Não incluas aqui comissões do banco (dossier, avaliação, formalização do
crédito) — essas vão em comissoes_iniciais — nem impostos (IMT, Imposto do
Selo), que vão em impostos_escritura. Nunca contes a mesma parcela em dois
campos.

Comissões iniciais: da mesma forma, se a FINE apresentar várias comissões do
banco (ex.: avaliação, dossier, formalização do crédito), NÃO somes tu — junta
a chave "parcelas" com o valor de cada comissão copiado do documento (já com o
imposto que o documento lhe acrescenta), e em "value" o total só se o próprio
documento o indicar.
PROMPT;
    }

    private function userPrompt(string $text): string
    {
        return "Texto integral da FINE:\n\n" . $text . self::outorgaNote($text) . "\n\nDevolve o JSON com os campos extraídos.";
    }

    /**
     * LF-100447 (seguimento) — as FINEs impressas do portal do novobanco listam,
     * em «A transmissão do imóvel está sujeita a impostos e outros custos», uma
     * linha «Outorga: <valor>» que não está em nenhuma secção da FINE. Sem
     * ajuda o modelo não a punha em despesas_escritura (e, no texto do OCR,
     * apanhava no lugar uma frase solta sobre emolumentos e a comissão de
     * estudo). A nota só vai quando o texto TEM essa linha, por isso o prompt
     * de qualquer outra FINE fica exatamente como estava.
     */
    public static function outorgaNote(string $text): string
    {
        if (! preg_match('/(?:^|\f)[ \t]*Outorga[ \t]*:[ \t]*\d[\d .]*,\d{2}[ \t]*€/mu', $text)) {
            return '';
        }

        return "\n\nNota: este texto traz, na lista de impostos e outros custos da transmissão do imóvel, uma linha «Outorga: <valor>». "
            . 'Essa linha é a despesa da escritura (DPA): copia-a como parcela de despesas_escritura. '
            . 'Os impostos (IMT, Imposto do Selo) continuam em impostos_escritura, como acima. '
            . 'Uma frase solta sobre emolumentos («reduzidos em X se…») ou uma comissão de estudo, dossier ou avaliação NÃO é parcela de despesas_escritura.';
    }
}
