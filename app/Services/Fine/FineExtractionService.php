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
     * @return array{extracted: array, confidence: array, mapped: array, scenarios: array, raw_response: string}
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

        // LF-1165 — o modelo parou por ter esgotado o limite de resposta: o
        // JSON chega sem o fim e o erro genérico «não devolveu um resultado
        // válido» escondia a causa (Liliana, prod, 09/09, três tentativas).
        if (($response['finish_reason'] ?? 'stop') === 'length') {
            Log::error('FINE extraction truncated by the model output limit', [
                'completion_tokens' => $response['completion_tokens'] ?? null,
                'raw_chars' => strlen($raw),
            ]);
            throw new RuntimeException('A resposta do serviço de IA foi cortada antes do fim (a FINE tem mais cenários do que o limite de resposta permite). Avisa a equipa técnica — limite FINE_MAX_TOKENS.');
        }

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
            // 10/09 (prod, processo 185): a FINE da CGD lista o IMT e os dois
            // Impostos do Selo em separado e o modelo escreveu a soma em vez do
            // total — `"value": 3542.02 + 1600 + 1080` —, o que não é JSON. Uma
            // soma/subtração de números literais num `value` resolve-se aqui;
            // qualquer outra coisa continua a falhar como antes.
            $repaired = self::resolveArithmeticValues(trim($json));
            if ($repaired !== trim($json)) {
                $decoded = json_decode($repaired, true);
                if (is_array($decoded)) {
                    Log::warning('FINE extraction: arithmetic expression in a value resolved', ['chars' => strlen($raw)]);
                }
            }
        }
        if (! is_array($decoded)) {
            // Início E fim: um JSON que começa bem e não descodifica está quase
            // sempre cortado — só o fim o mostra.
            Log::error('FINE extraction returned non-JSON', [
                'chars' => strlen($raw),
                'json_error' => json_last_error_msg(),
                'head' => mb_substr($raw, 0, 300),
                'tail' => mb_substr($raw, -300),
            ]);
            throw new RuntimeException('O serviço de IA não devolveu um resultado válido para a FINE.');
        }

        // Accept either {fields:{...}} or a bare {field:{...}} object.
        return $decoded['fields'] ?? $decoded;
    }

    /**
     * `"value": 3542.02 + 1600 + 1080` → `"value": 6222.02`. Só números literais
     * ligados por + ou −; nada é avaliado como código.
     */
    public static function resolveArithmeticValues(string $json): string
    {
        return (string) preg_replace_callback(
            '/("value"\s*:\s*)(-?\d+(?:\.\d+)?(?:\s*[+\-]\s*\d+(?:\.\d+)?)+)(?=\s*[,}])/',
            function (array $m): string {
                preg_match_all('/([+\-]?)\s*(\d+(?:\.\d+)?)/', $m[2], $parts, PREG_SET_ORDER);
                $total = 0.0;
                foreach ($parts as $i => $part) {
                    $n = (float) $part[2];
                    $total += ($part[1] === '-' ? -$n : $n);
                }
                return $m[1] . rtrim(rtrim(number_format(round($total, 2), 2, '.', ''), '0'), '.');
            },
            $json
        );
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

Estrutura da resposta:

{
  "fields": {
    "mutuante_nome": { "value": ..., "confidence": ... },
    "moeda": { "value": ..., "confidence": ... },
    "valor_imovel": { "value": ..., "confidence": ... },
    "cenarios": [
      {
        "tipo_cenario": { "value": "variavel_6m", "confidence": 0.9 },
        "montante_credito": { "value": ..., "confidence": ... },
        ...
      }
    ]
  }
}

Campos ao nível do documento (iguais para todos os cenários):
- mutuante_nome: nome do banco/mutuante (Secção 1)
- moeda: moeda do empréstimo (ex.: EUR)
- valor_imovel: valor (ou valor presumido) do imóvel (Secção 3), valor numérico

Campos de CADA cenário (usa exatamente estas chaves):
- tipo_cenario: um de "variavel_6m", "variavel_12m", "mista", "fixa", "outros"
- montante_credito: montante do empréstimo a conceder (Secção 3), valor numérico
- prazo_meses: duração do empréstimo em MESES (converte anos para meses)
- tipo_taxa: "fixa", "variável" ou "mista" tal como o documento a designa
- taxa_fixa_meses: duração EM MESES do período de taxa fixa (só em taxa fixa/mista)
- taxa_fixa_taxa: taxa do período de taxa fixa, em percentagem
- spread: spread em percentagem (Secção 4)
- indexante: identificação do indexante (ex.: "Euribor a 6 meses")
- tan: TAN do período INICIAL em percentagem (Secção 4)
- prestacao: montante da prestação do período INICIAL (Secção 6), valor numérico
- seguro_multirriscos: valor MENSAL do seguro multirriscos exigido (Secção 8)
- despesas_escritura: despesas da escritura/registo suportadas pelo cliente
- impostos_escritura: impostos da escritura (IMT, Imposto do Selo), valor numérico
- comissoes_iniciais: comissões iniciais do banco (dossier, avaliação, Secção 4)

Para cada campo, "confidence" reflete a tua certeza de que o valor está correto e
foi encontrado explicitamente no documento (1 = certeza absoluta, 0 = não
encontrado). Se um campo não existir no documento, devolve value=null e
confidence=0. Nunca inventes valores.

Valores monetários: devolve apenas o número (ex.: "150000.00" ou 150000).
Percentagens: devolve apenas o número da percentagem (ex.: "1.5" para 1,5% e
"0.75" para 0,75%). NÃO devolvas frações decimais (não uses 0.0075 para 0,75%).

Seguro multirriscos: o valor DEVE ser MENSAL. Se o documento indicar um valor
ANUAL (ex.: "valor médio anual 354,14"), divide por 12 e devolve o valor MENSAL
(ex.: 29.51). Acrescenta a chave "basis" a indicar a base do VALOR QUE DEVOLVES
em "value" (NÃO a base do valor original no documento): normalmente "mensal".
Usa "anual" APENAS se, excecionalmente, não conseguires converter e devolveres o
valor anual tal como está no documento (ex.: { "value": 354.14, "confidence":
0.9, "basis": "anual" }).

Cada "value" numérico é UM número JSON. Se a FINE apresentar várias parcelas
(ex.: IMT + Imposto do Selo sobre a aquisição + Imposto do Selo sobre o crédito),
faz tu a soma e escreve só o total — nunca uma expressão como 3542.02 + 1600.
PROMPT;
    }

    private function userPrompt(string $text): string
    {
        return "Texto integral da FINE:\n\n" . $text . "\n\nDevolve o JSON com os campos extraídos.";
    }
}
