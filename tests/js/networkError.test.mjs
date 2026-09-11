// LF-100070 — um pedido sem resposta tem de chegar ao utilizador como mensagem
// em pt-PT com repetição, não como «AxiosError: Network Error» por tratar.
//
//   node --test tests/js/networkError.test.mjs
//
// Estes testes EXERCITAM o comportamento (o que é passado ao toast, o que o
// tratador devolve ao Inertia). A versão anterior media texto-fonte — um
// `assert.match(app, /return false;/)` passa com qualquer `return false` no
// ficheiro e deixou passar a falha E1, em que duas das três zonas de upload não
// avisavam ninguém.

import { test } from "node:test";
import assert from "node:assert/strict";

import {
    NETWORK_ERROR_TOAST_ID,
    isNetworkError,
    makeInertiaExceptionHandler,
    notifyUnfinishedUpload,
    unfinishedVisitReason,
    uploadToastId,
} from "../../resources/js/lib/networkError.js";

// Forma real do erro do axios 1.x quando o XHR acaba com status 0.
const networkError = () =>
    Object.assign(new Error("Network Error"), { name: "AxiosError", code: "ERR_NETWORK", isAxiosError: true });

const collector = () => {
    const calls = [];
    return [calls, (options) => calls.push(options)];
};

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

// -- o aviso do upload ------------------------------------------------------

for (const side of ["front", "back", "single"]) {
    test(`a zona «${side}» avisa com mensagem própria e botão de repetir`, () => {
        const [calls, toast] = collector();
        let retried = 0;

        const notified = notifyUnfinishedUpload({
            toast,
            side,
            error: { uploadUnfinished: "network" },
            retry: () => { retried += 1; },
        });

        assert.equal(notified, true);
        assert.equal(calls.length, 1);
        const t = calls[0];
        assert.equal(t.type, "error");
        assert.equal(t.message, "Falha na ligação");
        assert.match(t.description, /Verifique a ligação à internet/);
        // E5: id POR ZONA — com um id partilhado, o verso substituía o aviso da
        // frente e levava com ele o botão de repetir.
        assert.equal(t.id, uploadToastId(side));
        assert.notEqual(t.id, NETWORK_ERROR_TOAST_ID);
        // E4: não pode desaparecer ao fim dos 4 s por omissão do sonner. Compara-se
        // com um valor CONCRETO — comparar com a própria constante deixava passar
        // uma mudança que a pusesse de volta nos 4 s.
        assert.ok(t.duration === Infinity || t.duration >= 10000, `aviso com repetição não pode durar ${t.duration}ms`);
        assert.equal(t.closeButton, true);
        assert.equal(t.action.label, "Tentar novamente");

        t.action.onClick();
        assert.equal(retried, 1, "o botão tem de repetir ESTA zona");
    });
}

test("cada zona tem o seu id, para dois avisos poderem coexistir", () => {
    const ids = new Set(["front", "back", "single"].map(uploadToastId));
    assert.equal(ids.size, 3);
});

test("razões diferentes, mensagens diferentes", () => {
    for (const [reason, title] of [["interrupted", "Carregamento interrompido"], ["server", "O documento não foi carregado"]]) {
        const [calls, toast] = collector();
        notifyUnfinishedUpload({ toast, side: "front", error: { uploadUnfinished: reason }, retry() {} });
        assert.equal(calls[0].message, title);
        assert.equal(calls[0].action.label, "Tentar novamente");
    }
});

test("um erro que o onError já mostrou não gera segundo aviso", () => {
    const [calls, toast] = collector();
    assert.equal(notifyUnfinishedUpload({ toast, side: "front", error: new Error("upload failed"), retry() {} }), false);
    assert.equal(calls.length, 0);
});

// -- o tratador global do Inertia -------------------------------------------

test("um erro de rede do Inertia vira aviso pt-PT e fica TRATADO", () => {
    const [calls, toast] = collector();
    const captured = [];
    const handler = makeInertiaExceptionHandler({ toast, capture: (e) => captured.push(e) });

    const exception = networkError();
    const result = handler({ detail: { exception } });

    // false é o que faz o Inertia NÃO voltar a rejeitar a promessa.
    assert.equal(result, false);
    assert.equal(calls.length, 1);
    assert.equal(calls[0].id, NETWORK_ERROR_TOAST_ID);
    assert.equal(calls[0].message, "Sem ligação ao servidor");
    assert.ok(calls[0].duration >= 10000, "o aviso tem de durar mais do que os 4 s por omissão");
    assert.deepEqual(captured, [exception], "continua a contar no GlitchTip");
});

test("o que não é erro de rede passa ao lado, e continua a subir", () => {
    const [calls, toast] = collector();
    const handler = makeInertiaExceptionHandler({ toast, capture: () => { throw new Error("não devia contar"); } });

    assert.equal(handler({ detail: { exception: Object.assign(networkError(), { response: { status: 500 } }) } }), undefined);
    assert.equal(handler({ detail: {} }), undefined);
    assert.equal(handler({}), undefined);
    assert.equal(calls.length, 0);
});
