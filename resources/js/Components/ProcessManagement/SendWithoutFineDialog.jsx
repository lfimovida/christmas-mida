// LF-100233 — confirmação do «Enviar» do relatório ao cliente quando o PDF do
// mapa leva colunas cuja FINE de origem já não é válida (apagada, ou passada
// para outro banco — LF-100411). O aviso é só para a
// GC: o PDF (que segue anexado ao email do cliente) não leva texto nenhum
// sobre isto — decisão do André (opção 2 do #427).
//
// `warnings` vem de simSendFineWarnings: [{ label, banks }], um por cenário.
export default function SendWithoutFineDialog({ warnings = [], onCancel, onConfirm }) {
    if (!warnings || !warnings.length) return null;

    return (
        <div
            className="fixed inset-0 z-[60] bg-black/50 flex items-center justify-center p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="send-without-fine-title"
            onClick={onCancel}
        >
            <div
                className="bg-white rounded-xl p-6 sm:p-8 max-w-lg w-full shadow-xl"
                onClick={(e) => e.stopPropagation()}
            >
                <h3 id="send-without-fine-title" className="text-lg font-bold text-gray-900 mb-2">
                    Há colunas sem FINE válida
                </h3>
                <p className="text-sm text-gray-600 mb-3">
                    A FINE de onde vieram os valores destas colunas já não é válida: foi apagada, ou passou
                    para outro banco. O mapa de simulações vai seguir para o cliente com estes valores tal
                    como estão:
                </p>
                <ul className="text-sm text-gray-800 mb-3 list-disc pl-5 space-y-1">
                    {warnings.map((w, i) => (
                        <li key={i}>
                            {w.label ? <><strong>{w.label}:</strong> </> : null}
                            {w.banks.join(', ')}
                        </li>
                    ))}
                </ul>
                <p className="text-sm text-gray-600">
                    Confirma os valores destas colunas — ou remove-as do mapa — antes de enviar.
                </p>
                <div className="flex flex-wrap justify-end gap-2 mt-5">
                    <button
                        type="button"
                        onClick={onCancel}
                        autoFocus
                        className="px-5 py-2 rounded-lg border border-gray-300 text-gray-600 font-bold hover:bg-gray-50"
                    >
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={onConfirm}
                        className="px-6 py-2 rounded-lg bg-accent text-white font-bold hover:bg-accent/90"
                    >
                        Enviar mesmo assim
                    </button>
                </div>
            </div>
        </div>
    );
}
