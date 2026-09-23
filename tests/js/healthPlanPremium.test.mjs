// Prémio base dos planos de saúde (LF-100173). Corre com `npm run test:js`
// (ou `node tests/js/healthPlanPremium.test.mjs`).
//
// Os valores são os devolvidos pela API da Real Vida (sims/health/aggregate/ext)
// em 02/09/2026: uma pessoa de 31 anos (simulação 71 em lf.outsmartis.dev,
// reproduzida byte a byte numa chamada de leitura no mesmo dia) e um agregado
// de 4 pessoas com descontos (chamada de leitura E). Só os campos usados.
//
// DE ONDE VÊM ESTES NÚMEROS, agora que é preciso dizê-lo: o despejo bruto que
// estava em `/root/Shared/LF-100173-evidencia/` desapareceu quando a pasta
// Shared foi arquivada a 13/09. Este ficheiro é a transcrição feita NA ALTURA
// da captura, e é hoje o registo que sobreviveu. Confere com a tabela §2.1 do
// cartão (inventário de códigos e prémios) e com a §3 (preços por plano) — e o
// bloco «critério de aceitação», mais abaixo, DERIVA os preços do cartão destes
// campos em vez de os escrever como literais, que é o que torna a conferência
// uma prova e não uma repetição.
//
// NÃO se bate ao site da Real Vida para comparar. A relação que se implementa
// — `premioTotal ÷ fracionamento` — está documentada no cartão (§1 e §3).

import { test } from "node:test";
import assert from "node:assert/strict";
import { healthPlanBasePremium } from "../../resources/js/lib/healthPlanPremium.js";
import { loadComponent, renderPage, plain } from "./renderPage.mjs";

const close = (a, b, msg) => assert.ok(Math.abs(a - b) < 0.005, `${msg}: ${a} vs ${b}`);

// 31 anos, 1 pessoa. Nos planos 40/41 a soma das obrigatórias é o premioTotal do
// plano; no 42 a API repete as obrigatórias do 41 mas o plano custa ~3x mais.
const simples = {
    tipo: 40, premioComercial: 140.5698525, premioTotal: 151.1125914375,
    coberturasObrigatorias: [
        { codigo: 0, descricao: "COBERTURA PRINCIPAL", premioTotal: 145.050357375 },
        { codigo: 19, descricao: "CMP SAUDE 3", premioTotal: 6.0622340625 },
    ],
};
const completo = {
    tipo: 41, premioComercial: 375.7220775, premioTotal: 403.9012333125,
    coberturasObrigatorias: [
        { codigo: 0, descricao: "COBERTURA PRINCIPAL", premioTotal: 332.35 },
        { codigo: 19, descricao: "CMP SAUDE 3", premioTotal: 6.0622340625 },
        { codigo: 22, descricao: "PARTO", premioTotal: 65.49 },
    ],
};
const total = {
    tipo: 42, premioComercial: 1121.2480125, premioTotal: 1205.3416134375,
    coberturasObrigatorias: completo.coberturasObrigatorias,
};

test("Simples e Completo: premioTotal do plano coincide com a soma das obrigatórias", () => {
    close(healthPlanBasePremium(simples), 151.1125914375, "simples");
    close(healthPlanBasePremium(completo), 403.9012333125, "completo");
    const somaCompleto = completo.coberturasObrigatorias.reduce((s, c) => s + c.premioTotal, 0);
    close(healthPlanBasePremium(completo), somaCompleto, "completo = soma das obrigatórias");
});

test("Total (42): usa o premioTotal do plano e NÃO a soma das obrigatórias (que dava o preço do Completo)", () => {
    close(healthPlanBasePremium(total), 1205.3416134375, "total");
    assert.notEqual(healthPlanBasePremium(total), healthPlanBasePremium(completo), "Total não pode custar o mesmo que o Completo");
    close(healthPlanBasePremium(total) / 12, 100.45, "Total mensal");
});

