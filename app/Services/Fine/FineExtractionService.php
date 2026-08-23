<?php

namespace App\Services\Fine;

use App\Services\Mida\Contracts\MidaProvider;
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
 */
class FineExtractionService
{
    public function __construct(
        private readonly MidaProvider $provider,
        private readonly FineFieldMapper $mapper,
    ) {
    }

    /**
     * @return array{extracted: array, confidence: array, mapped: array, raw_response: string}
     *
     * @throws RuntimeException on any unrecoverable failure (caller surfaces it).
     */
    public function extractFromPdf(string $absolutePath): array
    {
        if (! is_readable($absolutePath)) {
            throw new RuntimeException('Ficheiro FINE não encontrado ou ilegível.');
        }

        $text = $this->pdfToText($absolutePath);
        // pdftotext emits a FORM FEED (\x0C) per page, so a no-text-layer/scanned
        // PDF yields only \x0C characters. PHP's default trim charlist omits \x0C,
        // so it must be added explicitly or this "sem OCR" guard never fires and we
        // bill a gpt-4o call that returns every field blank.
        if (trim($text, " \t\n\r\0\x0B\x0C") === '') {
            throw new RuntimeException('Não foi possível extrair texto do PDF da FINE (documento vazio ou digitalizado sem OCR).');
        }

        // Real bank FINEs are 18–29 pages / ~50k–125k chars and the offer table,
        // seguros (Secção 8) and reembolso antecipado (Secção 9) sit deep in the
        // document, so send the whole thing — a hard cap only guards against
        // pathological uploads. gpt-4o's 128k-token window swallows this easily
        // (~50k tokens at the 200k-char default). Tunable via FINE_MAX_CHARS.
        $maxChars = (int) config('services.fine.max_chars', 200000);
        if ($maxChars > 0) {
            $text = mb_substr($text, 0, $maxChars);
        }

        $response = $this->provider->chat([
            ['role' => 'system', 'content' => $this->systemPrompt()],
            ['role' => 'user', 'content' => $this->userPrompt($text)],
        ]);

        $raw = (string) ($response['content'] ?? '');
        $fields = $this->decodeStrictJson($raw);

        $normalized = $this->mapper->normalize($fields);
        $normalized['raw_response'] = $raw;

        return $normalized;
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
            Log::error('FINE pdftotext failed', ['error' => $e->getMessage()]);
            throw new RuntimeException('Falha ao converter o PDF da FINE em texto. Verifique que o Poppler está instalado no servidor (apt install poppler-utils).');
        }

        return $process->getOutput();
    }

    /**
     * Parse the model output as JSON, tolerating a ```json fence or leading prose.
     * Returns the "fields" object (or the top-level object if not wrapped).
     */
    private function decodeStrictJson(string $raw): array
    {
        $json = trim($raw);

        // Strip a markdown code fence if present.
        if (str_starts_with($json, '```')) {
            $json = preg_replace('/^```[a-zA-Z]*\s*/', '', $json);
            $json = preg_replace('/\s*```$/', '', $json);
        }

        // Fall back to the first {...} block if the model added prose.
        if (! str_starts_with(trim($json), '{')) {
            if (preg_match('/\{.*\}/s', $json, $m)) {
                $json = $m[0];
            }
        }

        $decoded = json_decode(trim($json), true);
        if (! is_array($decoded)) {
            Log::error('FINE extraction returned non-JSON', ['snippet' => mb_substr($raw, 0, 500)]);
            throw new RuntimeException('O serviço de IA não devolveu um resultado válido para a FINE.');
        }

        // Accept either {fields:{...}} or a bare {field:{...}} object.
        return $decoded['fields'] ?? $decoded;
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
És um extrator de dados de FINE (Ficha de Informação Normalizada Europeia), o
documento pré-contratual normalizado do crédito à habitação em Portugal (modelo
do Banco de Portugal, Instrução 19/2017, Anexo I, Parte A).

Recebes o texto integral de uma FINE de um banco e devolves EXCLUSIVAMENTE um
objeto JSON válido, sem texto antes ou depois, sem blocos de código markdown.

Estrutura: { "fields": { "<campo>": { "value": <string|number|null>, "confidence": <número 0..1> }, ... } }

Para cada campo, "confidence" reflete a tua certeza de que o valor está correto e
foi encontrado explicitamente no documento (1 = certeza absoluta, 0 = não
encontrado). Se um campo não existir no documento, devolve value=null e
confidence=0. Nunca inventes valores.

Campos a extrair (usa exatamente estas chaves):
- mutuante_nome: nome do banco/mutuante (Secção 1)
- montante_credito: montante do empréstimo a conceder (Secção 3), valor numérico
- moeda: moeda do empréstimo (ex.: EUR)
- prazo_meses: duração do empréstimo em MESES (converte anos para meses)
- tipo_credito: tipo de empréstimo (Secção 3)
- tipo_taxa: "fixa", "variável" ou "mista" (Secção 3)
- taeg: TAEG em percentagem (Secção 4)
- tan: taxa de juro TAN em percentagem (Secção 4)
- spread: spread em percentagem (Secção 4)
- indexante: identificação do indexante (ex.: "Euribor a 6 meses")
- indexante_valor: valor do indexante em percentagem
- montante_total_reembolsar: montante total a reembolsar / MTIC (Secção 3), valor numérico
- valor_imovel: valor (ou valor presumido) do imóvel (Secção 3), valor numérico
- racio_ltv: rácio entre o montante do empréstimo e o valor do imóvel (LTV) em percentagem
- prestacao: montante da prestação inicial (Secção 6), valor numérico
- periodicidade: periodicidade das prestações (ex.: "mensal") (Secção 5)
- numero_prestacoes: número total de prestações (Secção 5), inteiro
- seguro_vida: valor MENSAL do seguro de vida exigido (Secção 8), valor numérico
- seguro_multirriscos: valor MENSAL do seguro multirriscos exigido (Secção 8), valor numérico
- comissoes: resumo das comissões/despesas iniciais (Secção 4)
- reembolso_antecipado: condições/custo do reembolso antecipado (Secção 9)
- conta_obrigatoria: se é exigida a abertura/manutenção de conta (Secção 8)

Valores monetários: devolve apenas o número (ex.: "150000.00" ou 150000).
Percentagens: devolve apenas o número da percentagem (ex.: "1.5" para 1,5% e
"0.75" para 0,75%). NÃO devolvas frações decimais (não uses 0.0075 para 0,75%).

Seguros (seguro_vida e seguro_multirriscos): os valores DEVEM ser sempre MENSAIS.
Se o documento indicar um valor ANUAL (ex.: "valor médio anual 354,14"), divide
por 12 e devolve o valor MENSAL (ex.: 29.51). Para estes dois campos acrescenta a
chave "basis" a indicar a base do VALOR QUE DEVOLVES em "value" (NÃO a base do
valor original no documento): normalmente "mensal". Usa "anual" APENAS se,
excecionalmente, não conseguires converter e devolveres o valor anual tal como
está no documento (ex.: { "value": 354.14, "confidence": 0.9, "basis": "anual" }).
PROMPT;
    }

    private function userPrompt(string $text): string
    {
        return "Texto integral da FINE:\n\n" . $text . "\n\nDevolve o JSON com os campos extraídos.";
    }
}
