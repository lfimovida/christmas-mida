<?php
// LF-1524 — synthetic FINE PDF generator (fake client "Cliente Teste", fake NIFs 449xxxxxx).
// Usage: php tests/fixtures/fine/make-87p-fines.php <a|b> <out.pdf> [annexPad]
//   a = synthetic-87p-one-fine.pdf (1 CGD FINE, 3 offers + a 4th on page 80), b = synthetic-87p-ten-fines.pdf (10 FINEs, 7 banks).
require $argv[4] ?? __DIR__ . '/../../../vendor/autoload.php';

use Dompdf\Dompdf;

$mode = $argv[1];
$out = $argv[2];
$pad = (int) ($argv[3] ?? 0);

function eur(float $v): string { return number_format($v, 2, ',', '.') . ' €'; }
function pct(float $v): string { return number_format($v, 3, ',', '.') . ' %'; }

function prest(float $p, float $tanPct, int $n): float {
    $i = $tanPct / 100 / 12;
    return $i == 0 ? $p / $n : $p * $i / (1 - pow(1 + $i, -$n));
}

function amort(float $p, float $tan, int $n, string $label): string {
    $pm = prest($p, $tan, $n);
    $h = "<h3>Plano financeiro exemplificativo — $label</h3><table class='t'><tr><th>N.º</th><th>Data</th><th>Capital em dívida</th><th>Juros</th><th>Amortização</th><th>Imposto do Selo s/ juros</th><th>Prestação</th></tr>";
    $bal = $p;
    $d = new DateTime('2026-12-15');
    for ($k = 1; $k <= $n; $k++) {
        $j = $bal * $tan / 100 / 12; $a = $pm - $j; $is = $j * 0.04;
        $h .= '<tr><td>' . $k . '</td><td>' . $d->format('d/m/Y') . '</td><td>' . eur($bal) . '</td><td>' . eur($j) . '</td><td>' . eur($a) . '</td><td>' . eur($is) . '</td><td>' . eur($pm + $is) . '</td></tr>';
        $bal -= $a; $d->modify('+1 month');
    }
    return $h . '</table>';
}

function prose(string $topic, int $paras): string {
    $base = [
        'O Mutuário pode, a todo o tempo, proceder ao reembolso antecipado, total ou parcial, do empréstimo, mediante pré-aviso de dez dias úteis, por escrito, dirigido ao Mutuante. A comissão de reembolso antecipado não pode exceder 0,5 % do capital reembolsado em regime de taxa variável e 2 % em regime de taxa fixa, nos termos do Decreto-Lei n.º 74-A/2017, de 23 de junho.',
        'As condições constantes desta ficha são válidas pelo prazo de 30 dias a contar da data da sua emissão e estão sujeitas à avaliação do imóvel, à análise de risco e à verificação da documentação apresentada pelo Mutuário, que declara ter recebido a presente informação em suporte duradouro.',
        'A taxa de juro nominal resulta da soma do indexante com o spread contratado. Sempre que o indexante assuma valor negativo, a taxa de juro corresponde ao spread, não podendo ser inferior a zero. O indexante é revisto semestralmente na data de vencimento da prestação, com base na média aritmética simples das cotações diárias do mês anterior.',
        'O incumprimento das obrigações decorrentes do contrato pode ter consequências graves, incluindo a venda executiva do imóvel hipotecado. Em caso de mora, acrescem aos juros remuneratórios juros moratórios à taxa de 3 % ao ano, nos termos legais, sem prejuízo da integração no PERSI.',
        'O Mutuário obriga-se a manter em vigor, durante todo o prazo do contrato, um seguro multirriscos sobre o imóvel hipotecado, pelo valor de reconstrução, no qual o Mutuante figure como credor hipotecário, podendo o Mutuário contratá-lo junto de qualquer segurador à sua escolha.',
        'Todas as comunicações serão efetuadas em língua portuguesa. O contrato fica sujeito à lei portuguesa. Em caso de litígio, o Mutuário pode recorrer às entidades de resolução alternativa de litígios ou apresentar reclamação junto do Banco de Portugal, através do Portal do Cliente Bancário.',
    ];
    $h = "<h3>$topic</h3>";
    for ($k = 0; $k < $paras; $k++) {
        $h .= '<p>' . ($k + 1) . '. ' . $base[$k % count($base)] . ' ' . $base[($k + 2) % count($base)] . '</p>';
    }
    return $h;
}

