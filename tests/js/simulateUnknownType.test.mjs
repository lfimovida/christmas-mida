// LF-100175 — a página de simuladores nunca fica EM BRANCO.
//
//   node --test tests/js/simulateUnknownType.test.mjs
//
// PORQUE EXISTE. O `Pages/Simulate/Index.jsx` decide o que renderiza por uma
// fila de `{(type === 'vh') && <SimulatorVH/>}`, uma linha por simulador, SEM
// ramo por omissão. Enquanto a lista de tipos só cresce isso não se nota. Este
// cartão fez a lista ENCOLHER — tirou o `'health-rvs'` — e é aí que a forma
// se torna perigosa: um tipo que já ninguém reconhece não dá erro, não dá 404,
// não escreve nada nos registos. Dá uma página que carrega a 200 e não tem
// nada lá dentro. Medido antes de fechar isto, com `type="health-rvs"`: o lado
// público devolvia 8826 bytes que são SÓ o rodapé (identificação legal e mais
// nada); o autenticado devolvia 0 bytes, literalmente vazio.
//
// Uma página vazia é PIOR do que a página antiga que se quis retirar: o
// visitante não percebe que se enganou na morada e nós não temos como saber
// que aconteceu. Por isso um tipo desconhecido cai no selector de seguros,
// que é sempre uma página inteira e diz o que se pode fazer a seguir.
//
// O que isto protege não é o `'health-rvs'` em particular — é a próxima
// remoção, feita por outra pessoa que não leu esta nota.
import test from "node:test";
import assert from "node:assert/strict";
import { loadPage, renderPage, plain } from "./renderPage.mjs";

const Page = await loadPage("Simulate/Index.jsx");

const baseProps = {
    familyRelationships: [],
    paymentSplittings: [],
    coverages: [],
    paymentOptions: [],
};

const SELECTOR = "Qual é o seguro que queres simular?";

/** Um tipo que o servidor já não consegue produzir, e um disparate qualquer. */
const TIPOS_DESCONHECIDOS = ["health-rvs", "nao-existe"];

for (const isPublic of [true, false]) {
    const lado = isPublic ? "público" : "autenticado";

    for (const type of TIPOS_DESCONHECIDOS) {
        test(`${lado}: type="${type}" mostra o selector em vez de uma página vazia`, () => {
            const html = renderPage(Page, { ...baseProps, type, isPublic });
            const texto = plain(html).replace(/\s+/g, " ").trim();

            // Duas asserções porque os dois lados falham de maneiras
            // diferentes: o autenticado ficava a ZERO e é o comprimento que o
            // apanha; o público ficava com o rodapé sozinho, que passa
            // folgadamente num teste de comprimento — aí é o selector que
            // tem de estar lá.
            assert.ok(
                texto.length > 200,
                `a página saiu praticamente vazia (${texto.length} caracteres de texto): ${texto.slice(0, 120)}`,
            );
            assert.ok(texto.includes(SELECTOR), `não vi o selector de seguros; vi: ${texto.slice(0, 200)}`);
        });
    }
}

// CONTROLO POSITIVO. Sem isto, um `Index.jsx` que mostrasse o selector para
// TUDO — e portanto nenhum simulador — passava os testes de cima a verde.
test("CONTROLO POSITIVO: um tipo conhecido continua a mostrar o simulador, não o selector", () => {
    const html = renderPage(Page, { ...baseProps, type: "health", isPublic: true });
    const texto = plain(html).replace(/\s+/g, " ").trim();

    assert.ok(!texto.includes(SELECTOR), "type=\"health\" caiu no selector — o simulador deixou de abrir");
});
