// LF-100333 + LF-100357 — inventário do código morto de comissões e propostas que saiu.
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
    // LF-100357
    "ApolicesPessoal.jsx",
    "InvoiceReceiptAcademy.jsx",
    "ZipProcessingModal.jsx",
    "SuccessPopup.jsx",
    "ResponsiveNavLink.jsx",
    "CoveragesSelector.jsx",
    "RowCheckbox.jsx",
    "useEscapeKey.jsx",
    "delete-comission-group.js",
    "get-comission-group-by-id.js",
];
// Nomes genéricos (existem homónimos vivos em services/uploadReceipt/):
// só o caminho exato.
const APAGADOS_POR_CAMINHO = [
    "services/uploadReceiptGroup/delete-receipt.js",
    "services/uploadReceiptGroup/get-receipt.js",
    "services/uploadReceiptGroup/upload-receipt.js",
    // LF-100357: sem nenhum importador (grafo desde app.jsx + Pages/** por
    // import.meta.glob, import() dinâmicos e tests/js). Os genéricos, pelo caminho.
    "services/comissions/get-all-comissions.js",
    "services/comissions-group/patch-status-comission-group.js",
    "services/comissions-group/update-comission-group.js",
    "services/uploadReceipt/delete-receipt.js",
    "services/uploadReceipt/get-receipt.js",
    "services/uploadReceipt/upload-receipt.js",
    "Components/ui/popover.jsx",
    "Components/ui/tooltip.jsx",
    "Components/Hooks/useAuth.jsx",
    "Components/Hooks/useCan.jsx",
    "Components/Hooks/useHasRole.jsx",
    "Utils/StorageHandler.jsx",
    "Utils/featureFlags.js",
    "lib/zipProcessor.js",
    "Components/Dashboard/Maps.jsx",
    "Components/Homepage/ResponsibilityCards/Candidates.jsx",
    "Components/Homepage/ResponsibilityCards/Payments.jsx",
    "Components/Homepage/ResponsibilityCards/Performance.jsx",
    "Components/Homepage/ResponsibilityCards/Clients.jsx",
    "Components/Homepage/ResponsibilityCards/SimulationComparison.jsx",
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
        "services/comissions-group/create-comission-group.js", // o que o ComissaoMonth ainda importa (mock, LF-100357 aguarda decisão)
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

// ── Alcançabilidade (LF-100357) ─────────────────────────────────────────────
// A lista acima só protege o que já se apagou. Isto apanha o próximo: parte de
// app.jsx e de Pages/** (o app.jsx resolve páginas com import.meta.glob) e segue
// os imports estáticos e dinâmicos (`@/…` e relativos). Um ficheiro que nada
// alcança é código morto; entra na lista abaixo só com razão escrita.
const EXTENSOES = ["", ".js", ".jsx", ".mjs", ".ts", ".tsx", ".json", "/index.js", "/index.jsx", "/index.ts", "/index.tsx"];
const IMPORT = /(?:\bfrom|\bimport|\brequire)\s*\(?\s*["']([^"']+)["']/g;

function resolver(spec, de) {
    let base;
    if (spec.startsWith("@/")) base = join(JS_ROOT, spec.slice(2));
    else if (spec.startsWith(".")) base = join(dirname(de), spec);
    else return null;
    for (const ext of EXTENSOES) if (todos.includes(base + ext)) return base + ext;
    return null;
}

// Um `// import X` ou `/* import X */` não liga nada: tira-se antes de procurar
// imports (senão um import comentado mantinha vivo um ficheiro morto). Só conta
// `//` no início da linha e `/*` depois de espaço, `{` ou início — nunca dentro
// de um URL ou de uma glob como 'Pages/**/*.jsx'.
const semComentarios = (t) => t
    .replace(/(^|[\s{])\/\*[\s\S]*?\*\//g, "$1")
    .replace(/^\s*\/\/.*$/gm, "");

function alcancaveis() {
    const raizes = todos.filter((f) => f === join(JS_ROOT, "app.jsx") || relative(JS_ROOT, f).split(sep)[0] === "Pages");
    const vistos = new Set(raizes);
    const pilha = [...raizes];
    while (pilha.length) {
        const f = pilha.pop();
        for (const m of semComentarios(readFileSync(f, "utf8")).matchAll(IMPORT)) {
            const destino = resolver(m[1], f);
            if (destino && !vistos.has(destino)) { vistos.add(destino); pilha.push(destino); }
        }
    }
    return vistos;
}

// Sem importador no código da app, mantidos de propósito.
const INALCANCAVEIS_PERMITIDOS = {
    "ziggy.js": "gerado por ziggy:generate, não é importado",
    "Components/Homepage/Responsibilities/CoordinatorResponsibilities.jsx": "tests/js/staffRegistrationsCard.test.mjs monta-o",
    "Components/Homepage/ResponsibilityCards/EvaluationAnalysis.jsx": "só o CoordinatorResponsibilities (acima) o importa",
};

// Pastas inteiras que podem ter ficheiros que nenhuma página alcança ainda.
// Só para um kit que chega antes dos ecrãs que o usam; cada peça é coberta
// pelos seus próprios testes. A pasta sai daqui quando já nada nela estiver
// por usar (o teste abaixo obriga).
// LF-1687: a página inicial do CEO passou a usar o kit que existia; depois o
// main juntou 8 peças novas (checklist, count-badge, filter-chip, kbd, radio,
// segmented-control, step-track, toggle) ainda sem ecrã, por isso a pasta volta.
const PASTAS_INALCANCAVEIS_PERMITIDAS = {
    "Components/ui/v2/": "kit da Plataforma 2.0 (LF-1680, fase A): os componentes entram antes dos ecrãs; cobertos pelos testes uiV2* e pelo designTokensGuard; os ecrãs ligam-nos a partir da fase B",
};

export function permitidoPorPasta(r, pastas = PASTAS_INALCANCAVEIS_PERMITIDAS) {
    return Object.keys(pastas).some((p) => r.startsWith(p));
}

test("alcançabilidade: a âncora segue imports e dinâmicos, e não sobra código morto", () => {
    const vivos = alcancaveis();
    // Âncora positiva: o percurso passa por cadeias reais (import estático via
    // alias e relativo), senão «nada inalcançável» seria um percurso vazio.
    assert.ok(vivos.size >= 400, `o percurso só chegou a ${vivos.size} ficheiros — o leitor de imports partiu`);
    assert.ok(vivos.has(join(JS_ROOT, "Components/Comissoes/pdfGenerator.jsx")), "pdfGenerator.jsx devia ser alcançável via viewMoreCommission");
    const mortos = todos
        .map((f) => relative(JS_ROOT, f).split(sep).join("/"))
        .filter((r) => !vivos.has(join(JS_ROOT, r)) && !(r in INALCANCAVEIS_PERMITIDOS) && !permitidoPorPasta(r));
    assert.deepEqual(mortos, [], "Ficheiros que nenhuma página alcança (LF-100357). Apagar, ou ligar a uma página, ou listar com razão em INALCANCAVEIS_PERMITIDOS.");
    // As exceções têm de continuar a ser verdadeiras.
    for (const r of Object.keys(INALCANCAVEIS_PERMITIDOS)) {
        assert.ok(rel.has(r), `${r} já não existe — tirar da lista de permitidos`);
        assert.ok(!vivos.has(join(JS_ROOT, r)), `${r} passou a ser alcançável — tirar da lista de permitidos`);
    }
    for (const p of Object.keys(PASTAS_INALCANCAVEIS_PERMITIDAS)) {
        const dentro = [...rel].filter((r) => r.startsWith(p));
        assert.ok(dentro.length > 0, `a pasta ${p} já não existe — tirar das pastas permitidas`);
        assert.ok(dentro.some((r) => !vivos.has(join(JS_ROOT, r))), `já tudo em ${p} é alcançável — tirar das pastas permitidas`);
    }
});

test("alcançabilidade: a pasta permitida é só essa pasta", () => {
    const pastas = { "Components/ui/v2/": "x" };
    assert.ok(permitidoPorPasta("Components/ui/v2/card.jsx", pastas));
    assert.ok(permitidoPorPasta("Components/ui/v2/sub/x.jsx", pastas));
    assert.ok(!permitidoPorPasta("Components/ui/v2x/card.jsx", pastas));
    assert.ok(!permitidoPorPasta("Components/ui/card.jsx", pastas));
    assert.ok(!permitidoPorPasta("Pages/Components/ui/v2/card.jsx", pastas));
});

test("alcançabilidade: um import comentado não liga nada", () => {
    const txt = '// import X from "@/Utils/orfao";\n/* import Y from "@/Utils/orfao2"; */\n{/* import Z from "@/Utils/orfao3" */}\nimport W from "@/Utils/real";\nconst g = import.meta.glob("./Pages/**/*.jsx"); import V from "@/Utils/real2";';
    const specs = [...semComentarios(txt).matchAll(IMPORT)].map((m) => m[1]);
    assert.deepEqual(specs, ["@/Utils/real", "@/Utils/real2"]);
});
