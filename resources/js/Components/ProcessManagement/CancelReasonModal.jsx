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
    if (!open) return null;

    const label = status === 'Descontinuado' ? 'descontinuar' : 'cancelar';
    const canConfirm = (value || '').trim().length >= 5 && !saving;

    return (
        <div
            className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4"
            onClick={() => !saving && onClose()}
        >
            <div
                className="bg-white rounded-xl p-6 sm:p-8 max-w-2xl w-full shadow-xl"
                onClick={(e) => e.stopPropagation()}
            >
                <h3 className="text-lg font-bold text-gray-900 mb-2">Motivo para {label} o processo</h3>
                <p className="text-sm text-gray-600 mb-4">
                    Indica o motivo desta decisão. <strong>O texto será enviado por email ao cliente</strong> na
                    frase "Esta ação deveu-se a …", por isso escreve-o em linguagem clara e sem detalhes internos.
                </p>
                <MessageTextarea
                    variant="outlined"
                    rows={CANCEL_REASON_ROWS}
                    minHeightClass={CANCEL_REASON_MIN_HEIGHT_CLASS}
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    placeholder="Ex.: pedido de desistência do cliente"
                    autoFocus
                />
                <p className="text-xs text-gray-500 mt-1">
                    {(value || '').trim().length} caracteres (mínimo 5)
                </p>
                {onResendClientEmailChange && (
                    <label className="flex items-start gap-2 mt-3 text-sm text-gray-700">
                        <input
                            type="checkbox"
                            className="mt-0.5 rounded border-gray-300"
                            checked={!!resendClientEmail}
                            onChange={(e) => onResendClientEmailChange(e.target.checked)}
                            disabled={saving}
                        />
                        <span>
                            Enviar de novo o email ao cliente
                            <span className="block text-xs text-gray-500">
                                Só conta se o cliente já recebeu o email desta etapa; sem isto, não é repetido.
                            </span>
                        </span>
                    </label>
                )}
                <div className="flex justify-end gap-2 mt-4">
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={saving}
                        className="px-4 py-2 rounded-md border border-gray-300 text-gray-700 text-sm font-semibold hover:bg-gray-50"
                    >
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={onConfirm}
                        disabled={!canConfirm}
                        className="px-4 py-2 rounded-md bg-red-600 text-white text-sm font-semibold hover:bg-red-700 disabled:opacity-50"
                    >
                        {saving ? 'A guardar…' : `Confirmar e notificar cliente`}
                    </button>
                </div>
            </div>
        </div>
    );
}
