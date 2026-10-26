// LF-100561 — voltar a um passo da emissão («Anterior» ou um rascunho
// restaurado) tem de mostrar o que já foi respondido. O useForm de cada passo
// arranca do stepData, mas vários campos não recebiam `value`: o IBAN, o
// fracionamento, o risco e o plano apareciam vazios (e eram enviados na
// mesma), e «Adicionar 2.ª pessoa segura» / «Tem segundo titular?» tinham de
// ser respondidos outra vez.
//
//   node --test tests/js/wizardStepsShowStoredValues.test.mjs
//
// Lê o código das páginas: um campo novo sem `value` volta a pôr o teste a
// vermelho. WIZARD_SRC_ROOT mede outra árvore (ex.: o main antes da correção).

import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, readdirSync } from "node:fs";
import { dirname, join, relative } from "node:path";
import { fileURLToPath } from "node:url";

const root = process.env.WIZARD_SRC_ROOT
    ?? join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const read = (path) => readFileSync(join(root, path), "utf8");

function filesUnder(dir) {
    return readdirSync(join(root, dir), { withFileTypes: true }).flatMap((entry) => {
        const path = join(dir, entry.name);
        return entry.isDirectory() ? filesUnder(path) : path.endsWith(".jsx") ? [path] : [];
    });
}

// The step forms of both wizards (the CC/review/draft pages are not steps).
const steps = [
    ...filesUnder("resources/js/Pages/Proposal/Insurances"),
    ...filesUnder("resources/js/Pages/Proposal/Funding"),
].filter((path) => !/CCUpload|Emit/.test(path));

const FIELDS = /<(TextInput|SingleSelectionInput|MultipleSelectionInput|NotesInput|TextAreaInput)\b([\s\S]*?)\/>/g;

test("cada campo dos passos mostra o valor guardado", () => {
    assert.ok(steps.length >= 10, `só encontrei ${steps.length} passos — o caminho mudou?`);

    const missing = [];
    for (const path of steps) {
        const source = read(path);
        for (const match of source.matchAll(FIELDS)) {
            const [, component, attributes] = match;
            if (!/\bvalue=\{/.test(attributes)) {
                const line = source.slice(0, match.index).split("\n").length;
                const label = attributes.match(/(?:title|name)="([^"]*)"/)?.[1] ?? "?";
                missing.push(`${relative(root, join(root, path))}:${line} ${component} «${label}»`);
            }
        }
    }

    assert.deepEqual(missing, [], "campos sem value (aparecem vazios ao voltar ao passo)");
});

test("«Adicionar 2.ª pessoa segura» arranca da resposta guardada", () => {
    const source = read("resources/js/Components/Proposals/Person.jsx");
    assert.match(source, /add_new_insured_person:\s*allowMoreInsuredPersons && typeof stepData\?\.add_new_insured_person === "boolean"/);
    assert.match(source, /value=\{addNewInsuredPersonDisplayValue\(\)\}/);
});

test("«Tem segundo titular?» arranca da resposta guardada e mostra-a", () => {
    const source = read("resources/js/Pages/Proposal/Funding/FirstHolder.jsx");
    assert.match(source, /add_next_holder:\s*typeof stepData\?\.add_next_holder === "boolean"/);
    assert.match(source, /title="Tem segundo titular\?"\s*value=\{nextHolderDisplayValue\(\)\}/);
});
