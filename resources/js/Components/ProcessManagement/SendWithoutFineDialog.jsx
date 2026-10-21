// LF-100233 — confirmação do «Enviar» do relatório ao cliente quando o PDF do
// mapa leva colunas cuja FINE de origem já não é válida (apagada, ou passada
// para outro banco — LF-100411). O aviso é só para a
// GC: o PDF (que segue anexado ao email do cliente) não leva texto nenhum
// sobre isto — decisão do André (opção 2 do #427).
//
// `warnings` vem de simSendFineWarnings: [{ label, banks }], um por cenário.
//
// LF-100369 B4: o Modal partilhado (Tab preso, Esc = «Cancelar», foco
// devolvido), por cima do modal do relatório (z-[60]); o foco abre no
// «Cancelar», como antes.
import { useRef } from 'react';
import Modal from '@/Components/Modal';
import { Button } from '@/Components/ui/button';

export default function SendWithoutFineDialog({ warnings = [], onCancel, onConfirm }) {
    const cancelRef = useRef(null);
    const open = !!(warnings && warnings.length);

    return (
        <Modal
            show={open}
            onClose={onCancel}
            maxWidth="lg"
            zIndex="z-[60]"
            labelledBy="send-without-fine-title"
            initialFocus={cancelRef}
        >
            <div className="p-6 sm:p-8">
                <h2 id="send-without-fine-title" className="text-xl font-bold text-neutral-900 mb-2">
                    Há colunas sem FINE válida
                </h2>
                <p className="text-sm text-neutral-700 mb-3">
                    A FINE de onde vieram os valores destas colunas já não é válida: foi apagada, ou passou
                    para outro banco. O mapa de simulações vai seguir para o cliente com estes valores tal
                    como estão:
                </p>
                <ul className="text-sm text-neutral-900 mb-3 list-disc pl-5 space-y-1">
                    {(warnings || []).map((w, i) => (
                        <li key={i}>
                            {w.label ? <><strong>{w.label}:</strong> </> : null}
                            {w.banks.join(', ')}
                        </li>
                    ))}
                </ul>
                <p className="text-sm text-neutral-700">
                    Confirma os valores destas colunas — ou remove-as do mapa — antes de enviar.
                </p>
                <div className="flex flex-wrap justify-end gap-2 mt-5">
                    <Button ref={cancelRef} variant="secondary" type="button" onClick={onCancel}>
                        Cancelar
                    </Button>
                    <Button variant="primary" type="button" onClick={onConfirm}>
                        Enviar mesmo assim
                    </Button>
                </div>
            </div>
        </Modal>
    );
}
