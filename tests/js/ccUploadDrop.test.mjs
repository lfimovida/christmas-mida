// LF-100070 / revisão E1 — o fluxo de upload do CC, exercitado nas TRÊS zonas.
//
//   node --test tests/js/ccUploadDrop.test.mjs
//
// A falha E1 foi possível porque cada zona tinha a sua cópia do fluxo e uma
// delas ficou sem o aviso. Agora há um só fluxo (runUploadDrop) e estes testes
// passam por lá uma vez por zona: falhar sem avisar volta a ser impossível sem
// partir testes.

import { test } from "node:test";
import assert from "node:assert/strict";

import { runUploadDrop } from "../../resources/js/lib/ccUploadDrop.js";
import { uploadToastId } from "../../resources/js/lib/networkError.js";

const file = (over = {}) => ({ name: "cc.jpg", size: 1024, type: "image/jpeg", ...over });

function harness(overrides = {}) {
    const toasts = [];
    const uploading = [];
    const uploaded = [];
    const uploads = [];
    const dismissed = [];
    return {
        toasts, uploading, uploaded, uploads, dismissed,
        args: {
            acceptedFiles: [file()],
            side: "front",
            compress: async (f) => f,
            toast: (o) => toasts.push(o),
            dismiss: (id) => dismissed.push(id),
            upload: async (f) => { uploads.push(f); },
            setUploading: (v) => uploading.push(v),
            onUploaded: (f) => uploaded.push(f),
            ...overrides,
        },
    };
}

// O fluxo regista o erro na consola; não queremos ruído no output dos testes.
async function quiet(fn) {
    const original = console.error;
    console.error = () => {};
    try { return await fn(); } finally { console.error = original; }
}

for (const side of ["front", "back", "single"]) {
    test(`«${side}»: um upload sem resposta avisa o cliente e oferece repetir`, async () => {
        const h = harness({
            side,
            upload: async () => { throw Object.assign(new Error("upload unfinished"), { uploadUnfinished: "network" }); },
        });

        const result = await quiet(() => runUploadDrop(h.args));

        assert.equal(result, "failed");
        assert.equal(h.toasts.length, 1, "uma falha = um aviso");
        assert.equal(h.toasts[0].id, uploadToastId(side));
        assert.equal(h.toasts[0].message, "Falha na ligação");
        assert.equal(h.toasts[0].action.label, "Tentar novamente");
        // O spinner tem de parar — era o outro meio sintoma do LF-100070.
        assert.deepEqual(h.uploading, [true, false]);
    });

    test(`«${side}»: o botão repete o upload desta zona`, async () => {
        let attempts = 0;
        const h = harness({
            side,
            upload: async (f) => {
                attempts += 1;
                if (attempts === 1) throw Object.assign(new Error("x"), { uploadUnfinished: "network" });
                h.uploads.push(f);
            },
        });

        await quiet(() => runUploadDrop(h.args));
        await quiet(() => h.toasts[0].action.onClick());

        assert.equal(attempts, 2, "repetir volta a tentar o mesmo ficheiro, na mesma zona");
    });

    test(`«${side}»: um upload que corre bem não avisa de nada`, async () => {
        const h = harness({ side });

        const result = await runUploadDrop(h.args);

        assert.equal(result, "uploaded");
        assert.deepEqual(h.toasts, []);
        assert.equal(h.uploads.length, 1);
        assert.equal(h.uploaded.length, 1);
        assert.deepEqual(h.uploading, [true, false]);
    });
}

test("sem ficheiro não acontece nada", async () => {
    const h = harness({ acceptedFiles: [] });
    assert.equal(await runUploadDrop(h.args), "skipped");
    assert.deepEqual(h.toasts, []);
    assert.deepEqual(h.uploading, []);
});

test("um PDF acima de 16MB é recusado no browser, com mensagem de TAMANHO", async () => {
    const h = harness({ acceptedFiles: [file({ name: "cc.pdf", type: "application/pdf", size: 17 * 1024 * 1024 })] });

    assert.equal(await runUploadDrop(h.args), "too-large");
    // Contra o TEXTO, não contra a constante do próprio módulo: comparar com
    // SIZE_ERROR_MESSAGE deixava passar uma mutação que a esvaziasse — o cliente
    // ficava com um aviso em branco.
    assert.match(h.toasts[0].message, /16MB/);
    assert.match(h.toasts[0].message, /não foi carregado corretamente/);
    assert.equal(h.uploads.length, 0, "nem chega a sair do browser");
});

