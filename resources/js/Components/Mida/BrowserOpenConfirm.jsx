import { useEffect, useId, useRef } from "react";

// LF-100716 (t44 MED-2) — antes de uma corrida na web inteira a pessoa vê o
// URL COMPLETO que a Mida quer abrir e decide: nada abre antes do «Abrir». O
// URL é texto (o React escapa-o), nunca uma ligação clicável.
// t42 (a11y): ao aparecer o foco vai para «Abrir» e o leitor de ecrã anuncia-o
// (alertdialog + aria-live); Esc = «Cancelar». Sem isto, quem usa o teclado ou
// um leitor de ecrã nunca o via e a corrida ficava à espera.
export default function BrowserOpenConfirm({ url, onAnswer, className = "" }) {
    const openRef = useRef(null);
    const textId = useId();
    useEffect(() => {
        openRef.current?.focus?.();
        if (typeof document === "undefined" || typeof document.addEventListener !== "function") return undefined;
        const onKey = (e) => {
            if (e.key === "Escape") {
                e.preventDefault?.();
                onAnswer(false);
            }
        };
        document.addEventListener("keydown", onKey);
        return () => document.removeEventListener("keydown", onKey);
    }, [onAnswer]);
    return (
        <div role="alertdialog" aria-live="assertive" aria-label="A Mida quer abrir um site" aria-describedby={textId} className={`rounded-lg border border-amber-300 bg-amber-50 p-2 text-xs text-neutral-800 ${className}`}>
            <p id={textId}>
                A Mida quer abrir: <span className="break-all font-mono">{url}</span>
            </p>
            <div className="mt-2 flex gap-2">
                <button ref={openRef} type="button" className="rounded-lg bg-neutral-900 px-2 py-1 text-white" onClick={() => onAnswer(true)}>Abrir</button>
                <button type="button" className="rounded-lg border border-neutral-400 px-2 py-1" onClick={() => onAnswer(false)}>Cancelar</button>
            </div>
        </div>
    );
}
