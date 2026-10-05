// LF-1433 — a guarda atravessa o helper de preload REAL do Vite 5.4 (revisão B
// do #539): o import de cada página é `__vitePreload(() => import(...))`, cujo
// `baseModule().catch(handlePreloadError)` dispara `vite:preloadError` e, se o
// evento for cancelado, RESOLVE com `undefined` (o Inertia rebentava em
// `undefined.default`). Estes testes conduzem esse formato, não um resolve à mão.
import { test } from "node:test";
import assert from "node:assert/strict";
import {
    installChunkReload, guardPageResolve, handleChunkError, chunkKeyFromError, chunkUrlFromError,
    BANNER_ID, UNSAVED_INPUT_EVENT, NO_URL_BUCKET_MS,
} from "../../resources/js/lib/chunkReload.js";

// mesmo formato de node_modules/vite/dist/node/chunks/dep-BK3b2jBa.js (preload/handlePreloadError)
function vitePreload(win, baseModule) {
    function handlePreloadError(err) {
        const e = new Event("vite:preloadError", { cancelable: true });
        e.payload = err;
        win.dispatchEvent(e);
        if (!e.defaultPrevented) throw err;
    }
    return Promise.resolve().then(() => baseModule().catch(handlePreloadError));
}

function fakeDoc() {
    const doc = new EventTarget();
    const nodes = new Map();
    doc.getElementById = (id) => nodes.get(id) ?? null;
    doc.createElement = (tag) => {
        const el = new EventTarget();
        Object.assign(el, { tagName: tag.toUpperCase(), style: {}, setAttribute() {}, append() {} });
        return el;
    };
    doc.body = { appendChild: (el) => { el.remove = () => nodes.delete(el.id); nodes.set(el.id, el); } };
    doc.drafts = [];
    doc.querySelectorAll = (sel) => (sel === "[data-lf-draft]" ? doc.drafts : []);
    return doc;
}

function fakeWin({ storage = "mem" } = {}) {
    const win = new EventTarget();
    win.document = fakeDoc();
    const m = new Map();
    const mem = { getItem: (k) => m.get(k) ?? null, setItem: (k, v) => m.set(k, v) };
    Object.defineProperty(win, "sessionStorage", {
        get() {
            if (storage === "blocked") throw new DOMException("The operation is insecure.", "SecurityError");
            return mem;
        },
    });
    win.reloads = 0;
    win.location = { reload: () => { win.reloads++; } };
    return win;
}

const URL_A = "https://lfimovida.pt/build/assets/Index-dead.js";
const chunkError = (url = URL_A) => new TypeError(`Failed to fetch dynamically imported module: ${url}`);

// @inertiajs/react 1.2.0 createInertiaApp: l = o => Promise.resolve(c(o)).then(y => y.default || y)
const inertiaOutcome = (win, run, error) => {
    const resolve = guardPageResolve(() => vitePreload(win, () => Promise.reject(error)), run);
    return Promise.race([
        Promise.resolve(resolve("Index")).then((y) => y.default || y).then(() => "resolved", (e) => `rejected: ${e.message}`),
        new Promise((r) => setTimeout(() => r("pending"), 30)),
    ]);
};

const typeInto = (win, target) => {
    const ev = new Event("input");
    Object.defineProperty(ev, "target", { value: target });
    win.document.dispatchEvent(ev);
};
const navigate = (win, component, url, preserveState) => {
    if (preserveState !== undefined) {
        win.document.dispatchEvent(new CustomEvent("inertia:start", { detail: { visit: { preserveState } } }));
    }
    win.document.dispatchEvent(new CustomEvent("inertia:navigate", { detail: { page: { component, url } } }));
};

test("chunk de página obsoleto pelo helper do Vite: recarrega uma vez e o Inertia fica pendente", async () => {
    const win = fakeWin();
    const infos = [];
    const { run } = installChunkReload({ win, onInfo: (r, e) => infos.push([r, e]) });
    const err = chunkError();
    assert.equal(await inertiaOutcome(win, run, err), "pending");
    assert.equal(win.reloads, 1);
    // uma só decisão por erro, com o MESMO objeto que o GlitchTip vê (beforeSend por identidade)
    assert.equal(infos.length, 1);
    assert.equal(infos[0][0], "reload");
    assert.equal(infos[0][1], err);
});

test("com texto por guardar: aviso, sem recarregar, Inertia pendente", async () => {
    const win = fakeWin();
    const { run } = installChunkReload({ win });
    typeInto(win, { tagName: "TEXTAREA" });
    assert.equal(await inertiaOutcome(win, run, chunkError()), "pending");
    assert.equal(win.reloads, 0);
    assert.ok(win.document.getElementById(BANNER_ID));
});

test("o mesmo chunk depois de recarregar (novo erro) desiste e rejeita com o erro original", async () => {
    const win = fakeWin();
    const { run } = installChunkReload({ win });
    await inertiaOutcome(win, run, chunkError());
    const again = chunkError();
    assert.equal(await inertiaOutcome(win, run, again), `rejected: ${again.message}`);
    assert.equal(win.reloads, 1);
});