/** One FINE (Instrução BdP 19/2017, Anexo I, Parte A) for one bank and its scenarios. */
function fine(array $bank, array $scen, int $withAmort, int $detail): string {
    $client = 'Cliente Teste';
    $nif = $bank['nif_cliente'];
    $h = "<div class='pb'></div><h1>FICHA DE INFORMAÇÃO NORMALIZADA EUROPEIA (FINE)</h1>"
        . "<p class='c'>Crédito à habitação e contratos conexos — Instrução do Banco de Portugal n.º 19/2017</p>"
        . "<p>Data de emissão: {$bank['data']} · Válida até: {$bank['validade']} · Proposta n.º {$bank['proposta']}</p>"
        . "<p>Mutuário: <b>$client</b> · NIF $nif · Morada: Rua de Exemplo, 123, 4000-000 Porto</p>"
        . "<p>O presente documento foi elaborado em {$bank['data']} para {$client} com base nas informações prestadas até à data e nas atuais condições do mercado financeiro.</p>"
        . "<h2>1. Mutuante</h2><table class='k'><tr><td>Mutuante</td><td>{$bank['nome']}</td></tr><tr><td>Sede</td><td>{$bank['sede']}</td></tr><tr><td>Contacto</td><td>{$bank['tel']} · {$bank['site']}</td></tr><tr><td>NIPC</td><td>{$bank['nipc']}</td></tr></table>"
        . "<h2>2. Intermediário de crédito</h2><p>Grupo L&amp;F — Intermediário de crédito vinculado, registado no Banco de Portugal sob o n.º 0000 (dados fictícios para teste).</p>"
        . "<h2>3. Principais características do empréstimo</h2><table class='k'>"
        . "<tr><td>Finalidade</td><td>Aquisição de habitação própria permanente</td></tr>"
        . "<tr><td>Valor de aquisição do imóvel</td><td>" . eur($bank['aquisicao']) . "</td></tr>"
        . "<tr><td>Valor estimado de avaliação</td><td>" . eur($bank['avaliacao']) . "</td></tr>"
        . "<tr><td>Montante do empréstimo</td><td>" . eur($scen[0]['montante']) . "</td></tr>"
        . "<tr><td>Duração do empréstimo</td><td>" . ($scen[0]['prazo'] / 12) . " anos (" . $scen[0]['prazo'] . " meses)</td></tr>"
        . "<tr><td>Moeda</td><td>EUR</td></tr><tr><td>Tipo de garantia</td><td>Hipoteca do imóvel a adquirir</td></tr></table>";
    $h .= "<h2>4. Taxa de juro e outros custos</h2><p>A presente FINE descreve " . count($scen) . " ofertas alternativas. Cada oferta é apresentada separadamente.</p>";
    foreach ($scen as $i => $s) {
        $tan = $s['tipo'] === 'fixa' || $s['tipo'] === 'mista' ? $s['taxa_fixa'] : $s['euribor'] + $s['spread'];
        $pm = prest($s['montante'], $tan, $s['prazo']);
        $h .= "<h3>Oferta " . ($i + 1) . " — {$s['nome']}</h3><table class='k'>"
            . "<tr><td>Regime de taxa</td><td>{$s['regime']}</td></tr>"
            . ($s['tipo'] === 'mista' || $s['tipo'] === 'fixa' ? "<tr><td>Período de taxa fixa</td><td>{$s['fixa_meses']} meses</td></tr><tr><td>Taxa fixa contratada</td><td>" . pct($s['taxa_fixa']) . "</td></tr>" : '')
            . ($s['tipo'] !== 'fixa' ? "<tr><td>Indexante</td><td>{$s['indexante']} (" . pct($s['euribor']) . " em {$bank['data']})</td></tr><tr><td>Spread base</td><td>" . pct($s['spread'] + 0.6) . "</td></tr><tr><td>Redução do spread base (produtos associados)</td><td>" . pct(0.6) . "</td></tr><tr><td>Spread contratado</td><td>" . pct($s['spread']) . "</td></tr>" : '')
            . "<tr><td>TAN contratada (período inicial)</td><td>" . pct($tan) . "</td></tr>"
            . "<tr><td>TAEG</td><td>" . pct($tan + 0.42) . "</td></tr>"
            . "<tr><td>Montante total imputado ao consumidor</td><td>" . eur($pm * $s['prazo'] * 1.04) . "</td></tr>"
            . "<tr><td>Comissão de avaliação</td><td>" . eur($bank['avaliacao_fee']) . " (inclui Imposto do Selo)</td></tr>"
            . "<tr><td>Comissão de dossier / formalização</td><td>" . eur($bank['dossier_fee']) . " (inclui Imposto do Selo)</td></tr></table>";
    }
    $h .= "<h2>5. Periodicidade e número de prestações</h2><p>Prestações mensais, constantes de capital e juros, num total de {$scen[0]['prazo']} prestações, vencendo-se a primeira um mês após a data da escritura.</p>";
    $h .= "<h2>6. Montante de cada prestação</h2><table class='t'><tr><th>Oferta</th><th>TAN</th><th>Prestação inicial</th><th>Imposto do Selo</th><th>Prestação total</th></tr>";
    foreach ($scen as $i => $s) {
        $tan = $s['tipo'] === 'fixa' || $s['tipo'] === 'mista' ? $s['taxa_fixa'] : $s['euribor'] + $s['spread'];
        $pm = prest($s['montante'], $tan, $s['prazo']);
        $h .= "<tr><td>" . ($i + 1) . " — {$s['nome']}</td><td>" . pct($tan) . "</td><td>" . eur($pm) . "</td><td>" . eur($pm * 0.01) . "</td><td>" . eur($pm * 1.01) . "</td></tr>";
    }
    $h .= "</table><p>Ilustração: se o indexante subir 1 ponto percentual, a prestação da oferta 1 passa a " . eur(prest($scen[0]['montante'], $scen[0]['euribor'] + $scen[0]['spread'] + 1, $scen[0]['prazo'])) . ". Este valor é meramente ilustrativo.</p>";
    $h .= "<h2>7. Tabela de amortização exemplificativa</h2><p>Consta do Anexo, para cada oferta.</p>";
    $h .= "<h2>8. Obrigações adicionais</h2><p>Seguro multirriscos do imóvel exigido: valor médio anual " . eur($bank['multirriscos']) . ". Domiciliação do ordenado; cartão de crédito; seguro de vida (prémio indicativo " . eur(31.2) . "/mês, não incluído).</p>"
        . "<h3>Transmissão do imóvel — impostos e outros custos</h3><table class='k'><tr><td>IMT</td><td>" . eur($bank['imt']) . "</td></tr><tr><td>Imposto do Selo sobre a aquisição (0,8 %)</td><td>" . eur($bank['aquisicao'] * 0.008) . "</td></tr><tr><td>Imposto do Selo sobre o crédito (0,6 %)</td><td>" . eur($scen[0]['montante'] * 0.006) . "</td></tr><tr><td>Registos predial e hipoteca</td><td>" . eur(375) . "</td></tr><tr><td>Documento particular autenticado / Casa Pronta</td><td>" . eur(700) . "</td></tr></table>";
    $h .= "<h2>9. Reembolso antecipado</h2>" . prose('Condições do reembolso antecipado', 2 + $detail);
    $h .= "<h2>10. Flexibilidade</h2><p>Não aplicável.</p><h2>11. Outros direitos do mutuário</h2>" . prose('Direito de reflexão e de livre revogação', 1 + $detail);
    $h .= "<h2>12. Reclamações</h2><p>Livro de reclamações; Portal do Cliente Bancário do Banco de Portugal.</p><h2>13. Incumprimento</h2>" . prose('Consequências do incumprimento', 1 + $detail);
    $h .= "<h2>14. Informações adicionais</h2>" . prose('Lei aplicável e língua', 1 + $detail);
    if ($withAmort) {
        foreach ($scen as $i => $s) {
            if ($withAmort === 1 && $i > 0) { break; }
            $tan = $s['tipo'] === 'fixa' || $s['tipo'] === 'mista' ? $s['taxa_fixa'] : $s['euribor'] + $s['spread'];
            $h .= "<div class='pb'></div>" . amort($s['montante'], $tan, $s['prazo'], 'Oferta ' . ($i + 1) . ' — ' . $s['nome'] . ' — ' . $bank['nome']);
        }
    }
    return $h;
}

