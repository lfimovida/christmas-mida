import { createContext, Fragment, useCallback, useContext, useMemo, useState } from "react";
import { usePage } from "@inertiajs/react";
import { enabledLanguages, parseRich, pickLanguage, STORAGE_KEY, translate } from "./core";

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

    const setLanguage = useCallback((next) => {
        setChosen(next);
        try {
            window.localStorage.setItem(STORAGE_KEY, next);
        } catch {
            /* sem armazenamento a escolha vale só nesta visita */
        }
        try {
            document.documentElement.lang = next === "pt" ? "pt-PT" : next;
        } catch {
            /* render no servidor */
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
            parseRich(t(key, vars)).map((part, i) =>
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
