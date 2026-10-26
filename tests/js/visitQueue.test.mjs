// LF-100561 — a segunda escolha de ficheiro não pode cancelar a primeira: os
// uploads (CC e documento importante) passam por uma fila e cada um só começa
// quando o anterior acaba.
//
//   node --test tests/js/visitQueue.test.mjs

import { test } from "node:test";
import assert from "node:assert/strict";

import { createVisitQueue } from "../../resources/js/lib/visitQueue.js";

/** A visit we finish by hand, recording when it started. */
function visit(log, name) {
    let finish;
    let fail;
    const task = () => {
        log.push(`start ${name}`);
        return new Promise((resolve, reject) => {
            finish = (value) => { log.push(`end ${name}`); resolve(value); };
            fail = (error) => { log.push(`fail ${name}`); reject(error); };
        });
    };
    return { task, finish: (v) => finish(v), fail: (e) => fail(e) };
}

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

test("o segundo upload só começa quando o primeiro acaba", async () => {
    const queue = createVisitQueue();
    const log = [];
    const front = visit(log, "frente");
    const back = visit(log, "verso");

    const first = queue(front.task);
    const second = queue(back.task);
    await tick();
    assert.deepEqual(log, ["start frente"], "o verso não pode começar a meio da frente");

    front.finish("ok-frente");
    assert.equal(await first, "ok-frente");
    await tick();
    assert.deepEqual(log, ["start frente", "end frente", "start verso"]);

    back.finish("ok-verso");
    assert.equal(await second, "ok-verso");
});

test("um upload que falha não bloqueia o seguinte e mantém a sua falha", async () => {
    const queue = createVisitQueue();
    const log = [];
    const front = visit(log, "frente");
    const important = visit(log, "importante");

    const first = queue(front.task);
    const second = queue(important.task);
    await tick();

    front.fail(new Error("upload unfinished"));
    await assert.rejects(first, /upload unfinished/);
    await tick();
    assert.deepEqual(log, ["start frente", "fail frente", "start importante"]);

    important.finish("ok");
    assert.equal(await second, "ok");
});

test("três escolhas seguidas correm pela ordem em que foram feitas", async () => {
    const queue = createVisitQueue();
    const log = [];
    const visits = ["a", "b", "c"].map((name) => visit(log, name));
    const runs = visits.map((v) => queue(v.task));

    for (const v of visits) {
        await tick();
        v.finish();
    }
    await Promise.all(runs);

    assert.deepEqual(log, ["start a", "end a", "start b", "end b", "start c", "end c"]);
});

// A fila só serve se TODOS os uploads/remoções da página passarem por ela: um
// router.post/delete fora dela volta a cancelar o que estiver a meio.
import { readFileSync } from "node:fs";

const source = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), "utf8");

/** [start, end) of every `queueVisit( … )` call, by bracket matching. */
function queuedSpans(text) {
    const spans = [];
    for (const match of text.matchAll(/queueVisit\(/g)) {
        let depth = 0;
        for (let i = match.index + "queueVisit".length; i < text.length; i++) {
            if (text[i] === "(") depth++;
            if (text[i] === ")" && --depth === 0) {
                spans.push([match.index, i + 1]);
                break;
            }
        }
    }
    return spans;
}

for (const [path, routes] of [
    ["resources/js/Components/Proposals/CCUploader.jsx", ["proposal.upload-cc", "proposals.cc-documents.upload", "proposal.delete-cc"]],
    ["resources/js/Components/Proposals/ImportantDocumentUploader.jsx", ["proposal.upload-important-doc", "proposal.delete-important-doc"]],
]) {
    test(`${path.split("/").pop()}: cada visita de upload/remoção passa pela fila`, () => {
        const text = source(path);
        const spans = queuedSpans(text);
        for (const name of routes) {
            const calls = [...text.matchAll(new RegExp(`router\\.(post|delete)\\(route\\(['"]${name.replace(/\./g, "\\.")}['"]`, "g"))];
            assert.ok(calls.length > 0, `${name} não aparece — o teste ficou desatualizado`);
            for (const call of calls) {
                const queued = spans.some(([from, to]) => call.index > from && call.index < to);
                const line = text.slice(0, call.index).split("\n").length;
                assert.ok(queued, `${name} (linha ${line}) fora da fila`);
            }
        }
    });
}
