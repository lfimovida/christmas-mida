<?php

namespace App\Support;

/**
 * Neutraliza a injeção de fórmulas em CSV (CSV / Formula Injection, CWE-1236).
 *
 * O ATAQUE
 * --------
 * Um CSV não é um documento passivo. O Excel (e o LibreOffice, e o Google
 * Sheets) tratam qualquer célula que comece por `=`, `+`, `-` ou `@` como uma
 * FÓRMULA, e não como texto. Uma célula com
 *
 *     =cmd|' /C calc'!A1
 *
 * faz o Excel abrir um canal DDE para o `cmd.exe` — na prática, execução de
 * comandos na máquina de quem abre o ficheiro (uma caixa de diálogo "ativar
 * conteúdo" é tudo o que separa as duas coisas). Variantes mais silenciosas
 * usam `=HYPERLINK(...)` ou `=WEBSERVICE(...)` para exfiltrar o conteúdo das
 * outras células para um servidor do atacante — sem aviso nenhum.
 *
 * O que torna isto grave nesta casa é o par de pontas: o texto entra por um
 * formulário PÚBLICO e ANÓNIMO (o simulador de crédito em /simular-credito,
 * onde o nome é validado apenas como `string|max:255`) e sai num ficheiro que
 * é aberto por quem tem acesso total às leads — CEO, SuperAdmin, Super
 * Gestor(a) de Crédito. Escrita não autenticada -> leitura privilegiada.
 * A exportação até escreve um BOM UTF-8 e serve o ficheiro com extensão
 * `.csv` precisamente para o Excel o abrir de imediato: o vetor não é teórico.
 *
 * A DEFESA
 * --------
 * Prefixar a célula com uma plica (`'`). É a resposta padrão e compatível com
 * o Excel: a plica é um marcador de "isto é texto", não é mostrada na célula
 * nem entra no valor copiado, e o utilizador continua a ler o valor original.
 * Isso importa porque há valores LEGÍTIMOS que começam por um caracter
 * perigoso — um telefone português escreve-se `+351912345678`. Escapar com
 * plica mantém-no legível; apagar o `+`, ou rodear o valor de aspas, não.
 *
 * A regra aplica-se a TODAS as colunas, e não só às que hoje parecem de
 * risco: a coluna que alguém acrescentar amanhã não pode reabrir o buraco.
 *
 * Uso:
 *     fputcsv($handle, CsvValue::row([$id, $nome, $email, ...]), ';');
 */
class CsvValue
{
    /**
     * Primeiro caracter que faz um motor de folha de cálculo interpretar a
     * célula como fórmula. O TAB e o CR estão cá porque alguns motores os
     * ignoram como espaço e avaliam o que vem a seguir.
     */
    private const DANGEROUS_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * Devolve o valor seguro para escrever numa célula.
     *
     * `null` passa como `null` (fica célula vazia, e não a string "null");
     * tudo o resto é convertido para string e, se começar por um caracter
     * perigoso, prefixado com uma plica.
     */
    public static function safe(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $string = (string) $value;

        if ($string === '') {
            return $string;
        }

        // A bare negative number («-5000,00», «-2.13») is not a formula, and the
        // plica turned it into text the spreadsheet could not add up (the
        // LF-100244 offer register). Only digits and one decimal separator
        // qualify: «-1+1» still gets the plica.
        if (preg_match('/^-\d+([.,]\d+)?$/', $string)) {
            return $string;
        }

        if (in_array($string[0], self::DANGEROUS_PREFIXES, true)) {
            return "'" . $string;
        }

        return $string;
    }

    /**
     * Aplica safe() a todas as células de uma linha, preservando as chaves.
     *
     * @param  array<int|string, mixed>  $row
     * @return array<int|string, string|null>
     */
    public static function row(array $row): array
    {
        return array_map(static fn ($value) => self::safe($value), $row);
    }
}
