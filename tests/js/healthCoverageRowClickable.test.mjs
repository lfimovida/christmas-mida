// LF-100172 — a linha inteira de uma cobertura opcional tem de ser o comando.
//
// Uma colega reportou «continua a não dar para selecionar a cobertura». A
// máquina de seleção está correta (ver healthOptionSelection.test.mjs): o que
// falhava era o ALVO. A linha era um <div> sem onClick e a caixa de seleção não
// tinha `id`, por isso nenhum <label for> lhe podia estar ligado — só os 26x26
// px da própria caixa reagiam ao clique. Clicar no nome da cobertura não fazia
// nada e parecia que a seleção estava partida.
//
// Este teste renderiza o componente real com uma resposta da API com a forma
// verdadeira e verifica a LIGAÇÃO que torna a linha clicável:
//   - toda a caixa de seleção opcional tem `id`;
//   - existe um <label for> que a referencia;
//   - esses `id` são ÚNICOS entre os três cartões de plano no ecrã (o erro que
//     um `id` pelo índice da linha reintroduziria em silêncio);
//   - as coberturas OBRIGATÓRIAS continuam a ser só texto, sem caixa nem label;
//   - o <label> herda as classes da linha antiga (sem mudança de layout).
//
//   node tests/js/healthCoverageRowClickable.test.mjs

import { loadComponent, renderPage } from "./renderPage.mjs";

let failures = 0;
function assert(cond, msg) {
    if (!cond) {
        console.error("  FAIL:", msg);
        failures++;
    } else {
        console.log("  ok:", msg);
    }
}

// Forma real da resposta do Real Vida (POST /publico/simular/saude): três
// planos, cada um com coberturas obrigatórias e opcionais. As chaves das
// opcionais são `tipo-código-capital`, os códigos repetem-se de plano para
// plano — é daí que vem o risco de colisão de `id`.
const opcionais = [
    { codigo: 4, descricao: "MORTE POR ACIDENTE", capital: 0, premioTotal: 12 },
    { codigo: 42, descricao: "AMBULATORIO", capital: 1000, premioTotal: 60 },
    { codigo: 42, descricao: "AMBULATORIO", capital: 2000, premioTotal: 96 },
    { codigo: 43, descricao: "ESTOMATOLOGIA", capital: 250, premioTotal: 24 },
    { codigo: 43, descricao: "ESTOMATOLOGIA", capital: 500, premioTotal: 40 },
    { codigo: 45, descricao: "DENTINET", capital: 0, premioTotal: 18 },
];
const obrigatorias = [
    { codigo: 1, descricao: "HOSPITALIZACAO", capital: 25000, premioTotal: 180 },
    { codigo: 2, descricao: "PARTO", capital: 3000, premioTotal: 40 },
];
const plano = (tipo, melhorOpcao = false) => ({
    tipo,
    melhorOpcao,
    premioComercial: 220,
    premioTotal: 220,
    coberturasObrigatorias: obrigatorias.map((c) => ({ ...c })),
    coberturasOpcionais: opcionais.map((c) => ({ ...c })),
});
const data = {
    numberOfPeople: 1,
    opcoesPlano: [plano(40), plano(41, true), plano(42)],
};

// O cenário tem de ser mesmo o perigoso: três cartões ao mesmo tempo, cada um
// com as mesmas posições de linha. Sem isto, um `id` pelo índice passaria.
assert(data.opcoesPlano.length === 3, "o fixture tem os três planos no ecrã");
assert(
    data.opcoesPlano.every((p) => p.coberturasOpcionais.length === opcionais.length),
    "os três planos repetem as mesmas posições de linha (índice 0 existe três vezes)",
);

const SimulatorHealthResult = await loadComponent("Components/Simulator/SimulatorHealthResult.jsx");
const html = renderPage(SimulatorHealthResult, { data, isPublic: false });

// --- leitura do HTML ------------------------------------------------------
const attr = (tag, name) => {
    const m = tag.match(new RegExp(`\\s${name}="([^"]*)"`));
    return m ? m[1] : null;
};
const tags = (name) => html.match(new RegExp(`<${name}\\b[^>]*>`, "g")) || [];

