// LF-1149 — guarda de código-fonte: nenhum pedido autenticado do frontend pode
// ir buscar o token CSRF ao `<meta name="csrf-token">`.
//
//   node --test "tests/js/*.test.mjs"
//
// Porquê uma guarda de fonte e não um teste de comportamento: o bug não tem
// sintoma nenhum no browser de quem o escreve. O `<meta>` é renderizado uma vez
// e fica congelado; só depois de o Laravel rodar o token da sessão (basta
// autenticar noutro separador) é que o pedido começa a levar 419 — e como o 419
// é lançado no middleware, NADA chega ao controlador e nada vai para o
// laravel.log. Foi assim que o «Gerar rascunho» da Mida esteve em baixo em
// produção (processo 5009 / proposal 266: 7x 419 no `rascunho-ia`, enquanto o
// POST vizinho do Inertia deu 302 treze segundos depois).
//
// A regra é: o token vem SEMPRE do cookie `XSRF-TOKEN`, que o Laravel reescreve
// em cada resposta — automaticamente via axios/Inertia, ou explicitamente via
// `csrfHeaders()` (resources/js/lib/csrfToken.js) quando é mesmo preciso `fetch`.

import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, readdirSync } from "node:fs";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const JS_ROOT = join(ROOT, "resources", "js");

const META_SELECTOR = 'meta[name="csrf-token"]';

function jsFiles(dir) {
    const out = [];
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const full = join(dir, entry.name);
        if (entry.isDirectory()) {
            out.push(...jsFiles(full));
        } else if (/\.(js|jsx|mjs|ts|tsx)$/.test(entry.name)) {
            out.push(full);
        }
    }
    return out;
}

const detail = readFileSync(
    join(JS_ROOT, "Pages", "ProcessManagement", "Detail.jsx"),
    "utf8",
);

test("nenhum ficheiro de resources/js lê o token do <meta>", () => {
    const offenders = jsFiles(JS_ROOT)
        .filter((f) => readFileSync(f, "utf8").includes(META_SELECTOR))
        .map((f) => f.slice(ROOT.length + 1));

    assert.deepEqual(
        offenders,
        [],
        `Estes ficheiros vão buscar o token CSRF ao <meta>, que fica obsoleto e devolve 419:\n` +
            offenders.map((f) => `  - ${f}`).join("\n") +
            `\nUsa axios (envia o X-XSRF-TOKEN do cookie sozinho) ou csrfHeaders() de @/lib/csrfToken.`,
    );
});

test("Detail.jsx não monta cabeçalhos X-CSRF-TOKEN à mão", () => {
    // O cabeçalho de token plano só faz sentido com um token vindo do <meta>;
    // o caminho bom é o X-XSRF-TOKEN (cifrado, do cookie).
    assert.equal(
        detail.includes("X-CSRF-TOKEN"),
        false,
        "Detail.jsx voltou a enviar X-CSRF-TOKEN à mão — usa axios ou csrfHeaders().",
    );
});

test("o rascunho da Mida é pedido por axios", () => {
    // Regressão directa do LF-1149: este era o `fetch` + <meta> que dava 419.
    assert.match(
        detail,
        /axios\.post\(\s*\n?\s*route\('process\.client-report\.ai-draft'/,
        "«Gerar rascunho» tem de ir por axios.post (que leva o X-XSRF-TOKEN do cookie).",
    );
});

test("o flush do mapa no unload leva o token do cookie, não do <meta>", () => {
    assert.match(
        detail,
        /route\('process\.update-simulation-map\.beacon'/,
        "o flush de unload do Mapa de Simulações desapareceu",
    );
    assert.match(
        detail,
        /\.\.\.csrfHeaders\(\)/,
        "o flush de unload tem de enviar os csrfHeaders() (X-XSRF-TOKEN do cookie).",
    );
    // Uma CHAMADA a sendBeacon (as menções em comentário são bem-vindas): o
    // sendBeacon não permite cabeçalhos e obriga a meter o token no corpo, que
    // só se consegue tirar do <meta>.
    assert.equal(
        /sendBeacon\s*\??\.?\s*\(/.test(detail),
        false,
        "sendBeacon não permite cabeçalhos e obriga a pôr o token do <meta> no corpo — usa fetch com keepalive.",
    );
});

test("csrfToken.js serve o token a partir do cookie XSRF-TOKEN", () => {
    const lib = readFileSync(join(JS_ROOT, "lib", "csrfToken.js"), "utf8");
    assert.match(lib, /XSRF-TOKEN/, "csrfToken.js tem de ler o cookie XSRF-TOKEN");
    assert.match(lib, /document\.cookie/, "csrfToken.js tem de ler o cookie XSRF-TOKEN");
    assert.match(lib, /export function csrfHeaders/, "csrfHeaders() é a via única para fetch");
});
