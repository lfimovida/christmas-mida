import { usePage } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { recalledValue, rememberValue } from "@/lib/filterMemory";

// LF-279 — um useState que se lembra do valor de um filtro (só no React, sem
// URL) até o browser fechar: sessionStorage, por caminho da página + nome do
// filtro, só para o utilizador que o escolheu. Regras em lib/filterMemory.js.
// Sem sessionStorage comporta-se como um useState normal.
export function useSessionFilter(name, initial) {
    const page = usePage();
    const userId = page?.props?.authUserId;
    const path = String(page?.url ?? (typeof window !== "undefined" ? window?.location?.pathname ?? "" : "")).split(/[?#]/)[0];

    const [value, setValue] = useState(() => {
        const saved = recalledValue(path, name, userId);
        if (saved !== undefined) return saved;
        return typeof initial === "function" ? initial() : initial;
    });

    useEffect(() => {
        rememberValue(path, name, value, userId);
    }, [path, name, value, userId]);

    return [value, setValue];
}
