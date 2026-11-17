// LF-100561 — a segunda escolha de ficheiro não pode cancelar a primeira: os
// uploads (CC e documento importante) passam por uma fila e cada um só começa
// quando o anterior acaba.
//
//   node --test tests/js/visitQueue.test.mjs

import { test } from "node:test";
import assert from "node:assert/strict";

import { createVisitQueue, isSkippedVisit, asInterruptedUpload, pageStaysAfterDrop } from "../../resources/js/lib/visitQueue.js";
import { notifyUnfinishedUpload } from "../../resources/js/lib/networkError.js";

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

test("uma visita de fora (link, «Anterior») descarta o que ainda espera", async () => {
    const queue = createVisitQueue();
    const log = [];
    const front = visit(log, "frente");
    const back = visit(log, "verso");

    const first = queue(front.task);
    const second = queue(back.task);
    await tick();

    queue.visitStarting(); // o utilizador saiu da página
    front.fail(Object.assign(new Error("upload unfinished"), { uploadUnfinished: "interrupted" }));
    await assert.rejects(first, /upload unfinished/);
    await assert.rejects(second, (error) => isSkippedVisit(error));
    assert.deepEqual(log, ["start frente", "fail frente"], "o verso não pode disparar na página seguinte");

    // O que se escolher depois corre normalmente.
    const later = visit(log, "depois");
    const third = queue(later.task);
    await tick();
    later.finish("ok");
    assert.equal(await third, "ok");
});

test("a visita que a própria fila começa não descarta as que esperam", async () => {
    const queue = createVisitQueue();
    const log = [];
    // Como o router: o «before» dispara dentro do arranque da visita.
    const own = (name) => {
        const v = visit(log, name);
        return { ...v, task: () => { queue.visitStarting(); return v.task(); } };
    };
    const front = own("frente");
    const back = own("verso");

    const first = queue(front.task);
    const second = queue(back.task);
    await tick();
    front.finish();
    await first;
    await tick();
    back.finish("ok");
    assert.equal(await second, "ok");
    assert.deepEqual(log, ["start frente", "end frente", "start verso", "end verso"]);
});

// A fila só serve se TODAS as visitas de upload/remoção/envio do assistente
// passarem por ela: um router.post/delete fora dela volta a cancelar o que
// estiver a meio.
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

function assertQueued(path, routes) {
    const text = source(path);
    const spans = queuedSpans(text);
    for (const name of routes) {
        const calls = [...text.matchAll(new RegExp(`router\\.(post|delete)\\(route\\(['"]${name.replace(/\./g, "\\.")}['"]`, "g"))];
        assert.ok(calls.length > 0, `${name} não aparece — o teste ficou desatualizado`);
        for (const call of calls) {
            const line = text.slice(0, call.index).split("\n").length;
            assert.ok(spans.some(([from, to]) => call.index > from && call.index < to), `${name} (linha ${line}) fora da fila`);
        }
    }
}

test("CCUploader: o upload do assistente e as remoções passam pela fila", () => {
    assertQueued("resources/js/Components/Proposals/CCUploader.jsx", ["proposal.delete-cc"]);
    // O upload (o de proposta existente fica como estava, fora do assistente).
    assert.match(source("resources/js/Components/Proposals/CCUploader.jsx"), /return proposalId \? visit\(\) : queueVisit\(visit\)/);
});

test("ImportantDocumentUploader: carregar e remover passam pela fila", () => {
    assertQueued("resources/js/Components/Proposals/ImportantDocumentUploader.jsx", ["proposal.upload-important-doc", "proposal.delete-important-doc"]);
});

test("«Enviar Proposta» espera pelos uploads em fila (seguros e financiamentos)", () => {
    assertQueued("resources/js/Pages/Proposal/Insurances/CCUpload.jsx", ["proposal.insurance-submit"]);
    assertQueued("resources/js/Pages/Proposal/Funding/CCUpload.jsx", ["proposal.funding-emit-post", "proposal.funding-cc-confirm"]);
});

// Revisão do #759 (F1) — outra visita pode começar SEM sair da página (enviar
// um ticket de «Suporte»): o ficheiro que esperava na fila não pode
// desaparecer em silêncio, nem deixar a secção presa.
test("um upload descartado da fila avisa «Carregamento interrompido» com «Tentar novamente»", async () => {
    const queue = createVisitQueue();
    const log = [];
    const front = visit(log, "frente");
    const back = visit(log, "verso");

    queue(front.task).catch(() => {});
    const waiting = queue(back.task);
    await tick();
    queue.visitStarting(); // o ticket começa; a página fica
    front.finish();

    const error = await waiting.catch((e) => e);
    assert.ok(isSkippedVisit(error));
    const shown = [];
    const notified = notifyUnfinishedUpload({ toast: (t) => shown.push(t), side: "back", error: asInterruptedUpload(error), retry: () => {} });
    assert.equal(notified, true, "o verso descartado tem de avisar");
    assert.equal(shown[0].message, "Carregamento interrompido");
    assert.equal(shown[0].action.label, "Tentar novamente");

    // Os outros erros passam tal como estão (o onError da visita já avisou).
    const other = new Error("upload failed");
    assert.equal(asInterruptedUpload(other), other);
});