function sc(string $tipo, float $m, int $prazo, float $spread, float $eur, float $tf = 0, int $tfm = 0): array {
    $names = ['variavel_6m' => ['Taxa variável Euribor 6M', 'Taxa variável', 'Euribor a 6 meses'], 'variavel_12m' => ['Taxa variável Euribor 12M', 'Taxa variável', 'Euribor a 12 meses'], 'mista' => ['Taxa mista', 'Taxa mista (fixa e depois variável)', 'Euribor a 12 meses'], 'fixa' => ['Taxa fixa', 'Taxa fixa durante todo o prazo', '']];
    $t = in_array($tipo, ['variavel_6m', 'variavel_12m']) ? $tipo : $tipo;
    return ['tipo' => $t === 'variavel_6m' || $t === 'variavel_12m' ? 'variavel' : $t, 'nome' => $names[$tipo][0], 'regime' => $names[$tipo][1], 'indexante' => $names[$tipo][2], 'montante' => $m, 'prazo' => $prazo, 'spread' => $spread, 'euribor' => $eur, 'taxa_fixa' => $tf, 'fixa_meses' => $tfm];
}

$banks = [
    ['nome' => 'Caixa Geral de Depósitos, S.A.', 'sede' => 'Av. João XXI, 63, Lisboa', 'tel' => '217 900 790', 'site' => 'www.cgd.pt', 'nipc' => '500960046'],
    ['nome' => 'Banco Comercial Português, S.A. (Millennium bcp)', 'sede' => 'Praça D. João I, 28, Porto', 'tel' => '707 502 424', 'site' => 'www.millenniumbcp.pt', 'nipc' => '501525882'],
    ['nome' => 'Banco Santander Totta, S.A.', 'sede' => 'Rua Áurea, 88, Lisboa', 'tel' => '217 807 364', 'site' => 'www.santander.pt', 'nipc' => '500844321'],
    ['nome' => 'Novo Banco, S.A.', 'sede' => 'Av. da Liberdade, 195, Lisboa', 'tel' => '218 839 999', 'site' => 'www.novobanco.pt', 'nipc' => '513204016'],
    ['nome' => 'Banco BPI, S.A.', 'sede' => 'Av. da Boavista, 1117, Porto', 'tel' => '226 207 070', 'site' => 'www.bancobpi.pt', 'nipc' => '501214534'],
    ['nome' => 'Caixa Central de Crédito Agrícola Mútuo, C.R.L.', 'sede' => 'Rua Castilho, 233, Lisboa', 'tel' => '213 809 900', 'site' => 'www.creditoagricola.pt', 'nipc' => '501464301'],
    ['nome' => 'Bankinter, S.A. — Sucursal em Portugal', 'sede' => 'Praça Marquês de Pombal, 13, Lisboa', 'tel' => '211 140 520', 'site' => 'www.bankinter.pt', 'nipc' => '980547490'],
];
foreach ($banks as $k => &$b) {
    $b += ['data' => '20/10/2026', 'validade' => '19/11/2026', 'proposta' => 'TST-' . (1000 + $k), 'nif_cliente' => '449' . str_pad((string) (100000 + $k * 137), 6, '0', STR_PAD_LEFT),
        'aquisicao' => 250000, 'avaliacao' => 262000 + $k * 1000, 'avaliacao_fee' => 260 + $k * 10, 'dossier_fee' => 300 + $k * 25, 'multirriscos' => 180 + $k * 12.5, 'imt' => 3542.02];
}
unset($b);

