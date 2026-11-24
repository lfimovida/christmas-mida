// LF-1814 — tradução das páginas do cliente (fase 1: inglês).
//
// O português é o original e a fonte de cada dicionário. As outras línguas são
// traduções fixas, revistas uma vez por uma pessoa (decisão do André, 16/11),
// e só aparecem quando o ambiente as liga (CLIENT_PAGE_TRANSLATION=en →
// `features.clientPageLanguages`). Sem a flag a página fica exatamente como hoje.
//
// Sem React aqui: as funções puras são testadas em node (tests/js/clientPageI18n.test.mjs).

export const LANGUAGES = {
    pt: { label: "Português", note: "original" },
    en: { label: "English" },
};

export const STORAGE_KEY = "lf.clientPageLanguage";
/** Cabeçalho com que a página diz ao servidor em que língua responder (ClientPageLocale.php). */
export const CLIENT_LANG_HEADER = "X-Client-Lang";

/** Põe/tira o cabeçalho num objeto de headers (axios.defaults.headers.common): pt = sem cabeçalho. */
export function applyLanguageHeader(headers, lang) {
    if (!lang || lang === "pt") {
        delete headers[CLIENT_LANG_HEADER];
    } else {
        headers[CLIENT_LANG_HEADER] = lang;
    }
    return headers;
}

/** As línguas que o ambiente liga, além do português (sempre primeiro). */
export function enabledLanguages(features) {
    const on = Array.isArray(features?.clientPageLanguages) ? features.clientPageLanguages : [];
    return ["pt", ...on.filter((l) => l !== "pt" && Object.prototype.hasOwnProperty.call(LANGUAGES, l))];
}

/** A língua guardada no dispositivo, se ainda estiver ligada; senão português. */
export function pickLanguage(stored, enabled) {
    return typeof stored === "string" && enabled.includes(stored) ? stored : "pt";
}

const fill = (text, vars) =>
    text.replace(/\{(\w+)\}/g, (m, k) => (vars && vars[k] !== undefined && vars[k] !== null ? String(vars[k]) : m));

/**
 * t(dict, lang, key, vars): o texto na língua pedida, ou o português quando a
 * chave falta nessa língua (o guard test não deixa isso chegar à main).
 * Plurais: `key_one` / `key_other`, escolhidos por `vars.count`.
 */
function template(dict, lang, key, vars) {
    let k = key;
    if (vars && typeof vars.count === "number") {
        const form = `${key}_${vars.count === 1 ? "one" : "other"}`;
        if (dict.pt?.[form] !== undefined) k = form;
    }
    return dict[lang]?.[k] ?? dict.pt?.[k];
}

export function translate(dict, lang, key, vars) {
    const text = template(dict, lang, key, vars);
    return text === undefined ? key : fill(text, vars);
}

/**
 * Como parseRich(translate(...)), mas a marcação lê-se no texto do dicionário
 * ANTES de entrarem as variáveis: um nome de titular ou de banco com «<b>»
 * fica texto, nunca vira negrito (revisão t40 do #1381).
 */
export function translateRich(dict, lang, key, vars) {
    const text = template(dict, lang, key, vars);
    if (text === undefined) return [key];
    return parseRich(text).map((part) =>
        typeof part === "string" ? fill(part, vars) : { tag: part.tag, children: fill(part.children, vars) },
    );
}

/**
 * Texto com marcação simples: `<b>…</b>` e outras etiquetas com nome, trocadas
 * pelo que `tags` devolver (ex.: `{ b: (c) => <strong>{c}</strong> }`). Devolve
 * uma lista de pedaços [texto | {tag, children}] para o componente montar.
 * Uma etiqueta sem função em `tags` fica como texto simples, nunca como HTML.
 */
export function parseRich(text) {
    const out = [];
    const re = /<(\w+)>(.*?)<\/\1>/gs;
    let last = 0;
    let m;
    while ((m = re.exec(text))) {
        if (m.index > last) out.push(text.slice(last, m.index));
        out.push({ tag: m[1], children: m[2] });
        last = re.lastIndex;
    }
    if (last < text.length) out.push(text.slice(last));
    return out;
}

/** As variáveis `{x}` de um texto, para o guard comparar línguas. */
export const placeholders = (text) => [...new Set([...String(text).matchAll(/\{(\w+)\}/g)].map((m) => m[1]))].sort();
/** As etiquetas `<x>` de um texto, idem. */
export const richTags = (text) => [...String(text).matchAll(/<(\w+)>/g)].map((m) => m[1]).sort();
