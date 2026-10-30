<?php

namespace App\Services;

use App\Models\RealEstateProcess;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaProviderFactory;
use RuntimeException;

/**
 * «A Mida ajuda-te a escrever» — o texto do anúncio do imóvel (LF-100242).
 *
 * Resposta da Margarida (09/09, Q2 do épico LF-1148): «A criação do anúncio é
 * automática pela Mida a partir de todos os documentos do imóvel, ou manual
 * pelo consultor.» E a decisão de 13/08 (LF-100056) que continua de pé: **sem
 * integrações externas** — nada de Idealista, nada de portais. O que entra no
 * pedido é só o que a L&F já tem no processo.
 *
 * Mesmo padrão do FineReportWriter: um turno, um prompt, texto de volta. E a
 * mesma regra de ouro — o resultado é um **rascunho**. Nunca é guardado
 * sozinho, nunca é publicado sozinho: aparece na caixa de texto, o consultor lê,
 * corrige e carrega em Guardar. A origem fica registada no processo
 * (`marketing_listing_text_source`) para se saber depois quem escreveu o quê.
 *
 * O que a Mida recebe: os campos do imóvel (morada, tipologia, área, preço,
 * quartos, casas de banho, descrição) e **os TÍTULOS dos documentos do imóvel
 * já entregues** — caderneta predial, certificado energético, licença de
 * utilização. Os títulos, não o conteúdo: saber que o certificado energético
 * está entregue é informação de venda («documentação completa»); o PDF em si
 * tem dados do proprietário que não têm nada que ir num prompt para escrever
 * um anúncio.
 */
class RealEstateListingTextWriter
{
    private readonly MidaProvider $provider;

    /**
     * LF-100059 — always Azure, whatever MIDA_AI_PROVIDER says: the listing text
     * carries process data (see MidaProviderFactory::CONSUMERS for why there is
     * no switch). A fake bound by a test is kept.
     */
    public function __construct(MidaProvider $provider)
    {
        $this->provider = MidaProviderFactory::forConsumer(self::class, $provider);
    }

    /**
     * O rascunho do texto do anúncio deste processo.
     *
     * @throws RuntimeException quando o modelo não devolve texto utilizável.
     */
    public function writeFor(RealEstateProcess $process): string
    {
        if (! $process->resolvedHouse()) {
            throw new RuntimeException('O processo não tem imóvel associado — não há sobre o que escrever.');
        }

        $response = $this->provider->chat([
            ['role' => 'system', 'content' => $this->systemPrompt()],
            ['role' => 'user', 'content' => $this->userPrompt($process)],
        ]);

        // Como na FINE (LF-100211 S2): um texto cortado pelo limite de resposta
        // acaba a meio de uma frase e seguia como bom. Falha em vez disso.
        if (($response['finish_reason'] ?? 'stop') === 'length') {
            throw new RuntimeException('O texto da Mida foi cortado antes do fim. Tenta novamente; se voltar a acontecer, avisa a equipa técnica.');
        }

        $text = trim((string) ($response['content'] ?? ''));

        if ($text === '') {
            throw new RuntimeException('A Mida não devolveu texto para o anúncio. Tenta novamente.');
        }

        return $this->withoutMarkdownResidue($text);
    }

    public function systemPrompt(): string
    {
        return <<<'PROMPT'
És a Mida, a assistente do Grupo L&F, e escreves o texto de um anúncio de um
imóvel para a mediação imobiliária da L&F.

Regras, todas obrigatórias:
- Escreve em **português de Portugal**, num tom profissional e convidativo, sem
  exageros de folheto ("oportunidade única", "imperdível", "sonho").
- Usa **apenas** os dados que te são dados. NÃO inventes divisões, acabamentos,
  vistas, orientação solar, ano de construção, obras, condomínio, transportes,
  escolas, comércio nem distâncias. Um dado que não esteja na lista não existe.
- Nunca inventes valores. Preço, área, tipologia, quartos e casas de banho só
  aparecem se te forem dados, e exactamente com o valor dado.
- Não escrevas a morada exacta nem o número de porta: refere a zona/localidade.
- Não prometas nada sobre financiamento, rentabilidade ou valorização.
- Não menciones o proprietário, o consultor, nem o número do processo.
- Escreve entre 120 e 220 palavras, em 2 a 4 parágrafos, texto corrido.
- **Sem markdown**: nada de asteriscos, cardinais, listas com traços ou títulos.
- Termina sem assinatura e sem contactos.

Se te for dito que há documentação do imóvel entregue, podes referi-lo numa
frase curta e factual (por exemplo, que o imóvel tem certificado energético),
mas apenas os documentos que constem da lista que recebeste.
PROMPT;
    }

    public function userPrompt(RealEstateProcess $process): string
    {
        $house = $process->resolvedHouse();

        $lines = ['DADOS DO IMÓVEL'];

        $add = function (string $label, $value) use (&$lines) {
            if ($value === null || $value === '' ) {
                return;
            }
            $lines[] = $label . ': ' . $value;
        };

        $add('Zona / localidade', trim(implode(', ', array_filter([$house->city, $house->district]))));
        $add('Tipologia', $house->property_type);
        $add('Área bruta (m2)', $house->area !== null ? rtrim(rtrim(number_format((float) $house->area, 2, ',', ' '), '0'), ',') : null);
        $add('Quartos', $house->bedrooms ?: null);
        $add('Casas de banho', $house->bathrooms ?: null);
        $add('Preço pedido (EUR)', $house->price !== null ? number_format((float) $house->price, 2, ',', ' ') : null);
        $add('Notas do consultor sobre o imóvel', $house->description);

        // Só os TÍTULOS dos documentos entregues. O conteúdo dos PDF fica no
        // disco privado, onde pertence.
        //
        // CONTRATO, desde a LF-100242 (M1): «entregues» quer dizer **tudo o que
        // o proprietário entregou**, incluindo o que a checklist atual já não
        // pede (`applies_now = false`). É deliberado e a frase continua
        // verdadeira — um certificado energético entregue está entregue, quer a
        // L&F continue a pedi-lo ou não, e é isso que interessa a quem escreve
        // o anúncio. Não se filtra por `applies_now` de propósito: filtrar
        // faria a Mida deixar de poder dizer que o imóvel tem documentação que
        // tem mesmo.
        $delivered = $process->propertyDocumentChecklist()
            ->filter(fn (array $row) => $row['document'] !== null)
            ->pluck('title')
            ->unique()
            ->values()
            ->all();

        $lines[] = '';
        $lines[] = $delivered
            ? 'DOCUMENTAÇÃO DO IMÓVEL JÁ ENTREGUE: ' . implode('; ', $delivered) . '.'
            : 'DOCUMENTAÇÃO DO IMÓVEL JÁ ENTREGUE: nenhuma — não refiras documentação no texto.';

        $lines[] = '';
        $lines[] = 'Escreve o texto do anúncio deste imóvel seguindo as regras.';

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
