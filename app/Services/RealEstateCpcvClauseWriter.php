<?php

namespace App\Services;

use App\Models\RealEstateOffer;
use App\Models\RealEstateProcess;
use App\Services\Mida\Contracts\MidaProvider;
use RuntimeException;

/**
 * «A Mida ajuda-te a redigir» — uma cláusula do CPCV (LF-100244).
 *
 * ## O que este serviço NÃO faz
 *
 * Não gera um CPCV. Não tem template. Não sabe que cláusulas um CPCV deve ter.
 * A resposta da Margarida (09/09, Q6) foi clara — **cada CPCV é diferente e as
 * cláusulas são escritas pelo consultor** — e o apoio jurídico ao conteúdo
 * está com o Francisco. Um gerador de contrato a partir de um modelo fixo
 * seria texto nosso com peso jurídico, escrito por quem não o pode escrever.
 *
 * ## O que faz
 *
 * Recebe **a instrução do consultor** («o sinal é de 10% pago na assinatura, o
 * restante na escritura, marcada até 90 dias») e devolve **essa instrução
 * passada a linguagem de cláusula**, com os dados do negócio que já estão no
 * processo. Uma cláusula de cada vez, sempre um rascunho, nunca guardada
 * sozinha: aparece na caixa de texto, o consultor lê, corrige e grava — o
 * mesmo contrato do [[RealEstateListingTextWriter]].
 *
 * Sem instrução do consultor não há rascunho. É deliberado: é a fronteira
 * entre «ajudar a escrever» e «escrever».
 */
class RealEstateCpcvClauseWriter
{
    public const BRIEF_MIN = 10;

    public const BRIEF_MAX = 1500;

    public function __construct(private readonly MidaProvider $provider)
    {
    }

    /**
     * O rascunho da cláusula que o consultor pediu.
     *
     * @throws RuntimeException quando não há instrução ou o modelo não devolve
     *                          texto utilizável.
     */
    public function draftClause(RealEstateProcess $process, string $brief, ?RealEstateOffer $offer = null): string
    {
        $brief = trim($brief);

        if (mb_strlen($brief) < self::BRIEF_MIN) {
            throw new RuntimeException('Escreve primeiro, por palavras tuas, o que a cláusula tem de dizer. A Mida passa isso a cláusula — não inventa cláusulas.');
        }

        $response = $this->provider->chat([
            ['role' => 'system', 'content' => $this->systemPrompt()],
            ['role' => 'user', 'content' => $this->userPrompt($process, $brief, $offer)],
        ]);

        // Como na FINE (LF-100211 S2) e no texto do anúncio: um texto cortado
        // pelo limite de resposta acaba a meio de uma frase e seguia como bom.
        // Numa cláusula contratual isso é pior do que em qualquer outro sítio.
        if (($response['finish_reason'] ?? 'stop') === 'length') {
            throw new RuntimeException('O texto da Mida foi cortado antes do fim. Encurta a instrução e tenta outra vez.');
        }

        $text = trim((string) ($response['content'] ?? ''));

        if ($text === '') {
            throw new RuntimeException('A Mida não devolveu texto para a cláusula. Tenta novamente.');
        }

        return $this->withoutMarkdownResidue($text);
    }

    public function systemPrompt(): string
    {
        return <<<'PROMPT'
És a Mida, a assistente do Grupo L&F. O consultor está a redigir um
Contrato-Promessa de Compra e Venda (CPCV) e diz-te, por palavras dele, o que
UMA cláusula tem de dizer. A tua tarefa é passar essa instrução a redação de
cláusula — nada mais.

Regras, todas obrigatórias:
- Escreve em **português de Portugal**, em registo contratual, claro e sóbrio.
- Escreve **uma só cláusula**, entre 1 e 5 parágrafos curtos. Sem número, sem
  título, sem a palavra «Cláusula» no início: o consultor dá-lhe o título.
- Usa **apenas** o que o consultor te disse e os dados do negócio que te forem
  dados. **NÃO acrescentes** prazos, montantes, penalizações, condições
  suspensivas, foros, juros, obrigações ou direitos que ele não tenha pedido.
- Se a instrução dele for ambígua ou faltar um dado (um prazo, um valor, uma
  data), **não o inventes**: escreve a cláusula deixando esse ponto marcado
  entre parêntesis retos, por exemplo [prazo a definir], para o consultor
  preencher.
- Não cites legislação, artigos, diplomas nem jurisprudência. Não dês parecer
  jurídico e não digas se a cláusula é válida — isso não é teu.
- **Sem markdown**: nada de asteriscos, cardinais, listas com traços ou
  títulos.
- Não escrevas preâmbulos («Aqui está…»), nem notas finais, nem avisos.

Devolves só o texto da cláusula.
PROMPT;
    }

    public function userPrompt(RealEstateProcess $process, string $brief, ?RealEstateOffer $offer = null): string
    {
        $house = $process->resolvedHouse();

        $lines = ['DADOS DO NEGÓCIO (usa só o que precisares)'];

        $add = function (string $label, $value) use (&$lines) {
            if ($value === null || $value === '') {
                return;
            }
            $lines[] = $label . ': ' . $value;
        };

        $add('Promitente-vendedor (proprietário)', $process->owner_name);
        $add('Promitente-comprador', $offer?->buyer_name);
        $add('Imóvel', trim(implode(', ', array_filter([$house?->location, $house?->city]))));
        $add('Tipologia', $house?->property_type);
        $add('Preço pedido (EUR)', $house?->price !== null ? number_format((float) $house->price, 2, ',', ' ') : null);
        $add('Valor da proposta aceite (EUR)', $offer ? number_format((float) $offer->amount, 2, ',', ' ') : null);

        if ($offer && $offer->wants_our_credit) {
            $lines[] = 'O comprador declarou que quer recorrer a crédito através da L&F.';
        }

        $lines[] = '';
        $lines[] = 'O QUE A CLÁUSULA TEM DE DIZER (palavras do consultor):';
        $lines[] = mb_substr(trim($brief), 0, self::BRIEF_MAX);
        $lines[] = '';
        $lines[] = 'Escreve a cláusula seguindo as regras.';

        return implode("\n", $lines);
    }

    /** O prompt proíbe markdown; isto apanha o que escapar. */
    private function withoutMarkdownResidue(string $text): string
    {
        $text = preg_replace('/^#{1,6}\s*/m', '', $text);
        $text = preg_replace('/\*\*(.+?)\*\*/s', '$1', $text);
        $text = preg_replace('/(?<!\*)\*(?!\s)(.+?)(?<!\s)\*(?!\*)/s', '$1', $text);
        $text = preg_replace('/^\s*[-–•]\s+/m', '', $text);

        return trim($text);
    }
}
