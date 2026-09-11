// LF-100070 — um pedido sem resposta tem de chegar ao utilizador como
// mensagem em pt-PT, não como «AxiosError: Network Error» por tratar.
//
//   node --test tests/js/networkError.test.mjs

import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";

import {
    isNetworkError,
    unfinishedVisitReason,
} from "../../resources/js/lib/networkError.js";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const read = (path) => readFileSync(join(ROOT, path), "utf8");

// Forma real do erro do axios 1.x quando o XHR acaba com status 0.
const networkError = () =>
    Object.assign(new Error("Network Error"), { name: "AxiosError", code: "ERR_NETWORK", isAxiosError: true });

test("um pedido sem resposta é um erro de rede", () => {
    assert.equal(isNetworkError(networkError()), true);
    assert.equal(isNetworkError(Object.assign(new Error("timeout of 0ms exceeded"), { code: "ECONNABORTED" })), true);
});

test("uma resposta do servidor, um cancelamento ou lixo não são erro de rede", () => {
    assert.equal(isNetworkError(Object.assign(networkError(), { response: { status: 413 } })), false);
    assert.equal(isNetworkError(Object.assign(new Error("canceled"), { name: "CanceledError", code: "ERR_CANCELED" })), false);
    assert.equal(isNetworkError(new Error("Cannot read properties of undefined")), false);
    assert.equal(isNetworkError(undefined), false);
    assert.equal(isNetworkError("Network Error"), false);
});

test("porque é que uma visita acabou sem onSuccess nem onError", () => {
    assert.equal(unfinishedVisitReason({ interrupted: true }, undefined), "interrupted");
    assert.equal(unfinishedVisitReason({ cancelled: true }, networkError()), "interrupted");
    assert.equal(unfinishedVisitReason({ completed: true }, networkError()), "network");
    assert.equal(unfinishedVisitReason({ completed: true }, undefined), "server");
});

test("a app trata o erro de rede do Inertia em vez de o deixar subir por tratar", () => {
    const app = read("resources/js/app.jsx");
    assert.match(app, /router\.on\(\s*['"]exception['"]/);
    assert.match(app, /isNetworkError\(/);
    // Devolver false é o que faz o Inertia NÃO voltar a rejeitar a promessa.
    assert.match(app, /return false;/);
});

test("o upload do CC resolve a promessa também quando a visita acaba sem resposta", () => {
    const uploader = read("resources/js/Components/Proposals/CCUploader.jsx");
    const posts = uploader.match(/router\.post\(/g) ?? [];
    const finishes = uploader.match(/onFinish:\s*settleUnfinished/g) ?? [];
    assert.ok(posts.length >= 2, "esperava os dois router.post do upload");
    assert.equal(finishes.length, posts.length, "cada router.post do upload precisa do onFinish que desbloqueia o spinner");
});