test("CCUploader e ImportantDocumentUploader tratam o upload descartado (aviso e secção libertada)", () => {
    assert.match(source("resources/js/Components/Proposals/CCUploader.jsx"), /queueVisit\(visit\)\.catch\(async \(error\) => \{\s*if \(isSkippedVisit\(error\) && !\(await whenPageStays\(\)\)\) throw error;\s*throw asInterruptedUpload\(error\);/);
    const important = source("resources/js/Components/Proposals/ImportantDocumentUploader.jsx");
    assert.match(important, /if \(!isSkippedVisit\(error\)\) throw error;\s*setBusy\(false\);\s*whenPageStays\(\)\.then\(\(stays\) => \{\s*if \(stays\) notifyUnfinishedUpload\(/);
    assert.match(important, /if \(!isSkippedVisit\(error\)\) throw error;\s*\/\/[^\n]*\n\s*setBusy\(false\);\s*(notifyDroppedAction\(\);\s*)?\}\);/, "a remoção descartada também liberta os botões");
    assert.match(important, /useEffect\(\(\) => \(\) => dismissToast\(TOAST_ID\), \[\]\)/, "o aviso fecha-se quando se sai da página");
});

// Revisão do #759 (F2) — uma remoção ou «Enviar Proposta» descartados da fila
// (ticket de suporte enviado entretanto, a página fica) também avisam.
test("remoções e «Enviar Proposta» descartados da fila avisam «Ação interrompida»", () => {
    const queueModule = source("resources/js/lib/emissionVisitQueue.js");
    assert.match(queueModule, /export function notifyDroppedAction\(\)/);
    assert.match(queueModule, /A ação foi interrompida antes de terminar\. Tente novamente\./);

    assert.match(source("resources/js/Components/Proposals/CCUploader.jsx"), /if \(isSkippedVisit\(error\)\) \{\s*notifyDroppedAction\(\);\s*return;\s*\}/);
    assert.match(source("resources/js/Components/Proposals/ImportantDocumentUploader.jsx"), /setBusy\(false\);\s*notifyDroppedAction\(\);\s*\}\);/);
    for (const page of ["resources/js/Pages/Proposal/Insurances/CCUpload.jsx", "resources/js/Pages/Proposal/Funding/CCUpload.jsx"]) {
        const text = source(page);
        assert.match(text, /if \(!isSkippedVisit\(error\)\) throw error;\s*\/\/[^\n]*\n\s*notifyDroppedAction\(\);/, `${page}: o envio descartado não avisa`);
        assert.match(text, /useEffect\(\(\) => dismissDroppedAction, \[\]\)/, `${page}: o aviso não se fecha ao sair`);
    }
});

// Revisão do #759 (F4) — o aviso de uma ação descartada só aparece se a página
// ficou (ticket de suporte); ao sair com «Anterior» não aparece nada.
test("pageStaysAfterDrop: mesma página → true; outra página → false; desliga-se", async () => {
    let path = "/proposta/seguros/carregar-cc";
    let listener = null;
    let unsubscribed = 0;
    const onNextFinish = (cb) => { listener = cb; return () => { unsubscribed++; listener = null; }; };

    const stays = pageStaysAfterDrop(onNextFinish, () => path);
    listener(); // o ticket acaba e a página fica
    assert.equal(await stays, true);
    assert.equal(unsubscribed, 1);

    const leaves = pageStaysAfterDrop(onNextFinish, () => path);
    path = "/proposta/seguros/seguro-de-acidentes-pessoais-step-1"; // «Anterior»
    listener();
    assert.equal(await leaves, false);
    assert.equal(unsubscribed, 2);
});

test("os avisos de descarte esperam pela página e «Ação interrompida» fica 10 s com botão de fechar", () => {
    const queueModule = source("resources/js/lib/emissionVisitQueue.js");
    assert.match(queueModule, /whenPageStays\(\)\.then\(\(stays\) => \{\s*if \(!stays\) return;/);
    assert.match(queueModule, /duration: NOTICE_TOAST_DURATION,\s*closeButton: true/);
});

// Revisão do #759 (F3) — o tipo de documento não muda enquanto um ficheiro
// desse titular carrega ou espera na fila.
test("CCUploader: o tipo de documento fica bloqueado enquanto um ficheiro carrega ou espera", () => {
    const uploader = source("resources/js/Components/Proposals/CCUploader.jsx");
    assert.match(uploader, /const typeLocked = hasAnyUpload \|\| isUploadingAny;/);
    assert.match(uploader, /isUploadingAny = isUploadingFront \|\| isUploadingBack \|\| isUploadingSingle/);
    assert.match(uploader, /disabled=\{typeLocked\}/);
    assert.match(uploader, /if \(typeLocked\) return;/);
    assert.match(uploader, /Aguarde que o carregamento termine para mudar o tipo de documento\./);
});