const checkboxes = tags("input").filter((t) => attr(t, "type") === "checkbox");
const labels = tags("label");
const ids0 = () => checkboxes.map((t) => attr(t, "id"));

// Seis linhas por cartão nos planos 40 e 41 — mas não no Total: lá, os códigos
// 4 (Morte por Acidente) e 42 (Ambulatório, nos dois capitais) já vêm no prémio
// e deixaram de ser oferecidos (LF-100173 §8 pergunta 4; a prova de que é a
// decisão certa está em `healthTotalIncluidas.test.mjs`, esta linha só conta).
// Sobram lá as três de Estomatologia/Dentinet.
//
// O perigo que ESTE ficheiro testa — três cartões com as mesmas posições de
// linha — não se perde com isso: os planos 40 e 41 continuam a repetir as seis
// posições um do outro, que é quanto basta para um `id` pelo índice colidir.
const INCLUIDAS_NO_TOTAL = [4, 42];
const noTotal = opcionais.filter((c) => !INCLUIDAS_NO_TOTAL.includes(c.codigo)).length;
const esperadas = opcionais.length * 2 + noTotal; // 6 + 6 + 3 = 15
assert(noTotal === 3, `o Total oferece 3 das ${opcionais.length} linhas do fixture (vi ${noTotal})`);
assert(checkboxes.length === esperadas, `${esperadas} caixas de seleção (vi ${checkboxes.length})`);
assert(
    !ids0().some((id) => /^cobertura-42-(4|42)-/.test(id)),
    "no Total não há caixa para Morte por Acidente nem para o Ambulatório",
);

// 1. toda a caixa tem `id`.
const ids = checkboxes.map((t) => attr(t, "id"));
assert(ids.every((id) => id && id.trim() !== ""), "toda a caixa de seleção opcional tem um id");

// 2. os `id` são únicos — a parte que um id pelo índice partiria.
assert(new Set(ids).size === ids.length, `os ${ids.length} id são únicos entre os três cartões`);

// 3. cada caixa tem um <label for> que a referencia.
const fors = labels.map((t) => attr(t, "for")).filter(Boolean);
assert(labels.length === esperadas, `há um <label> por linha opcional oferecida (vi ${labels.length})`);
assert(new Set(fors).size === fors.length, "nenhum id é reclamado por dois <label>");
for (const id of ids) {
    assert(fors.includes(id), `a caixa ${id} é referenciada por um <label for>`);
}

// 4. o `id` vem da chave da API (`tipo-código-capital`), não da posição: é isso
// que o torna estável e único. As duas capitais de Ambulatório do plano 41 são
// linhas diferentes com id diferentes; a mesma linha do plano 40 é outra ainda.
for (const esperado of ["cobertura-41-42-1000", "cobertura-41-42-2000", "cobertura-40-42-1000", "cobertura-42-43-250", "cobertura-40-43-250"]) {
    assert(ids.includes(esperado), `existe a caixa ${esperado} (id derivado da chave da API)`);
}

// 5. as coberturas obrigatórias continuam a ser só texto: se estivessem também
// embrulhadas, haveria mais labels do que opcionais — já verificado acima — mas
// asseguramos que nenhum <label> anuncia uma delas.
const labelBlocks = html.match(/<label\b[^>]*>[\s\S]*?<\/label>/g) || [];
assert(labelBlocks.length === esperadas, "cada <label> fecha na sua linha");
for (const bloco of labelBlocks) {
    assert(!/Hospitalizacao|Parto/i.test(bloco), "nenhum <label> embrulha uma cobertura obrigatória");
}

// 6. sem mudança de layout: o <label> herda as classes que a linha <div> tinha,
// mais `block` (um <label> é inline por omissão) e o cursor que anuncia o clique.
for (const tag of labels) {
    const cls = attr(tag, "class") || "";
    for (const c of ["p-2", "pl-8", "pr-2", "relative", "block", "cursor-pointer"]) {
        if (!cls.split(/\s+/).includes(c)) {
            assert(false, `o <label> mantém a classe ${c} (tem "${cls}")`);
        }
    }
}
assert(true, "todos os <label> mantêm as classes da linha e são block + cursor-pointer");

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed`);
    process.exit(1);
}
console.log("\nAll coverage-row clickability assertions passed.");