$css = '<style>body{font-family:DejaVu Sans;font-size:8.5pt} h1{font-size:13pt} h2{font-size:10.5pt;margin:8px 0 4px} h3{font-size:9.5pt} .c{text-align:center} table{border-collapse:collapse;width:100%} td,th{border:0.5px solid #999;padding:2px 4px} .pb{page-break-before:always} p{margin:3px 0}</style>';
$body = '';

if ($mode === 'a') {
    // One FINE (CGD, 3 offers) + long annexes; a 4th offer (taxa fixa) is in an annex near the END.
    $s = [sc('variavel_6m', 200000, 360, 0.85, 2.112), sc('variavel_12m', 200000, 360, 0.80, 2.187), sc('mista', 200000, 360, 0.80, 2.187, 2.95, 60)];
    $body .= fine($banks[0], $s, 2, 6);
    $body .= "<div class='pb'></div><h1>ANEXO II — Condições Gerais do Contrato de Mútuo com Hipoteca</h1>" . prose('Cláusulas gerais', 60 + $pad);
    $body .= "<div class='pb'></div><h1>ANEXO III — Oferta complementar em taxa fixa (parte integrante desta FINE)</h1><p>Mutuante: Caixa Geral de Depósitos, S.A. · Mutuário: Cliente Teste · Proposta TST-1000</p>";
    $f = sc('fixa', 200000, 360, 0, 0, 3.40, 360);
    $pm = prest(200000, 3.40, 360);
    $body .= "<h3>Oferta 4 — Taxa fixa</h3><table class='k'><tr><td>Regime de taxa</td><td>Taxa fixa durante todo o prazo (360 meses)</td></tr><tr><td>Taxa fixa contratada</td><td>3,400 %</td></tr><tr><td>TAN contratada</td><td>3,400 %</td></tr><tr><td>TAEG</td><td>3,820 %</td></tr><tr><td>Montante do empréstimo</td><td>200.000,00 €</td></tr><tr><td>Prestação inicial</td><td>" . eur($pm) . "</td></tr></table>" . amort(200000, 3.40, 360, 'Oferta 4 — Taxa fixa — CGD');
} else {
    // ~10 separate FINEs from 7 banks, each 2-3 offers, no long annexes.
    $plan = [[0, ['variavel_6m', 'mista']], [1, ['variavel_12m', 'mista', 'fixa']], [2, ['variavel_6m', 'mista']], [3, ['variavel_12m', 'fixa']], [4, ['variavel_6m', 'variavel_12m', 'mista']],
        [5, ['variavel_6m', 'mista']], [6, ['variavel_12m', 'mista']], [1, ['variavel_6m']], [3, ['mista']], [0, ['fixa']]];
    foreach ($plan as $n => [$bi, $types]) {
        $sc = [];
        foreach ($types as $t) {
            $spread = 0.7 + 0.05 * $bi + 0.01 * $n;
            $sc[] = sc($t, 180000 + 5000 * $n, 360 - 12 * ($n % 3), $spread, $t === 'variavel_6m' ? 2.112 : 2.187, 2.85 + 0.05 * $bi, $t === 'fixa' ? 360 - 12 * ($n % 3) : 60 + 12 * ($n % 3));
        }
        $bank = $banks[$bi];
        $bank['proposta'] = 'TST-B' . (200 + $n);
        $body .= fine($bank, $sc, $n % 2 === 0 ? 1 : 0, 2 + ($pad > 0 ? $pad : 0));
    }
}

$dompdf = new Dompdf(['defaultFont' => 'DejaVu Sans']);
$dompdf->loadHtml('<html><head><meta charset="utf-8">' . $css . '</head><body>' . preg_replace('/^<div class=.pb.><\/div>/', '', $body) . '</body></html>');
$dompdf->setPaper('A4');
$dompdf->render();
file_put_contents($out, $dompdf->output());
