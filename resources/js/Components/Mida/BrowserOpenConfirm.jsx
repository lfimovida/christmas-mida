import { useEffect, useId, useRef } from "react";

// LF-100716 (t44 MED-2) — antes de uma corrida na web inteira a pessoa vê o
// URL COMPLETO que a Mida quer abrir e decide: nada abre antes do «Abrir». O
// URL é texto (o React escapa-o), nunca uma ligação clicável.
// t42 (a11y): ao aparecer o foco vai para «Cancelar» — o aviso surge logo a
// seguir a um Enter no campo de texto, e um segundo Enter não pode abrir o site
// sem ser lido. O alertdialog é anunciado pelo leitor de ecrã (sem aria-live,
// que o repetiria). Esc = «Cancelar», só dentro do aviso (não fecha a Mida).
export default function BrowserOpenConfirm({ url, onAnswer, className = "" }) {
    const cancelRef = useRef(null);
    const textId = useId();
    useEffect(() => {
        cancelRef.current?.focus?.();
    }, []);
    const onKeyDown = (e) => {
        if (e.key === "Escape") {
            e.preventDefault?.();
            e.stopPropagation?.();
            onAnswer(false);
        }
    };
    return (
        <div role="alertdialog" aria-label="A Mida quer abrir um site" aria-describedby={textId} onKeyDown={onKeyDown} className={`rounded-lg border border-amber-300 bg-amber-50 p-2 text-xs text-neutral-800 ${className}`}>
            <p id={textId}>
                A Mida quer abrir: <span className="break-all font-mono">{url}</span>
            </p>
            <div className="mt-2 flex gap-2">
                <button type="button" className="rounded-lg bg-neutral-900 px-2 py-1 text-white" onClick={() => onAnswer(true)}>Abrir</button>
                <button ref={cancelRef} type="button" className="rounded-lg border border-neutral-400 px-2 py-1" onClick={() => onAnswer(false)}>Cancelar</button>
            </div>
        </div>
    );
}
