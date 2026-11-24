// LF-100843 — Notícias › Criar / Editar no telemóvel, verificação de fonte:
//
//   node tests/js/newsFormPhoneGutter.test.mjs
//
// O contentor era `max-w-4xl mx-auto sm:px-6` sem `px-4`: abaixo de 640 px o
// formulário começava em x=0, encostado ao bordo do ecrã. E o título vivia na
// prop `header`, que o AuthenticatedLayout não desenha: a página não tinha título.
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const PAGES = [["News/Create.jsx", "Criar Nova Notícia"], ["News/Edit.jsx", "Editar Notícia"]];

for (const [page, title] of PAGES) {
    const src = () => readFileSync(join(here, "../../resources/js/Pages", page), "utf8");
    test(`${page}: page container keeps a 16 px gutter on phone`, () => {
        const container = src().match(/className="(max-w-4xl mx-auto[^"]*)"/);
        assert.ok(container, "contentor da página não encontrado");
        const classes = container[1].split(/\s+/);
        assert.ok(classes.includes("px-4"), `sem px-4 no telemóvel: "${container[1]}"`);
        assert.ok(classes.includes("sm:px-6"), `perdeu sm:px-6: "${container[1]}"`);
    });
    test(`${page}: the title is drawn in the page as h1, not in the unused header prop`, () => {
        const s = src();
        assert.ok(!/\bheader=\{/.test(s), "título na prop header (o layout não a desenha)");
        assert.match(s, new RegExp(`<h1[^>]*>${title}</h1>`));
    });
}
