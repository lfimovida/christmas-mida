// LF-100333 — inventário do código morto de comissões e propostas que saiu.
//
//   npm run test:js
//
// PORQUE EXISTE. Estes ficheiros não eram montados por nenhuma rota e não
// entravam no bundle (o SelectCreator só entrava como chunk de página pelo
// import.meta.glob do app.jsx, sem nenhum Inertia::render que o pedisse). Um
// ficheiro morto continua a ser lido, revisto e «corrigido» — o PR #375 mexeu
// em dois deles — e o serviço de grupos lançava sempre (lia `headers` de um
// objeto que não os tinha). Este teste impede que voltem por um merge ou um
// copiar-colar sem que alguém decida religá-los de propósito.
//
// SE QUISEREM MESMO UM DELES DE VOLTA (ex.: grupos de comissões passam a ser
// funcionalidade), tirem o nome daqui no mesmo PR que o liga a uma rota.
//
// ÂNCORA POSITIVA PRIMEIRO: a leitura tem de estar a ver resources/js e os
// vizinhos vivos que substituem cada ficheiro apagado têm de existir, senão o
// «não existe» abaixo passava a verde por não estar a olhar para nada.

import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, readdirSync } from "node:fs";
import { join, dirname, relative, sep, basename } from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const JS_ROOT = join(ROOT, "resources", "js");

function ficheirosJs(dir) {
    const out = [];
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const full = join(dir, entry.name);
        if (entry.isDirectory()) out.push(...ficheirosJs(full));
        else if (/\.(js|jsx|mjs|ts|tsx)$/.test(entry.name)) out.push(full);
    }
    return out;
}

const todos = ficheirosJs(JS_ROOT);
const rel = new Set(todos.map((f) => relative(JS_ROOT, f).split(sep).join("/")));
const nomes = new Set(todos.map((f) => basename(f)));

// Nomes distintivos: apanhados em QUALQUER pasta (um `git mv` não os esconde).
const APAGADOS_POR_NOME = [
    "SelectCreator.jsx",
    "cardCarmission.jsx",
    "viewMore.jsx",
    "pdfGeneratorSingle.jsx",
    "tabContentGroupList.jsx",
    "get-all-comission-group.js",
    "cardGroup.jsx",
    "viewMoreGroup.jsx",
    "dialogDeleteGroup.jsx",
    "delete-comission-group.js",
    "get-comission-group-by-id.js",
];
// Nomes genéricos (existem homónimos vivos em services/uploadReceipt/):
// só o caminho exato.
const APAGADOS_POR_CAMINHO = [
    "services/uploadReceiptGroup/delete-receipt.js",
    "services/uploadReceiptGroup/get-receipt.js",
    "services/uploadReceiptGroup/upload-receipt.js",
];
// Especificadores de import que deixaram de ter destino — nas três formas:
// `from "…"`, `import "…"` (só efeito) e `import("…")` (dinâmico, lazy).
const IMPORTS_MORTOS = /(?:\bfrom|\bimport)\s*\(?\s*["'][^"']*\/(SelectCreator|cardCarmission|viewMore|pdfGeneratorSingle|tabContentGroupList|get-all-comission-group|cardGroup|viewMoreGroup|dialogDeleteGroup|delete-comission-group|get-comission-group-by-id|uploadReceiptGroup\/[\w-]+)(\.jsx?)?["']/;

test("âncora: a leitura vê resources/js e os vizinhos vivos existem", () => {
    assert.ok(todos.length >= 500, `esperava centenas de ficheiros em resources/js, vi ${todos.length}`);
    for (const vivo of [
        "Components/Comissoes/pdfGenerator.jsx",        // o PDF de comissão que a app gera (via viewMoreCommission)
        "Components/Comissoes/viewMoreCommission.jsx",  // o «ver mais» que os ecrãs de comissões montam
        "Components/Comissoes/ComissaoMonth.jsx",       // quem importava o separador de grupos
        "Pages/Proposal/BusinessSector.jsx",           // onde vive a escolha do criador (d915be68a)
        "services/uploadReceipt/get-receipt.js",        // o homónimo que NÃO pode ser confundido
    ]) {
        assert.ok(rel.has(vivo), `${vivo} desapareceu — a âncora deste inventário deixou de valer`);
    }
    // A âncora do lado dos imports: a regex apanha um import real.
    assert.equal(IMPORTS_MORTOS.test('import { TabContentGroup } from "./tabContentGroupList";'), true);
    assert.equal(IMPORTS_MORTOS.test("import './viewMore';"), true);
    assert.equal(IMPORTS_MORTOS.test('const V = lazy(() => import("@/Components/Comissoes/viewMore.jsx"));'), true);
    assert.equal(IMPORTS_MORTOS.test('import { ViewMoreCommission } from "./viewMoreCommission";'), false);
    assert.equal(IMPORTS_MORTOS.test('const V = lazy(() => import("./viewMoreCommission"));'), false);
});

test("os ficheiros apagados no LF-100333 não voltaram a resources/js", () => {
    const voltaram = [
        ...APAGADOS_POR_NOME.filter((n) => nomes.has(n)),
        ...APAGADOS_POR_CAMINHO.filter((c) => rel.has(c)),
    ];
    assert.deepEqual(voltaram, [], "Código morto de volta (LF-100333). Se é para religar, tirar o nome deste teste no mesmo PR que o monta numa rota.");
});

test("nenhum ficheiro importa um módulo apagado no LF-100333", () => {
    const ofensas = todos.flatMap((f) =>
        readFileSync(f, "utf8").split("\n")
            .map((l, i) => (IMPORTS_MORTOS.test(l) ? `${relative(JS_ROOT, f)}:${i + 1}: ${l.trim()}` : null))
            .filter(Boolean));
    assert.deepEqual(ofensas, []);
});
