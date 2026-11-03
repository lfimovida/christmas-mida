// LF-1533 — nomes de rota dos cartões da página inicial, verificação de fonte:
//
//   node tests/js/homepageRouteNames.test.mjs
//
// Na página inicial do Formando (MockConsultantResponsibilities) três cartões
// chamavam rotas que não existem (`process.index`, `calendar.index`,
// `credit.index`): o Ziggy lança «route '…' is not in the route list» no clique
// e o GlitchTip abriu o LF-1533. Este teste lê TODOS os componentes da pasta
// Homepage e exige que cada `route('…')` / `handleCardClick('…')` com nome
// literal esteja definido em routes/*.php — com `->name('x')` direto ou dentro
// de um grupo `->name('prefixo.')`. A regra dos grupos é aproximada (não segue
// o aninhamento): pode deixar passar um nome errado, nunca chumba um certo.
import assert from "node:assert/strict";
import { readdirSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, "../..");
const walk = (d) =>
    readdirSync(d, { withFileTypes: true }).flatMap((e) =>
        e.isDirectory() ? walk(join(d, e.name)) : [join(d, e.name)],
    );

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log("  ok -", name);
}

const names = new Set();
for (const f of walk(join(root, "routes")).filter((f) => f.endsWith(".php"))) {
    for (const m of readFileSync(f, "utf8").matchAll(/(?:name|as)\(\s*["']([\w.-]+)["']\s*\)/g)) {
        names.add(m[1]);
    }
}
const prefixes = [...names].filter((n) => n.endsWith("."));
const defined = (n) =>
    names.has(n) || prefixes.some((p) => n.startsWith(p) && names.has(n.slice(p.length)));

const files = walk(join(root, "resources/js/Components/Homepage")).filter((f) => /\.jsx?$/.test(f));
const used = files.flatMap((f) =>
    [...readFileSync(f, "utf8").matchAll(/(?:route|handleCardClick)\(\s*["']([\w.-]+)["']/g)].map((m) => ({
        file: f.slice(root.length + 1),
        name: m[1],
    })),
);

test("the scan sees the route files and the homepage components", () => {
    assert.ok(names.has("processes") && names.has("calendar") && names.has("comissoes"));
    assert.ok(files.some((f) => f.endsWith("MockConsultantResponsibilities.jsx")));
    assert.ok(used.length > 30, `só ${used.length} nomes encontrados`);
});

test("every literal route name on the homepage exists", () => {
    const missing = used.filter((u) => !defined(u.name)).map((u) => `${u.file}: ${u.name}`);
    assert.deepEqual(missing, []);
});

console.log(`# ${passed} passed`);
