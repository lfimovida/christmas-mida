import { useId, useRef } from 'react';
import Modal from '@/Components/Modal';
import { Button } from '@/Components/ui/button';
import MessageTextarea from '@/Components/ProcessManagement/MessageTextarea';

/**
 * Modal que pede o motivo (obrigatório) quando um processo de crédito é movido
 * para "Cancelado" ou "Descontinuado". O motivo segue no email enviado ao
 * cliente ("Esta ação deveu-se a ..."), pelo que deve ser escrito em linguagem
 * clara e sem informação interna.
 *
 * LF-100178 — a caixa usa o MessageTextarea (LF-100174) mas em tamanho modesto:
 * o motivo é uma frase, não um email, por isso 4 linhas e não as 8 por omissão;
 * fica redimensionável e o modal um pouco mais largo (max-w-2xl) para se ler
 * a frase inteira sem quebras.
 *
 * LF-100369 B4: é o Modal partilhado (diálogo com nome, Tab preso, Esc, foco
 * devolvido a quem o abriu). Enquanto grava não fecha — nem pelo fundo, nem
 * pelo Esc — como antes.
 */
export const CANCEL_REASON_ROWS = 4;
// ≈ 4 linhas de text-sm com leading-relaxed mais o padding — chão para puxar,
// não o tamanho.
export const CANCEL_REASON_MIN_HEIGHT_CLASS = 'min-h-[6.5rem]';

export default function CancelReasonModal({
    open,
    status = 'Cancelado',
    value,
    onChange,
    onConfirm,
    onClose,
    saving = false,
    // LF-100483: opcional — com `onResendClientEmailChange` aparece a caixa
    // «Enviar de novo o email ao cliente» (desligada por omissão). Sem ela, o
    // email desta etapa só sai se ainda não tiver saído para o cliente.
    resendClientEmail = false,
    onResendClientEmailChange = null,
}) {
    const titleId = useId();
    const textareaRef = useRef(null);

    const label = status === 'Descontinuado' ? 'descontinuar' : 'cancelar';
    const canConfirm = (value || '').trim().length >= 5 && !saving;

    return (
        <Modal
            show={!!open}
            onClose={onClose}
            closeable={!saving}
            maxWidth="2xl"
            labelledBy={titleId}
            initialFocus={textareaRef}
        >
            <div className="p-6 sm:p-8">
                <h2 id={titleId} className="text-lg font-bold text-neutral-900 mb-2">Motivo para {label} o processo</h2>
                <p className="text-sm text-neutral-700 mb-4">
                    Indica o motivo desta decisão. <strong>O texto será enviado por email ao cliente</strong> na
                    frase "Esta ação deveu-se a …", por isso escreve-o em linguagem clara e sem detalhes internos.
                </p>
                <MessageTextarea
                    ref={textareaRef}
                    variant="outlined"
                    rows={CANCEL_REASON_ROWS}
                    minHeightClass={CANCEL_REASON_MIN_HEIGHT_CLASS}
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    placeholder="Ex.: pedido de desistência do cliente"
                />
                <p className="text-xs text-neutral-600 mt-1">
                    {(value || '').trim().length} caracteres (mínimo 5)
                </p>
                {onResendClientEmailChange && (
                    <label className="flex items-start gap-2 mt-3 text-sm text-neutral-800">
                        <input
                            type="checkbox"
                            className="mt-0.5 rounded-lg border-neutral-200"
                            checked={!!resendClientEmail}
                            onChange={(e) => onResendClientEmailChange(e.target.checked)}
                            disabled={saving}
                        />
                        <span>
                            Enviar de novo o email ao cliente
                            <span className="block text-xs text-neutral-600">
                                Só conta se o cliente já recebeu o email desta etapa; sem isto, não é repetido.
                            </span>
                        </span>
                    </label>
                )}
                <div className="flex flex-wrap justify-end gap-2 mt-4">
                    <Button variant="secondary" type="button" onClick={onClose} disabled={saving}>
                        Cancelar
                    </Button>
                    <Button type="button" variant="danger" onClick={onConfirm} disabled={!canConfirm}>
                        {saving ? 'A guardar…' : `Confirmar e notificar cliente`}
                    </Button>
                </div>
            </div>
        </Modal>
    );
}