test("premioTotal (com desconto de agregado e encargos) prevalece sobre premioComercial", () => {
    // Agregado 40+38+39+3 anos, plano 40: o desconto de agregado deixa o
    // premioTotal ABAIXO do premioComercial — mostrar o comercial como «desde»
    // seria mostrar um valor acima do que o cliente paga.
    const familia = { tipo: 40, premioComercial: 593.6532525, premioTotal: 585.4710101625, coberturasObrigatorias: [] };
    close(healthPlanBasePremium(familia), 585.4710101625, "agregado");
    // Uma pessoa: premioTotal = premioComercial × 1,075 (INEM 5% + Selo 2,5%).
    close(healthPlanBasePremium(simples), simples.premioComercial * 1.075, "encargos legais");
});

test("recurso: sem premioTotal no plano, soma as obrigatórias; sem dados devolve 0", () => {
    const semTotal = { tipo: 40, coberturasObrigatorias: simples.coberturasObrigatorias };
    close(healthPlanBasePremium(semTotal), 151.1125914375, "soma das obrigatórias");
    const totalInvalido = { tipo: 40, premioTotal: "n/a", coberturasObrigatorias: [{ premioTotal: 10 }, { premioTotal: null }] };
    close(healthPlanBasePremium(totalInvalido), 10, "ignora premioTotal inválido e obrigatórias sem valor");
    assert.equal(healthPlanBasePremium(null), 0, "plano nulo");
    assert.equal(healthPlanBasePremium({}), 0, "plano vazio");
    // `true` não é um prémio de 1 € (o gémeo PHP, is_numeric, também o rejeita).
    close(healthPlanBasePremium({ tipo: 40, premioTotal: true, coberturasObrigatorias: [{ premioTotal: 3 }] }), 3, "premioTotal booleano");
});

// Revisão adversarial (04/09): o recurso «soma das obrigatórias» reproduz, no
// plano Total, exatamente o bug que este helper corrige — a API lista no 42 as
// obrigatórias do 41. Nas 8 respostas reais o premioTotal nunca faltou; se um dia
// faltar, a fonte certa é `opcoesPlanoAgregado` (planos por pessoa), cuja soma
// bate com o premioTotal do plano em todos os 69 planos verificados.
//
// Valores reais: simulação 17 (29/01/2026), agregado 59 (tomador) + 52 (cônjuge,
// desconto 10 %) + 15 (filho, desconto 15 %).
const sim17 = {
    opcoesPlano: [
        { tipo: 40, premioComercial: 791.0595, premioTotal: 804.9547996875 },
        { tipo: 41, premioComercial: 1118.74455, premioTotal: 1137.0236810625 },
        { tipo: 42, premioComercial: 3569.6661, premioTotal: 3596.5859593125 },
    ],
    opcoesPlanoAgregado: [
        { tipoAgregado: 1, desconto: 0, idade: 59, opcoesPlano: [
            { tipo: 40, premioTotal: 452.06324625 }, { tipo: 41, premioTotal: 641.522805 }, { tipo: 42, premioTotal: 1768.75689375 },
        ] },
        { tipoAgregado: 2, desconto: 0.1, idade: 52, opcoesPlano: [
            { tipo: 40, premioTotal: 257.66450325 }, { tipo: 41, premioTotal: 333.7636995 }, { tipo: 42, premioTotal: 1250.82047475 },
        ] },
        { tipoAgregado: 3, desconto: 0.15, idade: 15, opcoesPlano: [
            { tipo: 40, premioTotal: 95.2270501875 }, { tipo: 41, premioTotal: 161.7371765625 }, { tipo: 42, premioTotal: 577.0085908125 },
        ] },
    ],
};
// As obrigatórias que a API devolve no plano 42 da sim. 17 (iguais às do 41).
const obrigatoriasCompleto17 = [
    { codigo: 0, descricao: "COBERTURA PRINCIPAL", premioTotal: 949.6376360625 },
    { codigo: 19, descricao: "CMP SAUDE 3", premioTotal: 15.8772796875 },
    { codigo: 22, descricao: "PARTO", premioTotal: 171.5087653125 },
];

