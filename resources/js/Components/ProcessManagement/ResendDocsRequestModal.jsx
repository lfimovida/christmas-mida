import { useEffect, useState } from 'react';

/**
 * LF-100450: pergunta que só aparece quando o processo já passou de
 * «Documentos requisitados». Reenviar o pedido NÃO muda a etapa (opção por
 * omissão); devolver o processo é uma decisão explícita, com a consequência
 * dita: a janela de 30 dias do cliente recomeça.
 *
 * `onConfirm(returnToDocsRequested)` recebe true só se a gestora escolheu
 * devolver.
 *
 * LF-100475: `slotsMismatchType` (o tipo antigo) abre a reparação de um tipo
 * mudado sem reenvio — só «devolver», e diz o que acontece aos documentos.
 */
export const RESEND_ONLY_LABEL = 'Reenviar apenas';
export const RESEND_AND_RETURN_LABEL = 'Reenviar e devolver o processo a Documentos requisitados';

export default function ResendDocsRequestModal({ open, stage, onlyReturn: onlyReturnProp = false, slotsMismatchType = null, sending = false, onConfirm, onClose }) {
    const onlyReturn = onlyReturnProp || !!slotsMismatchType;
    const [returnToStage, setReturnToStage] = useState(onlyReturn);

    // Cada abertura recomeça na opção segura: nunca herda a escolha anterior.
    // LF-1460: para lá da fase documental a página do cliente tem a análise
    // fechada — «Reenviar apenas» mandava um link fechado (o servidor recusa).
    useEffect(() => { if (open) setReturnToStage(onlyReturn); }, [open, onlyReturn]);

    if (!open) return null;

    return (
        <div
            className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4"
            onClick={() => !sending && onClose()}
        >
            <div
                className="bg-white rounded-xl p-6 sm:p-8 max-w-lg w-full shadow-xl"
                onClick={(e) => e.stopPropagation()}
                role="dialog"
                aria-labelledby="resend-docs-title"
            >
                <h3 id="resend-docs-title" className="text-lg font-bold text-gray-900 mb-2">Reenviar pedido de documentos</h3>
                {slotsMismatchType ? (
                    <p className="text-sm text-gray-600 mb-4">
                        Este processo está em <strong>{stage}</strong>. O cliente recebe de novo o pedido, com a lista
                        do tipo atual e a mesma ligação.
                    </p>
                ) : (
                    <p className="text-sm text-gray-600 mb-4">
                        Este processo está em <strong>{stage}</strong>, para lá de «Documentos requisitados».
                        O cliente recebe de novo o pedido com a mesma ligação. O que queres fazer à etapa?
                    </p>
                )}
                {slotsMismatchType && (
                    <p className="text-sm text-amber-800 bg-amber-50 rounded-md px-3 py-2 mb-4">
                        O tipo mudou de «{slotsMismatchType}» sem o pedido ser reenviado. Os documentos que também
                        constam da lista atual passam para ela; os exclusivos de «{slotsMismatchType}» ficam em
                        «Outros documentos». A submissão e a aprovação são anuladas e o cliente recebe a lista atual.
                    </p>
                )}
                {onlyReturn && !slotsMismatchType && (
                    <p className="text-sm text-amber-800 bg-amber-50 rounded-md px-3 py-2 mb-4">
                        A fase de documentos deste processo já terminou: a página do cliente tem a secção da análise fechada.
                        Para lhe pedir documentos, o processo tem de voltar a «Documentos requisitados».
                    </p>
                )}
                <div className="flex flex-col gap-3">
                    {!onlyReturn && (
                    <label className="flex items-start gap-3 cursor-pointer">
                        <input
                            type="radio"
                            name="resend-docs-choice"
                            checked={!returnToStage}
                            onChange={() => setReturnToStage(false)}
                            className="mt-1"
                        />
                        <span className="text-sm text-gray-800">
                            <strong>{RESEND_ONLY_LABEL}</strong>
                            <span className="block text-gray-600">A etapa do processo não muda.</span>
                        </span>
                    </label>
                    )}
                    <label className="flex items-start gap-3 cursor-pointer">
                        <input
                            type="radio"
                            name="resend-docs-choice"
                            checked={returnToStage}
                            onChange={() => setReturnToStage(true)}
                            className="mt-1"
                        />
                        <span className="text-sm text-gray-800">
                            <strong>{RESEND_AND_RETURN_LABEL}</strong>
                            <span className="block text-gray-600">
                                O processo volta a «Documentos requisitados» e a janela de 30 dias do cliente
                                para entregar a documentação recomeça hoje.
                            </span>
                        </span>
                    </label>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={sending}
                        className="px-4 py-2 rounded-md border border-gray-300 text-gray-700 text-sm font-semibold hover:bg-gray-50"
                    >
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={() => onConfirm(returnToStage)}
                        disabled={sending}
                        className="px-4 py-2 rounded-md bg-accent text-white text-sm font-semibold hover:bg-accent-hover disabled:opacity-50"
                    >
                        {sending ? 'A reenviar…' : 'Reenviar'}
                    </button>
                </div>
            </div>
        </div>
    );
}
