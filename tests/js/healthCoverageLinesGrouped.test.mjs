// LF-100303 — uma cobertura de VÁRIAS linhas comerciais tem uma caixa POR LINHA,
// e as N caixas são UMA opção.
//
// O DEFEITO: o código 23 («Internacional») são quatro linhas comerciais e o
// código 4 são duas (Morte por Acidente + Ambulatório em Caso de Acidente). O
// ecrã desenhava UMA caixa na primeira linha e nenhuma nas outras, todas com a
// mesma margem e o mesmo tamanho de letra. Ausência de caixa lê-se como «não se
// pode escolher isto», não como «pertence à de cima»: o cliente marcou «Morte
// por Acidente», viu a linha de baixo sem caixa e reportou, em vídeo, que «a
// cobertura de baixo também está a ser selecionada». Não conseguia ver que era
// a mesma cobertura.
//
// A CORREÇÃO espelha o simulador da própria Real Vida, que ele tinha aberto ao
// lado: uma caixa por linha; marcar qualquer uma marca o grupo todo. A ligação
// fica VISÍVEL (marcam-se juntas) em vez de implícita (a caixa que falta).
//
// O QUE ESTE FICHEIRO PROVA — e porque são precisas as cinco partes:
//   A. Uma cobertura de N linhas rende N caixas, TODAS com o `id` da MESMA
//      chave de opção, cada uma com o seu <label for>, dentro de um <fieldset>
//      cuja <legend> diz que marcar uma marca todas.
//   B. Carregar na caixa da linha 3 alterna o GRUPO: as N ficam marcadas;
//      carregar noutra desmarca as N.
//   C. O prémio soma a cobertura UMA vez — N caixas visíveis não são N
//      coberturas pagas.
//   D. Uma cobertura de UMA linha continua a ter uma caixa, com o `id` de sempre.
//   E. A matriz de exclusões atua sobre o grupo: marcar Consultas (46) desmarca
//      as DUAS caixas do código 4, e a linha 2 do código 4 desmarca Consultas.
//
// CONTROLO POSITIVO: uma implementação que desenhasse uma caixa por linha mas
// com estado INDEPENDENTE por linha passava em A e em D. É B (só uma ficava
// marcada) e C (o preço não mexia, ou mexia N vezes) que a apanham. Foi mutado
// para o provar — ver o PR.
//
//   node tests/js/healthCoverageLinesGrouped.test.mjs

import React from "react";
import { loadComponent, renderPage, plain } from "./renderPage.mjs";
import { render, act } from "./reactHarness.mjs";
import { healthCoverageLines } from "../../resources/js/lib/healthCoverageCatalog.js";

let failures = 0;
function assert(cond, msg) {
    if (!cond) {
        console.error("  FAIL:", msg);
        failures++;
    } else {
        console.log("  ok:", msg);
    }
}

// ---------------------------------------------------------------------------
// A resposta real da API (LF-100173 §2.1), só o Completo: é o plano em que as
// duas coberturas de várias linhas estão à venda. Os prémios são anuais.
// ---------------------------------------------------------------------------
const cob = (codigo, descricao, capital, premioTotal) => ({ codigo, descricao, capital, premioTotal });
const PREMIO_INTERNACIONAL = 24.25;
const PREMIO_MORTE = 29.11;
const PREMIO_ESTOMATOLOGIA = 145.53;
const plano = {
    tipo: 41,
    premioTotal: 403.9,
    coberturasObrigatorias: [
        cob(0, "COBERTURA PRINCIPAL", 0, 332.35),
        cob(19, "CMP SAUDE 3", 0, 6.06),
        cob(22, "PARTO", 0, 65.49),
    ],
    coberturasOpcionais: [
        cob(4, "MORTE POR ACIDENTE", 0, PREMIO_MORTE),
        cob(23, "INTERNACIONAL", 0, PREMIO_INTERNACIONAL),
        cob(42, "AMBULATORIO", 1000, 291.21),
        cob(46, "CONSULTAS", 0, 157.66),
        cob(43, "ESTOMATOLOGIA", 250, PREMIO_ESTOMATOLOGIA),
        cob(45, "DENTINET", 0, 58.21),
    ],
};
const data = { numberOfPeople: 1, opcoesPlano: [plano] };

