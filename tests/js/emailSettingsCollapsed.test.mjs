// LF-1406 — as Definições de Email abrem com TUDO colapsado (categorias e tipos),
// cada caixa abre por si, e a pesquisa/filtro mostra o que corresponde expandido.
//
// Renderiza a PÁGINA real (Admin/EmailSettings.jsx) no reactHarness — estado,
// efeitos e re-renders reais — e carrega nos botões e na pesquisa. Um efeito
// «expandir tudo» (reescrito como for) deixa estes testes vermelhos.
//
//   node tests/js/emailSettingsCollapsed.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import React from "react";
import { loadPage } from "./renderPage.mjs";
import { render, act } from "./reactHarness.mjs";
import {
    initialExpanded,
    toggleCategory,
    toggleType,
    isFiltering,
    isCategoryOpen,
    isTypeOpen,
} from "../../resources/js/lib/emailSettingsExpanded.js";

globalThis.window = { Laravel: {}, location: { origin: "http://localhost" }, addEventListener() {}, removeEventListener() {}, axios: { get: () => new Promise(() => {}), post: () => new Promise(() => {}) } };
globalThis.document = { querySelector: () => null, title: "", addEventListener() {}, removeEventListener() {}, createElement: () => ({ style: {}, setAttribute() {}, appendChild() {}, appendChild2() {} }), createTextNode: () => ({}), getElementsByTagName: () => [], head: { appendChild() {} }, body: { addEventListener() {}, removeEventListener() {} } };
globalThis.route = (name) => `/__route__/${name}`;

const Page = await loadPage("Admin/EmailSettings.jsx");

const type = (id, category, name) => ({
    id,
    key: `k${id}`,
    name,
    category,
    description: "d",
    setting: { is_enabled: true, recipient_type: "roles", recipient_roles: [], recipient_emails: [] },
});
const disabled = { ...type(4, "leads", "Delta"), setting: { is_enabled: false, recipient_type: "roles" } };
const legacy = {
    ...type(5, "proposals", "Legado"),
    is_client_facing: true,
    setting: { is_enabled: true, recipient_type: "roles", recipient_roles: ["CEO"], recipient_emails: [] },
};
const props = {
    auth: { user: {} },
    notificationTypes: [type(1, "leads", "Alfa"), type(2, "leads", "Beta"), type(3, "proposals", "Gama"), disabled],
    roles: [],
    userRelatedFields: {},
    categories: ["leads", "proposals"],
    whatsapp: {},
};

const all = (node, pred, out = []) => {
    if (pred(node)) out.push(node);
    for (const c of node.children ?? []) all(c, pred, out);
    return out;
};
const text = (node) => (node.text ?? "") + (node.children ?? []).map(text).join("");
const button = (root, label) => all(root, (n) => n.type === "button" && text(n).includes(label));
const formsOpen = (root) => all(root, (n) => n.type === "label" && text(n).includes("Tipo de Destinat")).length;
const click = (b) => act(() => b.props.onClick());

test("ao entrar, categorias e tipos estão colapsados", () => {
    const root = render(React.createElement(Page, props));
    assert.equal(formsOpen(root), 0, "nenhum formulário de destinatários aberto");
    assert.equal(button(root, "Destinatários").length, 0, "sem categoria aberta não há tipos à vista");
    assert.equal(button(root, "Alfa").length, 0);
    assert.equal(button(root, "Leads e Simulações").length, 1);
});

test("abrir uma categoria mostra os seus tipos, ainda colapsados, e não abre a outra", () => {
    const root = render(React.createElement(Page, props));
    click(button(root, "Leads e Simulações")[0]);
    assert.equal(button(root, "Destinatários").length, 2, "dois tipos de leads à vista");
    assert.equal(formsOpen(root), 0, "mas nenhum formulário aberto");
    assert.equal(all(root, (n) => n.type === "h3" && text(n) === "Gama").length, 0, "propostas continua fechada");
});

test("abrir um tipo não abre os outros; voltar a clicar fecha-o", () => {
    const root = render(React.createElement(Page, props));
    click(button(root, "Leads e Simulações")[0]);
    click(button(root, "Destinatários")[0]);
    assert.equal(formsOpen(root), 1);
    click(button(root, "Esconder destinat")[0]);
    assert.equal(formsOpen(root), 0);
});

test("com pesquisa, o que corresponde aparece expandido; ao limpar volta colapsado", () => {
    const root = render(React.createElement(Page, props));
    const search = all(root, (n) => n.type === "input" && n.props.type === "text")[0];
    act(() => search.props.onChange({ target: { value: "Gama" } }));
    assert.equal(all(root, (n) => n.type === "h3" && text(n) === "Gama").length, 1);
    assert.equal(all(root, (n) => n.type === "h3" && text(n) === "Alfa").length, 0);
    assert.equal(formsOpen(root), 1, "o tipo encontrado vem com o formulário aberto");
    act(() => search.props.onChange({ target: { value: "" } }));
    assert.equal(formsOpen(root), 0);
    assert.equal(all(root, (n) => n.type === "h3").length, 0);
});

