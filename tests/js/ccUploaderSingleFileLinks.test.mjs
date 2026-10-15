// LF-1495 — a single-file identity document (passport, residence permit, other)
// must be openable, like the Cartão de Cidadão. Source check:
//
//   node tests/js/ccUploaderSingleFileLinks.test.mjs
//
// On an insurance proposal without a policy, the review page renders CCUploader.
// The CC front/back blocks offered «Ver» / «Descarregar»; the single-file block
// showed only the name, the size and «Substituir ficheiro» (which deletes the
// file), although the server sends view_url / download_url for it. The client
// could not open a «Título de Residência» PDF.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const src = readFileSync(join(here, "../../resources/js/Components/Proposals/CCUploader.jsx"), "utf8");

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log("  ok -", name);
}

// The block a slot renders once a file is there: from `{<slot>File ? (` to its
// empty-state dropzone.
function slotBlock(slot, rootProps) {
    const start = src.indexOf(`{${slot}File ? (`);
    const end = src.indexOf(`{...${rootProps}()}`, start);
    assert.ok(start !== -1 && end > start, `${slot} block not found in CCUploader.jsx`);
    return src.slice(start, end);
}

const linksFor = (slot) => [
    new RegExp(`href=\\{${slot}File\\.view_url\\}[\\s\\S]*?Ver\\s*</a>`),
    new RegExp(`href=\\{${slot}File\\.download_url\\}[\\s\\S]*?Descarregar\\s*</a>`),
];

test("the CC front block offers «Ver» and «Descarregar» (the reference)", () => {
    const block = slotBlock("front", "getRootPropsFront");
    for (const re of linksFor("front")) assert.match(block, re);
});

test("the single-file block offers «Ver» and «Descarregar» for a stored document", () => {
    const block = slotBlock("single", "getRootPropsSingle");
    for (const re of linksFor("single")) {
        assert.match(block, re, "single-file document has no way to be opened");
    }
    assert.match(block, /singleFile\.id\s*&&/, "links must only show for a stored document (session uploads have no URL)");
});

test("a single-file upload to a proposal lands in the single slot, not the back", () => {
    const start = src.indexOf("const docState = {");
    const end = src.indexOf("if (onUploadSuccess)", start);
    assert.ok(start !== -1 && end > start, "upload onFinish block not found");
    const block = src.slice(start, end);
    assert.match(block, /side === 'single'[\s\S]*?setSingleFile\(docState\)/, "single upload is stored as the back side");
});

console.log(`ccUploaderSingleFileLinks: ${passed} passed`);