const linhasDe = (codigo) => healthCoverageLines(41, plano.coberturasOpcionais.find((c) => c.codigo === codigo)).linhas;
assert(linhasDe(23).length === 4, "premissa: o código 23 são 4 linhas comerciais");
assert(linhasDe(4).length === 2, "premissa: o código 4 são 2 linhas comerciais");
assert(linhasDe(43).length === 1, "premissa: o código 43 é 1 linha (o controlo de D)");

const SimulatorHealthResult = await loadComponent("Components/Simulator/SimulatorHealthResult.jsx");

// ===========================================================================
console.log("\n-- A. N linhas → N caixas, UMA chave, cada uma com o seu nome --");
// ===========================================================================
const html = renderPage(SimulatorHealthResult, { data, isPublic: false });
const attr = (tag, name) => {
    const m = tag.match(new RegExp(`\\s${name}="([^"]*)"`));
    return m ? m[1] : null;
};

const fieldsets = html.match(/<fieldset\b[^>]*>[\s\S]*?<\/fieldset>/g) || [];
const grupo = (nome) => fieldsets.find((f) => f.includes(nome));
const caixasDe = (bloco) => (bloco.match(/<input\b[^>]*type="checkbox"[^>]*>/g) || []);
const labelsDe = (bloco) => (bloco.match(/<label\b[^>]*>[\s\S]*?<\/label>/g) || []);
const chaveDe = (id) => id.replace(/^cobertura-/, "").replace(/-linha-\d+$/, "");

for (const [codigo, primeiraLinha, premio] of [
    [23, "Segunda Opinião Médica Internacional", PREMIO_INTERNACIONAL],
    [4, "Morte por Acidente", PREMIO_MORTE],
]) {
    const n = linhasDe(codigo).length;
    const bloco = grupo(primeiraLinha);
    assert(Boolean(bloco), `o código ${codigo} é um <fieldset>`);
    const caixas = caixasDe(bloco);
    assert(caixas.length === n, `o código ${codigo} rende ${n} caixas, uma por linha (vi ${caixas.length})`);
    const ids = caixas.map((t) => attr(t, "id"));
    assert(ids.every(Boolean) && new Set(ids).size === n, `…com ${n} id distintos (${ids.join(" ")})`);
    const chaves = new Set(ids.map(chaveDe));
    assert(chaves.size === 1 && chaves.has(`41-${codigo}-0`), `…todos da MESMA opção 41-${codigo}-0 (vi ${[...chaves].join(", ")})`);
    // Cada linha tem o SEU <label for>: é o que dá a cada caixa o nome da sua
    // linha, em vez de uma caixa só com as N linhas concatenadas.
    const labels = labelsDe(bloco);
    assert(labels.length === n, `…e ${n} <label>, um por linha (vi ${labels.length})`);
    labels.forEach((label, i) => {
        const linha = linhasDe(codigo)[i];
        assert(attr(label, "for") === ids[i], `linha ${i + 1}: o <label for> aponta para a sua caixa (${ids[i]})`);
        const texto = plain(label);
        assert(texto.startsWith(linha.nome), `linha ${i + 1}: o nome da caixa é «${linha.nome}»`);
        const outras = linhasDe(codigo).filter((_, j) => j !== i).map((l) => l.nome);
        assert(!outras.some((o) => texto.includes(o)), `linha ${i + 1}: e só o dela, não as outras ${n - 1}`);
    });
    // A legenda é o que diz a um leitor de ecrã que isto é UMA cobertura.
    const legenda = (bloco.match(/<legend\b[^>]*>([\s\S]*?)<\/legend>/) || [])[1];
    assert(Boolean(legenda), `o código ${codigo} tem <legend>`);
    assert(/sr-only/.test((bloco.match(/<legend\b[^>]*>/) || [""])[0]), "…só para leitores de ecrã (não muda o layout)");
    assert(/marcar uma marca todas/.test(plain(legenda)), "…e diz que marcar uma marca todas");
    assert(linhasDe(codigo).every((l) => plain(legenda).includes(l.nome)), "…e nomeia as N linhas");
}

// Ids únicos no ecrã inteiro — a regra de sempre (LF-100172), agora com sufixo.
const todosIds = (html.match(/<input\b[^>]*type="checkbox"[^>]*>/g) || []).map((t) => attr(t, "id"));
assert(new Set(todosIds).size === todosIds.length, `os ${todosIds.length} id do ecrã são únicos`);
const todosFor = (html.match(/<label\b[^>]*>/g) || []).map((t) => attr(t, "for"));
assert(todosIds.every((id) => todosFor.includes(id)), "toda a caixa do ecrã tem um <label for>");