test("uma imagem que nem comprimida cabe dá mensagem de imagem grande, não de rede", async () => {
    const h = harness({
        compress: async () => { throw Object.assign(new Error("too large"), { imageTooLarge: true }); },
    });

    assert.equal(await runUploadDrop(h.args), "compression-failed");
    assert.equal(h.toasts[0].message, "Imagem demasiado grande");
    assert.equal(h.uploads.length, 0);
});

// A ligação entre as três zonas e o fluxo partilhado é a única coisa que, sem
// DOM, não se consegue exercitar: fica uma asserção sobre o componente — mas
// sobre os três lados CONCRETOS, não sobre texto qualquer.
test("o CCUploader liga as três zonas ao fluxo partilhado, uma vez cada", async () => {
    const { readFileSync } = await import("node:fs");
    const src = readFileSync(new URL("../../resources/js/Components/Proposals/CCUploader.jsx", import.meta.url), "utf8");

    // O TRIPLO completo: só o lado deixava passar
    // `dropHandlerFor('back', setIsUploadingFront, setFrontFile)` — a zona do
    // verso a mexer no spinner e no cartão da frente.
    const expected = {
        front: "dropHandlerFor('front', setIsUploadingFront, setFrontFile)",
        back: "dropHandlerFor('back', setIsUploadingBack, setBackFile)",
        single: "dropHandlerFor('single', setIsUploadingSingle, setSingleFile)",
    };
    for (const [side, wiring] of Object.entries(expected)) {
        const calls = src.split(wiring).length - 1;
        assert.equal(calls, 1, `a zona ${side} tem de estar ligada exatamente uma vez, aos seus próprios setters: ${wiring}`);
    }
    assert.equal((src.match(/runUploadDrop\(/g) ?? []).length, 1, "um só fluxo, partilhado pelas três");

    // Um aviso persistente vive fora da árvore React: se o componente sair sem o
    // fechar, o botão «Tentar novamente» sobrevive à navegação e anexa o
    // documento à proposta seguinte. Sem DOM, é o que se consegue verificar.
    assert.match(src, /useEffect\(\(\) => \(\) =>/, "falta a limpeza ao desmontar");
    assert.match(src, /dismissToast\(uploadToastId\(side\)\)/, "a limpeza tem de fechar os avisos das três zonas");

    // Revisão F1: trocar o tipo de documento fecha os avisos pendentes (o retry
    // reenviaria com o tipo antigo). Um efeito que fecha as três zonas e que
    // depende SÓ de documentType.
    assert.match(
        src,
        /useEffect\(\(\) => \{\s*\['front', 'back', 'single'\]\.forEach\(\(side\) => dismissToast\(uploadToastId\(side\)\)\);\s*\}, \[documentType\]\);/,
        "falta fechar os avisos pendentes quando muda o tipo de documento"
    );
});

// Revisão F1 (merge-train): falha → novo ficheiro na MESMA zona → o aviso com
// o «Tentar novamente» do ficheiro antigo fecha-se antes do novo envio.
test("um novo ficheiro na mesma zona fecha o aviso do que falhou", async () => {
    for (const side of ["front", "back", "single"]) {
        const h = harness({ side, upload: async () => { const e = new Error("x"); e.uploadUnfinished = "network"; throw e; } });
        await quiet(() => runUploadDrop(h.args));
        assert.equal(h.toasts.filter((t) => t.id === uploadToastId(side) && t.action).length, 1, `${side}: a falha avisa com retry`);

        const good = { ...h.args, acceptedFiles: [file({ name: "melhor.jpg" })], upload: async (f) => { h.uploads.push(f); } };
        const before = h.dismissed.length;
        assert.equal(await runUploadDrop(good), "uploaded");
        assert.deepEqual(h.dismissed.slice(before), [uploadToastId(side)], `${side}: o aviso antigo fecha-se`);
    }
});