test("contenteditable (Quill) conta como texto por guardar, e o evento do editor também", () => {
    const win = fakeWin();
    const g = installChunkReload({ win });
    typeInto(win, { tagName: "DIV", isContentEditable: true });
    assert.equal(g.isDirty(), true);

    const win2 = fakeWin();
    const g2 = installChunkReload({ win: win2 });
    typeInto(win2, { tagName: "DIV", isContentEditable: false });
    assert.equal(g2.isDirty(), false);
    win2.document.dispatchEvent(new Event(UNSAVED_INPUT_EVENT));
    assert.equal(g2.isDirty(), true);
});

test("router.reload / parcial / preserveState não limpam o texto; trocar de página limpa", () => {
    const win = fakeWin();
    const g = installChunkReload({ win });
    navigate(win, "Clients/Show", "/clientes/1");
    typeInto(win, { tagName: "INPUT", type: "text" });
    navigate(win, "Clients/Show", "/clientes/1", true); // router.reload
    assert.equal(g.isDirty(), true);
    navigate(win, "Clients/Show", "/clientes/1?tab=emails", true); // filtro com preserveState
    assert.equal(g.isDirty(), true);
    navigate(win, "Clients/Index", "/clientes", false);
    assert.equal(g.isDirty(), false);
    typeInto(win, { tagName: "INPUT", type: "text" });
    navigate(win, "Clients/Index", "/clientes?page=2", false); // mesmo componente, remontado
    assert.equal(g.isDirty(), false);
});

test("sessionStorage bloqueado (SecurityError no getter): não rebenta, mostra o aviso em vez de recarregar", async () => {
    const win = fakeWin({ storage: "blocked" });
    const { run } = installChunkReload({ win });
    assert.equal(await inertiaOutcome(win, run, chunkError()), "pending");
    assert.equal(win.reloads, 0);
    assert.ok(win.document.getElementById(BANNER_ID));
});

test("o aviso não gasta a chave: ignorado, o mesmo link volta a mostrá-lo; o botão grava e recarrega", async () => {
    const win = fakeWin();
    const { run } = installChunkReload({ win });
    typeInto(win, { tagName: "INPUT", type: "text" });
    assert.equal(await inertiaOutcome(win, run, chunkError()), "pending");
    win.document.getElementById(BANNER_ID).remove(); // «×»
    assert.equal(await inertiaOutcome(win, run, chunkError()), "pending");
    assert.equal(win.reloads, 0);
    assert.equal(win.sessionStorage.getItem("lf-chunk-reload:" + URL_A), null);

    let reloadFromBanner;
    const c = { storage: win.sessionStorage, reload: () => win.reloads++, hasUnsavedInput: () => true, showBanner: (r) => { reloadFromBanner = r; } };
    assert.equal(handleChunkError(URL_A, c), "banner");
    reloadFromBanner();
    assert.equal(win.reloads, 1);
    assert.equal(handleChunkError(URL_A, c), "skip");
});

test("chave: caminho relativo do CSS; sem caminho (Safari) = página + janela de 5 min", () => {
    const css = new Error("Unable to preload CSS for /build/assets/Index-abc.css");
    assert.equal(chunkUrlFromError(css), "/build/assets/Index-abc.css");
    const safari = new TypeError("Importing a module script failed.");
    const t = 10 * NO_URL_BUCKET_MS;
    const k1 = chunkKeyFromError(safari, { component: "Clients/Index", now: t });
    assert.equal(k1, chunkKeyFromError(safari, { component: "Clients/Index", now: t + 1000 }));
    assert.notEqual(k1, chunkKeyFromError(safari, { component: "Clients/Index", now: t + NO_URL_BUCKET_MS }));
    assert.notEqual(k1, chunkKeyFromError(safari, { component: "News/Index", now: t }));
});

test("rascunho num layout persistente (compositor da Mida) sobrevive à navegação e dá aviso", async () => {
    const win = fakeWin();
    const { run } = installChunkReload({ win });
    navigate(win, "Home", "/");
    const composer = { value: "pergunta a meio" };
    win.document.drafts.push(composer);
    typeInto(win, { tagName: "TEXTAREA" });
    navigate(win, "Clients/Index", "/clientes", false); // limpa dirty
    assert.equal(await inertiaOutcome(win, run, chunkError()), "pending");
    assert.equal(win.reloads, 0);
    assert.ok(win.document.getElementById(BANNER_ID));
    composer.value = "  ";
    win.document.getElementById(BANNER_ID).remove();
    assert.equal(await inertiaOutcome(win, run, chunkError()), "pending");
    assert.equal(win.reloads, 1);
});

test("setItem falha (QuotaExceeded) com getItem a funcionar: aviso em vez de página congelada; o botão recarrega", () => {
    let reloads = 0;
    let bannerReload = null;
    const storage = { getItem: () => null, setItem() { throw new DOMException("quota", "QuotaExceededError"); } };
    const c = { storage, reload: () => { reloads++; }, hasUnsavedInput: () => false, showBanner: (r) => { bannerReload = r; } };
    assert.equal(handleChunkError(URL_A, c), "banner");
    assert.equal(reloads, 0);
    assert.equal(typeof bannerReload, "function");
    bannerReload();
    assert.equal(reloads, 1);
});