// ===========================================================================
console.log("\n-- B. carregar na linha 3 alterna o GRUPO --");
// ===========================================================================
const raiz = render(React.createElement(SimulatorHealthResult, { data, isPublic: false }));

const textos = (node, saco = []) => {
    if (node?.text !== undefined) saco.push(node.text);
    for (const f of node?.children ?? []) textos(f, saco);
    return saco;
};
const caixas = (node, saco = []) => {
    if (node?.type === "input" && node?.props?.type === "checkbox") saco.push(node);
    for (const f of node?.children ?? []) caixas(f, saco);
    return saco;
};
const doGrupo = (codigo) => caixas(raiz).filter((c) => chaveDe(c.props.id) === `41-${codigo}-0`);
const preco = () => {
    const m = textos(raiz).join(" ").match(/(\d{1,3},\d{2})(?=\s*€)/);
    return m ? Number(m[1].replace(",", ".")) : null;
};
const carregar = (caixa) => act(() => caixa.props.onChange());
const marcadas = (lista) => lista.filter((c) => c.props.checked === true).length;

assert(doGrupo(23).length === 4, `montado, o Internacional tem 4 caixas (vi ${doGrupo(23).length})`);
assert(marcadas(doGrupo(23)) === 0, "à partida nenhuma está marcada");

const base = preco();
assert(base !== null, `o cartão mostra um preço (${base} €)`);

carregar(doGrupo(23)[2]); // a TERCEIRA linha — não a primeira, que é a que tinha caixa antes
assert(marcadas(doGrupo(23)) === 4, `carregar na linha 3 marca as 4 (vi ${marcadas(doGrupo(23))} marcadas)`);
assert(marcadas(doGrupo(4)) === 0, "…e não toca no outro grupo");

carregar(doGrupo(23)[0]); // outra linha do mesmo grupo desmarca o grupo
assert(marcadas(doGrupo(23)) === 0, `carregar na linha 1 desmarca as 4 (vi ${marcadas(doGrupo(23))} marcadas)`);

carregar(doGrupo(4)[1]); // a segunda linha do código 4 — a que o cliente viu sem caixa
assert(marcadas(doGrupo(4)) === 2, `o código 4: carregar na linha 2 marca as 2 (vi ${marcadas(doGrupo(4))})`);
carregar(doGrupo(4)[1]);
assert(marcadas(doGrupo(4)) === 0, "…e voltar a carregar desmarca as 2");

// ===========================================================================
console.log("\n-- C. o prémio soma a cobertura UMA vez --");
// ===========================================================================
assert(Math.abs(preco() - base) < 0.005, `tudo desmarcado, o preço é o do plano (${preco()} €)`);

carregar(doGrupo(23)[3]);
const esperado = base + PREMIO_INTERNACIONAL / 12;
assert(
    Math.abs(preco() - esperado) < 0.005,
    `4 caixas marcadas somam o Internacional UMA vez: ${base} → ${preco()} (esperado ${esperado.toFixed(2)}, ×4 seria ${(base + (4 * PREMIO_INTERNACIONAL) / 12).toFixed(2)})`,
);
// Uma segunda caixa do mesmo grupo é a mesma opção: alterna, não acumula.
carregar(doGrupo(23)[1]);
assert(Math.abs(preco() - base) < 0.005, `carregar noutra caixa do grupo tira a cobertura, não a soma outra vez (${preco()} €)`);

carregar(doGrupo(4)[0]);
carregar(doGrupo(23)[2]);
const ambos = base + (PREMIO_MORTE + PREMIO_INTERNACIONAL) / 12;
assert(Math.abs(preco() - ambos) < 0.005, `os dois grupos marcados somam cada um UMA vez (${preco()} €, esperado ${ambos.toFixed(2)})`);
assert(marcadas(doGrupo(4)) === 2 && marcadas(doGrupo(23)) === 4, "…com as 2 + 4 caixas marcadas");