test("agregado (sim. 17): a soma por pessoa em opcoesPlanoAgregado bate com o premioTotal de cada plano", () => {
    for (const plan of sim17.opcoesPlano) {
        const porPessoa = sim17.opcoesPlanoAgregado.reduce((s, p) => s + p.opcoesPlano.find((x) => x.tipo === plan.tipo).premioTotal, 0);
        close(porPessoa, plan.premioTotal, `tipo ${plan.tipo}`);
        close(healthPlanBasePremium(plan, sim17), plan.premioTotal, `tipo ${plan.tipo} com resposta`);
    }
    close(healthPlanBasePremium(sim17.opcoesPlano[2], sim17) / 12, 299.72, "Total mensal, 3 pessoas");
});

test("recurso no Total (42) sem premioTotal: soma por pessoa, nunca a soma das obrigatórias (= preço do Completo)", () => {
    const totalSemPremio = { tipo: 42, coberturasObrigatorias: obrigatoriasCompleto17 };
    const completo = { tipo: 41, premioTotal: 1137.0236810625, coberturasObrigatorias: obrigatoriasCompleto17 };

    // Com a resposta: fonte por pessoa → o preço real do Total.
    close(healthPlanBasePremium(totalSemPremio, sim17), 3596.5859593125, "Total via opcoesPlanoAgregado");
    assert.notEqual(healthPlanBasePremium(totalSemPremio, sim17), healthPlanBasePremium(completo, sim17), "Total ≠ Completo");

    // Sem resposta (ou sem planos por pessoa): antes um número errado mas plausível
    // (o Completo, 94,75 €/mês); agora 0 — visivelmente em falta, não uma cotação falsa.
    const somaObrigatorias = obrigatoriasCompleto17.reduce((s, c) => s + c.premioTotal, 0);
    close(somaObrigatorias, 1137.0236810625, "a soma das obrigatórias do 42 É o Completo");
    assert.equal(healthPlanBasePremium(totalSemPremio), 0, "sem resposta");
    assert.equal(healthPlanBasePremium(totalSemPremio, { opcoesPlanoAgregado: [] }), 0, "sem planos por pessoa");
    assert.equal(healthPlanBasePremium(totalSemPremio, { opcoesPlanoAgregado: [{ opcoesPlano: [{ tipo: 42 }] }] }), 0, "pessoa sem valor");

    // Nos planos 40/41 a soma das obrigatórias continua a ser um recurso válido
    // (coincide com o premioTotal em todas as respostas reais).
    close(healthPlanBasePremium({ tipo: 41, coberturasObrigatorias: obrigatoriasCompleto17 }), 1137.0236810625, "Completo sem premioTotal");
});

test("premioTotal do plano prevalece sobre a soma por pessoa quando ambos existem", () => {
    const plano = { tipo: 40, premioTotal: 804.9547996875 };
    const respostaTrocada = { opcoesPlanoAgregado: [{ opcoesPlano: [{ tipo: 40, premioTotal: 1 }] }] };
    close(healthPlanBasePremium(plano, respostaTrocada), 804.9547996875, "premioTotal primeiro");
});

// ===========================================================================
// CRITÉRIO DE ACEITAÇÃO: o simulador da própria Real Vida (LF-100173 §1 e §3)
// ===========================================================================
// O deles mostra `premioTotal ÷ {Mensal: 12, Trimestral: 4, Semestral: 2,
// Anual: 1}`, sem agravamento de fracionamento. É essa a relação que se afirma
// aqui — e os preços de referência do cartão SAEM dela, não são postos à mão.

const FRACIONAMENTO = { Mensal: 12, Trimestral: 4, Semestral: 2, Anual: 1 };
const cent = (n) => Math.round(n * 100) / 100;
const euro = (n) => cent(n).toFixed(2).replace(".", ",") + " €";

