// LF-100716 (t44 MED-2) — antes de uma corrida na web inteira a pessoa vê o
// URL COMPLETO que a Mida quer abrir e decide: nada abre antes do «Abrir». O
// URL é texto (o React escapa-o), nunca uma ligação clicável.
export default function BrowserOpenConfirm({ url, onAnswer, className = "" }) {
    return (
        <div role="alertdialog" aria-label="A Mida quer abrir um site" className={`rounded-lg border border-amber-300 bg-amber-50 p-2 text-xs text-neutral-800 ${className}`}>
            <p>
                A Mida quer abrir: <span className="break-all font-mono">{url}</span>
            </p>
            <div className="mt-2 flex gap-2">
                <button type="button" className="rounded-lg bg-neutral-900 px-2 py-1 text-white" onClick={() => onAnswer(true)}>Abrir</button>
                <button type="button" className="rounded-lg border border-neutral-400 px-2 py-1" onClick={() => onAnswer(false)}>Cancelar</button>
            </div>
        </div>
    );
}