// ===========================================================================
console.log("\n-- D. uma cobertura de UMA linha não mudou --");
// O controlo é a Estomatologia 250 €: uma linha, e fora do grupo de exclusão
// dos códigos 4/42/46 — o Ambulatório Consultas (46) serviria de controlo da
// forma mas não do preço, porque marcá-lo desmarca o código 4 (matriz da RVS).
// ===========================================================================
const estomatologia = caixas(raiz).filter((c) => chaveDe(c.props.id) === "41-43-250");
assert(estomatologia.length === 1, `o código 43 continua a ter 1 caixa (vi ${estomatologia.length})`);
assert(estomatologia[0].props.id === "cobertura-41-43-250", `…com o id de sempre, sem sufixo de linha (${estomatologia[0].props.id})`);
assert(!fieldsets.some((f) => f.includes("Estomatologia")), "…e não é um <fieldset>");
const labelEstomatologia = (html.match(/<label\b[^>]*for="cobertura-41-43-250"[^>]*>/) || [])[0];
assert(Boolean(labelEstomatologia), "…o seu <label for> continua a existir");
assert(
    ["p-2", "pl-8", "pr-2", "relative", "block", "cursor-pointer"].every((c) => (attr(labelEstomatologia, "class") || "").split(/\s+/).includes(c)),
    "…com as classes de sempre (o próprio <label> é o contentor da linha)",
);
carregar(estomatologia[0]);
assert(estomatologia[0].props.checked === true || caixas(raiz).find((c) => c.props.id === "cobertura-41-43-250").props.checked === true, "…marca-se");
assert(
    Math.abs(preco() - (ambos + PREMIO_ESTOMATOLOGIA / 12)) < 0.005,
    `…e continua a somar o seu prémio, com os dois grupos ainda marcados (${preco()} €, esperado ${(ambos + PREMIO_ESTOMATOLOGIA / 12).toFixed(2)})`,
);
assert(marcadas(doGrupo(4)) === 2 && marcadas(doGrupo(23)) === 4, "…sem mexer nos grupos");

// ===========================================================================
console.log("\n-- E. a matriz de exclusões atua sobre o GRUPO --");
// No Completo o código 4 está no mesmo grupo de exclusão que o Ambulatório
// Consultas (46): marcar um desmarca o outro. Com N caixas, a exclusão tem de
// apagar as N — uma caixa que ficasse marcada depois de a cobertura sair do
// preço era um cliente a julgar que a tem.
// ===========================================================================
const PREMIO_CONSULTAS = 157.66;
const consultas = () => caixas(raiz).find((c) => c.props.id === "cobertura-41-46-0");
assert(Boolean(consultas()), "o Ambulatório Consultas (46) tem a sua caixa");
assert(marcadas(doGrupo(4)) === 2, "à partida (âncora) as 2 caixas do código 4 estão marcadas");
const antesDaExclusao = preco();

carregar(consultas());
assert(consultas().props.checked === true, "marcar Consultas marca-a");
assert(marcadas(doGrupo(4)) === 0, `…e desmarca AS DUAS caixas do código 4 (vi ${marcadas(doGrupo(4))} marcadas)`);
assert(marcadas(doGrupo(23)) === 4, "…sem tocar no Internacional, que não está no grupo");
// O esperado parte do valor EXATO de antes (o do fim de D), não do preço já
// arredondado no ecrã: somar 10,7125 € a um valor arredondado junta dois meios
// cêntimos de erro. Aqui o exato é 731,34 / 12 = 60,945 €, que se escreve
// «60,95» como o round() do PHP (LF-100328, revisão do PR #391).
const antesExato = ambos + PREMIO_ESTOMATOLOGIA / 12;
assert(Math.abs(antesDaExclusao - antesExato) <= 0.005 + 1e-9, `âncora: o preço de antes é o do fim de D (${antesDaExclusao} €)`);
const depoisExato = antesExato + (PREMIO_CONSULTAS - PREMIO_MORTE) / 12;
assert(
    Math.abs(preco() - depoisExato) <= 0.005 + 1e-9,
    `…e o preço troca a Morte por Acidente pelas Consultas (${preco()} €, esperado ${depoisExato})`,
);

carregar(doGrupo(4)[1]); // a linha 2 — a que não tinha caixa antes
assert(marcadas(doGrupo(4)) === 2, `carregar na linha 2 do código 4 marca as 2 (vi ${marcadas(doGrupo(4))})`);
assert(consultas().props.checked === false, "…e desmarca as Consultas pela mesma regra");
assert(Math.abs(preco() - antesDaExclusao) < 0.005, `…e o preço volta ao de antes (${preco()} €)`);

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed`);
    process.exit(1);
}
console.log("\nAll grouped-coverage-lines assertions passed.");