test("critério de aceitação: os preços do cartão SÃO premioTotal ÷ 12, derivados da resposta captada", () => {
    // A tabela §3 do cartão, para uma pessoa de 31 anos. Se a tarifa de hoje
    // for outra, é esta asserção que o denuncia — não se dobra o teste.
    const esperado = { 40: "12,59 €", 41: "33,66 €", 42: "100,45 €" };
    for (const plano of [simples, completo, total]) {
        assert.equal(
            euro(healthPlanBasePremium(plano) / FRACIONAMENTO.Mensal),
            esperado[plano.tipo],
            `plano ${plano.tipo}: mensal = premioTotal ÷ 12`,
        );
    }
    // E as outras três periodicidades: DIVISÃO SIMPLES, sem agravamento de
    // fracionamento. A afirmação não é sobre o arredondamento ao cêntimo (esse
    // não volta atrás) — é sobre o factor: o trimestral tem de ser exatamente
    // 3× o mensal, o semestral 6×, o anual 12×.
    const anual = healthPlanBasePremium(total);
    const mensal = anual / FRACIONAMENTO.Mensal;
    for (const [nome, divisor] of Object.entries(FRACIONAMENTO)) {
        close(anual / divisor / mensal, FRACIONAMENTO.Mensal / divisor, `Total ${nome}: ${FRACIONAMENTO.Mensal / divisor}x o mensal, sem agravamento`);
    }
    // `euro` não agrupa milhares — é um formatador de teste, não o do ecrã.
    assert.equal(euro(anual / FRACIONAMENTO.Anual), "1205,34 €", "Total anual = o prémio anual que a API devolve");
});

test("o Total é ~3x o Completo — a magnitude, não só «diferente»", () => {
    const razao = healthPlanBasePremium(total) / healthPlanBasePremium(completo);
    assert.ok(razao > 2.5 && razao < 3.5, `Total ÷ Completo = ${razao.toFixed(3)} (esperado ~3)`);
    close(razao, 2.984, "razão medida na resposta captada");

    // CONTROLO da própria asserção: um Total um cêntimo acima do Completo
    // passaria num teste «Total ≠ Completo». Não passa neste.
    const porUmCentimo = { tipo: 42, premioTotal: completo.premioTotal + 0.01 };
    const razaoFalsa = healthPlanBasePremium(porUmCentimo) / healthPlanBasePremium(completo);
    assert.notEqual(healthPlanBasePremium(porUmCentimo), healthPlanBasePremium(completo), "…e seria mesmo «diferente»");
    assert.ok(!(razaoFalsa > 2.5), `…mas a razão seria ${razaoFalsa.toFixed(3)}, e a asserção de magnitude recusa-a`);
});

test("CONTROLO POSITIVO: Simples e Completo não mexem — os dois métodos só divergem no Total", () => {
    // É este o perigo da correção: os dois métodos CONCORDAM nos planos 40 e 41
    // e só discordam no 42. Uma correção «esperta» que mudasse os três partia os
    // dois que já estavam certos.
    const somaObrigatorias = (p) => p.coberturasObrigatorias.reduce((s, c) => s + c.premioTotal, 0);
    for (const plano of [simples, completo]) {
        close(healthPlanBasePremium(plano), somaObrigatorias(plano), `plano ${plano.tipo}: método novo = método antigo`);
    }
    // E no Total divergem, precisamente pelo factor que se quer.
    close(somaObrigatorias(total), completo.premioTotal, "no Total, o método antigo dava o preço do COMPLETO");
    assert.ok(
        healthPlanBasePremium(total) / somaObrigatorias(total) > 2.5,
        "…e o novo dá ~3x isso, que é o que o cliente paga",
    );
});

