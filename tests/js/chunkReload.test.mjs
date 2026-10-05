// LF-1433 — guarda do recarregamento por chunk obsoleto.
import { test } from "node:test";
import assert from "node:assert/strict";
import {
    isChunkLoadError, chunkUrlFromError, handleChunkError, guardPageResolve,
} from "../../resources/js/lib/chunkReload.js";

const memStorage = () => {
    const m = new Map();
    return { getItem: (k) => m.get(k) ?? null, setItem: (k, v) => m.set(k, v) };
};
const ctx = (over = {}) => {
    const c = { reloads: 0, banners: 0, storage: memStorage(), hasUnsavedInput: () => false, ...over };
    c.reload = () => { c.reloads++; };
    c.showBanner = () => { c.banners++; };
    return c;
};
const A = "https://lfimovida.pt/build/assets/Welcome-abc.js";
const B = "https://lfimovida.pt/build/assets/Index-def.js";

test("reconhece o erro e extrai o URL", () => {
    const e = new TypeError(`Failed to fetch dynamically imported module: ${A}`);
    assert.equal(isChunkLoadError(e), true);
    assert.equal(chunkUrlFromError(e), A);
    assert.equal(isChunkLoadError(new Error("outro erro")), false);
});

test("recarrega uma vez, não duas; outro chunk recarrega de novo", () => {
    const c = ctx();
    assert.equal(handleChunkError(A, c), "reload");
    assert.equal(handleChunkError(A, c), "skip");
    assert.equal(c.reloads, 1);
    assert.equal(handleChunkError(B, c), "reload");
    assert.equal(c.reloads, 2);
});

test("com campos por guardar mostra aviso em vez de recarregar", () => {
    const c = ctx({ hasUnsavedInput: () => true });
    assert.equal(handleChunkError(A, c), "banner");
    assert.equal(c.reloads, 0);
    assert.equal(c.banners, 1);
});

test("sem sessionStorage não recarrega às cegas", () => {
    const c = ctx({ storage: { getItem() { throw new Error("x"); }, setItem() {} } });
    assert.equal(handleChunkError(A, c), "skip");
    assert.equal(c.reloads, 0);
});

test("guardPageResolve: chunk falhado não rejeita; outros erros e skip rejeitam", async () => {
    const chunkErr = async () => { throw new TypeError(`Failed to fetch dynamically imported module: ${A}`); };
    const bad = guardPageResolve(chunkErr, () => "reload");
    assert.equal(await Promise.race([bad("X"), new Promise((r) => setTimeout(() => r("pending"), 20))]), "pending");
    const other = guardPageResolve(async () => { throw new Error("boom"); }, () => "reload");
    await assert.rejects(other("X"), /boom/);
    const skipped = guardPageResolve(chunkErr, () => "skip");
    await assert.rejects(skipped("X"), /Failed to fetch/);
});
