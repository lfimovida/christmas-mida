// LF-1656 — o resultado da última ação na «Contabilidade» (carregar, corrigir,
// excluir…), desenhado pela própria página. Os redirects destas ações voltam
// ao MESMO URL e o Inertia 1.x não dispara `navigate` nesse caso, por isso o
// toast global do flash (app.jsx) não aparecia: o motivo de um .txt recusado
// nunca se via (Vitor 10/11). As páginas estão em lib/flashToast INLINE_FLASH.
export default function AccountingFlash({ flash }) {
    const items = [
        ["error", flash?.error, "bg-red-50 text-red-700"],
        ["warning", flash?.warning, "bg-amber-50 text-amber-800"],
        ["success", flash?.success, "bg-green-50 text-green-700"],
    ].filter(([, message]) => message);
    if (items.length === 0) return null;
    return (
        <div className="space-y-2">
            {items.map(([kind, message, tone]) => (
                <div key={kind} role={kind === "success" ? "status" : "alert"} className={`rounded-lg text-sm p-4 whitespace-pre-line ${tone}`}>
                    {message}
                </div>
            ))}
        </div>
    );
}