test("o que muda para o público: +7,5 % nos três planos do ecrã estático, ~3x no Total do ecrã com caixas", () => {
    // Ecrã estático (/publico/simular/saude-rvs): mostrava `premioComercial`,
    // que é antes do desconto de agregado e sem INEM 5 % + Selo 2,5 %.
    for (const plano of [simples, completo, total]) {
        close(plano.premioTotal / plano.premioComercial, 1.075, `plano ${plano.tipo}: os encargos legais são 7,5 %`);
    }
    // Ecrã com caixas (/publico/simular/saude): os planos 40 e 41 não mexem —
    // o que sobe é só o Total, e sobe ~3x.
    close(healthPlanBasePremium(simples) / 12, 12.59, "Simples continua nos 12,59 €");
    close(healthPlanBasePremium(completo) / 12, 33.66, "Completo continua nos 33,66 €");
    close(healthPlanBasePremium(total) / 12, 100.45, "o Total passa de 33,66 € para 100,45 €");
});

// ===========================================================================
// O ECRÃ: os três preços que o cliente vê
// ===========================================================================
// Um helper certo chamado no sítio errado não corrige preço nenhum. Isto
// renderiza o componente real com a resposta captada e lê os três cartões.

const respostaCaptada = {
    numberOfPeople: 1,
    opcoesPlano: [simples, completo, total].map((p) => ({
        ...p,
        coberturasObrigatorias: p.coberturasObrigatorias ?? [],
        coberturasOpcionais: [
            { codigo: 43, descricao: "ESTOMATOLOGIA", capital: 250, premioTotal: 145.53 },
            { codigo: 45, descricao: "DENTINET", capital: 0, premioTotal: 58.21 },
        ],
    })),
};

const SimulatorHealthResult = await loadComponent("Components/Simulator/SimulatorHealthResult.jsx");

test("o ecrã com caixas mostra 12,59 € / 33,66 € / 100,45 €", () => {
    const html = renderPage(SimulatorHealthResult, { data: respostaCaptada, isPublic: false });
    const precos = plain(html).match(/\d{1,3},\d{2} €/g) || [];
    assert.deepEqual(
        precos.slice(0, 3),
        ["12,59 €", "33,66 €", "100,45 €"],
        `os três cartões, pela ordem Simples/Completo/Total (vi ${precos.slice(0, 3).join(" · ")})`,
    );
    // O defeito que isto fecha, dito pelo lado do sintoma.
    assert.notEqual(precos[2], precos[1], "o Total já não custa o mesmo que o Completo");
});

const SimulatorHealthResultRVS = await loadComponent("Components/Simulator/SimulatorHealthResultRVS.jsx");

test("o ecrã estático (/publico/simular/saude-rvs) sobe 7,5 % e passa a dizer o mesmo que o outro", () => {
    const html = renderPage(SimulatorHealthResultRVS, {
        data: { numberOfPeople: 1, opcoesPlano: [simples, completo, total].map((p) => ({ ...p, coberturasObrigatorias: p.coberturasObrigatorias ?? [], coberturasOpcionais: [] })) },
        isPublic: false,
    });
    const precos = (plain(html).match(/\d{1,3},\d{2} €/g) || []).slice(0, 3);
    assert.deepEqual(precos, ["12,59 €", "33,66 €", "100,45 €"], `os três cartões (vi ${precos.join(" · ")})`);

    // E o que estava lá antes, para que a subida fique legível em vez de
    // implícita: `premioComercial ÷ 12` — 7,5 % abaixo do que o cliente paga.
    const antes = [simples, completo, total].map((p) => euro(p.premioComercial / 12));
    assert.deepEqual(antes, ["11,71 €", "31,31 €", "93,44 €"], "os preços que o ecrã mostrava até aqui");
    for (let i = 0; i < 3; i++) {
        assert.notEqual(precos[i], antes[i], `plano ${i}: o preço mostrado mudou mesmo`);
    }

    // Os DOIS ecrãs passam a dizer o mesmo número para o mesmo input — que era
    // a divergência de topo da §3 do cartão.
    const outro = (plain(renderPage(SimulatorHealthResult, { data: respostaCaptada, isPublic: false })).match(/\d{1,3},\d{2} €/g) || []).slice(0, 3);
    assert.deepEqual(precos, outro, "o ecrã estático e o ecrã com caixas deixam de divergir");
});
