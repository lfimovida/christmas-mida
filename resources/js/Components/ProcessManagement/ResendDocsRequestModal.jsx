import { useEffect, useState } from 'react';
import Modal from '@/Components/Modal';
import { Button } from '@/Components/ui/button';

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
 *
 * LF-100369 B4: é o Modal partilhado (diálogo com nome, Tab preso, Esc, foco
 * devolvido). Enquanto reenvia não fecha, como antes.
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

    return (
        <Modal
            show={!!open}
            onClose={onClose}
            closeable={!sending}
            maxWidth="lg"
            labelledBy="resend-docs-title"
        >
            <div className="p-6 sm:p-8">
                <h2 id="resend-docs-title" className="text-xl font-bold text-neutral-900 mb-2">Reenviar pedido de documentos</h2>
                {slotsMismatchType ? (
                    <p className="text-sm text-neutral-700 mb-4">
                        Este processo está em <strong>{stage}</strong>. O cliente recebe de novo o pedido, com a lista
                        do tipo atual e a mesma ligação.
                    </p>
                ) : (
                    <p className="text-sm text-neutral-700 mb-4">
                        Este processo está em <strong>{stage}</strong>, para lá de «Documentos requisitados».
                        O cliente recebe de novo o pedido com a mesma ligação. O que queres fazer à etapa?
                    </p>
                )}
                {slotsMismatchType && (
                    <p className="text-sm text-amber-800 bg-amber-50 rounded-lg px-3 py-2 mb-4">
                        O tipo mudou de «{slotsMismatchType}» sem o pedido ser reenviado. Os documentos que também
                        constam da lista atual passam para ela; os exclusivos de «{slotsMismatchType}» ficam em
                        «Outros documentos». A submissão e a aprovação são anuladas e o cliente recebe a lista atual.
                    </p>
                )}
                {onlyReturn && !slotsMismatchType && (
                    <p className="text-sm text-amber-800 bg-amber-50 rounded-lg px-3 py-2 mb-4">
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
                        <span className="text-sm text-neutral-900">
                            <strong>{RESEND_ONLY_LABEL}</strong>
                            <span className="block text-neutral-700">A etapa do processo não muda.</span>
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
                        <span className="text-sm text-neutral-900">
                            <strong>{RESEND_AND_RETURN_LABEL}</strong>
                            <span className="block text-neutral-700">
                                O processo volta a «Documentos requisitados» e a janela de 30 dias do cliente
                                para entregar a documentação recomeça hoje.
                            </span>
                        </span>
                    </label>
                </div>
                <div className="flex flex-wrap justify-end gap-2 mt-6">
                    <Button variant="secondary" type="button" onClick={onClose} disabled={sending}>
                        Cancelar
                    </Button>
                    <Button variant="primary" type="button" onClick={() => onConfirm(returnToStage)} disabled={sending}>
                        {sending ? 'A reenviar…' : 'Reenviar'}
                    </Button>
                </div>
            </div>
        </Modal>
    );
}
