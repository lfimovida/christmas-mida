import { createContext, Fragment, useCallback, useContext, useEffect, useMemo, useState } from "react";
import axios from "axios";
import { usePage } from "@inertiajs/react";
import { applyLanguageHeader, CLIENT_LANG_HEADER, enabledLanguages, pickLanguage, STORAGE_KEY, translate, translateRich } from "./core";

// LF-1814 — a língua escolhida na página do cliente. Fica no dispositivo
// (localStorage, sem conta nem cookie de servidor) e só vale se o ambiente a
// ligar; numa página sem a flag devolve sempre português.

const readStored = () => {
    try {
        return window.localStorage.getItem(STORAGE_KEY);
    } catch {
        return null;
    }
};

const LanguageContext = createContext(null);

export function ClientPageLanguageProvider({ children }) {
    const { features } = usePage().props;
    const enabled = useMemo(() => enabledLanguages(features), [features]);
    const [chosen, setChosen] = useState(() => (typeof window === "undefined" ? null : readStored()));
    const lang = pickLanguage(chosen, enabled);

    // The server answers in the same language (validation errors, refusals:
    // lang/en.json via the ClientPageLocale middleware). Inertia visits go
    // through this axios, so the header rides on every post/delete of the page.
    // <html lang> follows the language actually shown, also on a reload with
    // «en» stored (setLanguage alone only covered a click; revisão t40).
    useEffect(() => {
        try {
            document.documentElement.lang = lang === "pt" ? "pt-PT" : lang;
        } catch {
            /* sem documento */
        }
    }, [lang]);

    useEffect(() => {
        applyLanguageHeader(axios.defaults.headers.common, lang);
        return () => {
            delete axios.defaults.headers.common[CLIENT_LANG_HEADER];
        };
    }, [lang]);

    const setLanguage = useCallback((next) => {
        setChosen(next);
        try {
            window.localStorage.setItem(STORAGE_KEY, next);
        } catch {
            /* sem armazenamento a escolha vale só nesta visita */
        }
    }, []);

    const value = useMemo(() => ({ lang, enabled, setLanguage }), [lang, enabled, setLanguage]);
    return <LanguageContext.Provider value={value}>{children}</LanguageContext.Provider>;
}

/** { lang, enabled, setLanguage }; fora do provider = português e nada ligado. */
export function useClientPageLanguage() {
    return useContext(LanguageContext) ?? { lang: "pt", enabled: ["pt"], setLanguage: () => {} };
}

/**
 * const { t, rich, lang } = useT(dict)
 *   t("key", { name })                      → string
 *   rich("key", { b: (c) => <strong>{c}</strong> }, vars) → nós React
 */
export function useT(dict) {
    const { lang } = useClientPageLanguage();
    return useMemo(() => {
        const t = (key, vars) => translate(dict, lang, key, vars);
        const rich = (key, tags = {}, vars) =>
            translateRich(dict, lang, key, vars).map((part, i) =>
                typeof part === "string" ? (
                    <Fragment key={i}>{part}</Fragment>
                ) : tags[part.tag] ? (
                    <Fragment key={i}>{tags[part.tag](part.children)}</Fragment>
                ) : (
                    <Fragment key={i}>{part.children}</Fragment>
                ),
            );
        return { t, rich, lang };
    }, [dict, lang]);
}
