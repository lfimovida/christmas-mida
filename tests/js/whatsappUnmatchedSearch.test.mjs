import test from "node:test";
import assert from "node:assert/strict";
import React from "react";
import { writeFileSync } from "node:fs";
import { join } from "node:path";
import { bundleDir } from "./bundleDir.mjs";
import { loadPage } from "./renderPage.mjs";
import { render, act, find } from "./reactHarness.mjs";

// Simplificar apenas o layout; a página e a pesquisa são as reais.
const dir = bundleDir("whatsapp-search-");
const layout = join(dir, "layout.js");

writeFileSync(
    layout,
    "export default function Layout({ children }) { return children; }",
);

const Page = await loadPage("WhatsApp/Unmatched.jsx", {
    aliases: {
        "@/Layouts/GenericResponsibilityLayout": layout,
    },
});

function nodes(root, predicate) {
    const found = [];

    for (const child of root.children ?? []) {
        if (predicate(child)) found.push(child);
        found.push(...nodes(child, predicate));
    }

    return found;
}

function text(root) {
    return root.text !== undefined
        ? root.text
        : (root.children ?? []).map(text).join("");
}

function openSearch() {
    const root = render(
        React.createElement(Page, {
            auth: { user: { id: 1 } },
            messages: {
                data: [{
                    id: 1,
                    phone: "+12025550126",
                    message_type: "text",
                    body: "Mensagem de teste",
                    reason_label: "Número sem titular",
                    phone_usable: true,
                }],
                last_page: 1,
            },
        }),
    );

    const button = nodes(
        root,
        (n) => n.type === "button" && text(n) === "Associar",
    )[0];

    act(() => button.props.onClick());

    act(() => {
        find(root, "input").props.onChange({
            target: { value: "Vitor" },
        });
    });

    return root;
}

async function search(root) {
    await act(async () => {
        await find(root, "form").props.onSubmit({
            preventDefault() {},
        });
    });
}

test("falha de ligação mostra erro e permite repetir com sucesso", async () => {
    globalThis.window = {
        axios: {
            get: async () => {
                throw new Error("Network Error");
            },
        },
    };

    const root = openSearch();
    await search(root);

    let alerts = nodes(root, (n) => n.props?.role === "alert");

    assert.equal(alerts.length, 1);
    assert.equal(
        text(alerts[0]),
        "Não foi possível pesquisar. Tenta novamente.",
    );
    assert.doesNotMatch(text(root), /Nenhum titular encontrado/);

    // Repor a ligação e repetir na mesma página.
    window.axios.get = async () => ({
        data: {
            results: [{
                account_holder_id: 10,
                name: "Vitor Teste",
                first_holder: true,
                proposal_id: 43,
                process_number: "TST-43",
            }],
        },
    });

    await search(root);

    alerts = nodes(root, (n) => n.props?.role === "alert");
    assert.equal(alerts.length, 0);
    assert.match(text(root), /Vitor Teste/);
    assert.doesNotMatch(text(root), /Nenhum titular encontrado/);
});

test("pesquisa sem resultados mostra ausência de titulares, sem erro", async () => {
    globalThis.window = {
        axios: {
            get: async () => ({ data: { results: [] } }),
        },
    };

    const root = openSearch();
    await search(root);

    assert.match(
        text(root),
        /Nenhum titular encontrado nos processos que pode ver/,
    );
    assert.equal(
        nodes(root, (n) => n.props?.role === "alert").length,
        0,
    );
});