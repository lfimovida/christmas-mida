<?php

namespace Tests\Fixtures;

/**
 * LF-100447 — texto sintético de FINE, como o pdftotext o devolve (um form feed
 * no fim de cada página), e a sua versão de letras trocadas, como sai de um PDF
 * com fontes Type 3 sem ToUnicode. Sem dados de clientes.
 */
final class FineSyntheticText
{
    private const PARAGRAPHS = [
        "FICHA DE INFORMAÇÃO NORMALIZADA EUROPEIA (FINE)\n1. Mutuante: Banco Exemplo, S.A., com sede em Lisboa.",
        'O presente documento contém as condições do empréstimo para a aquisição de habitação própria e permanente, de acordo com a proposta que pode ser aceite pelo cliente durante o prazo de validade indicado na secção 2.',
        "3. Principais características do empréstimo\nMontante do empréstimo a conceder: 150 000,00 EUR\nPrazo do empréstimo: 360 meses\nValor do imóvel: 200 000,00 EUR",
        "4. Taxa de juro e outros custos\nTAN: 3,250 % · TAEG: 3,612 %\nIndexante: Euribor a 6 meses · Spread contratado: 1,000 %",
        'A taxa de juro variável resulta da soma do indexante com o spread. O valor do indexante é revisto no fim de cada período de contagem de juros e pode subir ou descer ao longo do contrato.',
        "6. Periodicidade e número de pagamentos\nPrestação mensal no período inicial: 652,10 EUR, paga por débito na conta à ordem.",
        '8. Obrigações adicionais: o consumidor deve contratar um seguro multirriscos sobre o imóvel com um prémio anual de 210,00 EUR, exigido pelo mutuante durante todo o prazo do contrato.',
        '9. Reembolso antecipado: o consumidor pode reembolsar antecipadamente o empréstimo, total ou parcialmente, com a antecedência prevista na lei e com a comissão aí indicada.',
    ];

    /** Uma FINE legível com $pages páginas. */
    public static function readable(int $pages = 20): string
    {
        $text = '';
        for ($page = 1; $page <= $pages; $page++) {
            $text .= implode("\n\n", self::PARAGRAPHS) . "\n\nPágina {$page} de {$pages}\n\x0C";
        }

        return $text;
    }

    /**
     * A mesma FINE com cada letra trocada por outra, sempre a mesma (uma cifra
     * de substituição, $seed escolhe qual): o que o pdftotext devolve quando a
     * fonte é Type 3 sem ToUnicode. Algarismos, espaços e form feeds ficam.
     */
    public static function scrambled(int $pages = 20, int $seed = 1): string
    {
        $from = array_merge(range('a', 'z'), range('A', 'Z'), ['ç', 'ã', 'õ', 'á', 'é', 'í', 'ó', 'ú', 'ê', 'â', 'à', 'Ç', 'Ã', 'Õ', 'É']);
        $to = array_merge(range('a', 'z'), range('A', 'Z'));
        mt_srand($seed);
        shuffle($to);
        mt_srand();

        $map = [];
        foreach ($from as $i => $letter) {
            $map[$letter] = $to[$i % count($to)];
        }

        return strtr(self::readable($pages), $map);
    }
}