test("com filtro de categoria, a categoria vem expandida", () => {
    const root = render(React.createElement(Page, props));
    const sel = all(root, (n) => n.type === "select" && n.props.value === "all")[0];
    act(() => sel.props.onChange({ target: { value: "proposals" } }));
    assert.equal(formsOpen(root), 1);
    act(() => sel.props.onChange({ target: { value: "all" } }));
    assert.equal(formsOpen(root), 0);
});

test("um tipo desativado não tem botão «Destinatários»", () => {
    const root = render(React.createElement(Page, props));
    click(button(root, "Leads e Simulações")[0]);
    assert.equal(all(root, (n) => n.type === "h3" && text(n) === "Delta").length, 1, "Delta está à vista");
    assert.equal(button(root, "Destinatários").length, 2, "só Alfa e Beta (Delta está desativado)");
});

test("ligar um tipo abre logo o seu formulário; desligar esconde-o", () => {
    const root = render(React.createElement(Page, props));
    click(button(root, "Leads e Simulações")[0]);
    const toggles = all(root, (n) => n.type === "input" && n.props.type === "checkbox");
    const off = toggles.find((c) => c.props.checked === false);
    assert.equal(formsOpen(root), 0);
    act(() => off.props.onChange({ target: { checked: true } }));
    assert.equal(formsOpen(root), 1, "o formulário do Delta abriu sozinho");
    act(() => off.props.onChange({ target: { checked: false } }));
    assert.equal(formsOpen(root), 0, "desligar esconde o formulário");
});

test("tipo com o aviso LF-100152 vem aberto (e a sua categoria) ao entrar", () => {
    const root = render(
        React.createElement(Page, { ...props, notificationTypes: [...props.notificationTypes, legacy] })
    );
    assert.equal(all(root, (n) => n.type === "h3" && text(n) === "Legado").length, 1, "categoria aberta");
    assert.equal(all(root, (n) => n.type === "h3" && text(n) === "Gama").length, 1);
    assert.ok(text(root).includes("A configuração gravada não incluía o cliente"), "aviso visível");
    assert.equal(formsOpen(root), 1, "só o tipo com aviso");
    assert.equal(all(root, (n) => n.type === "h3" && text(n) === "Alfa").length, 0, "leads continua fechada");
});

test("durante a pesquisa o cabeçalho da categoria não oferece abrir/fechar", () => {
    const root = render(React.createElement(Page, props));
    const search = all(root, (n) => n.type === "input" && n.props.type === "text")[0];
    act(() => search.props.onChange({ target: { value: "Gama" } }));
    const head = button(root, "Propostas")[0];
    assert.equal(head.props.disabled, true);
    assert.ok(!text(head).includes("−") && !text(head).includes("+"));
});

test("helpers: estado independente por categoria e por tipo", () => {
    let s = initialExpanded();
    assert.equal(isCategoryOpen(s, "a", false), false);
    assert.equal(isTypeOpen(s, 1, false), false);
    s = toggleType(toggleCategory(s, "a"), 1);
    assert.equal(isCategoryOpen(s, "b", false), false);
    assert.equal(isTypeOpen(s, 2, false), false);
    assert.equal(isTypeOpen(s, 1, false), true);
    assert.equal(isCategoryOpen(initialExpanded(), "a", true), true);
    assert.equal(isFiltering("  ", "all"), false);
    assert.equal(isFiltering("x", "all"), true);
    assert.equal(isFiltering("", "leads"), true);
});

// Hotfix 12.1 — «policy» (migração antiga) e «policies» eram duas caixas, e
// academy/reminders apareciam com a chave crua.
test("policy e policies são uma só caixa «Apólices»; academy e reminders têm nome", () => {
    const root = render(
        React.createElement(Page, {
            ...props,
            notificationTypes: [type(11, "policy", "P1"), type(12, "policies", "P2"), type(13, "academy", "A1"), type(14, "reminders", "R1")],
            categories: ["academy", "policies", "policy", "reminders"],
        })
    );
    assert.equal(button(root, "Apólices").length, 1, "uma só categoria de apólices");
    assert.equal(all(root, (n) => n.type === "option" && text(n) === "Apólices").length, 1, "uma só opção no filtro");
    assert.equal(all(root, (n) => n.type === "option" && n.props?.value === "policy").length, 0, "sem a opção crua «policy» (vazia ao escolher)");
    assert.equal(button(root, "Academia").length, 1);
    assert.equal(button(root, "Lembretes").length, 1);
    assert.equal(button(root, "academy").length, 0, "sem a chave crua");
    click(button(root, "Apólices")[0]);
    assert.equal(button(root, "Destinatários").length, 2, "os dois tipos dentro da mesma caixa");
});
