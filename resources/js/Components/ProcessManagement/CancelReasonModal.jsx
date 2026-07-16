/**
 * Modal que pede o motivo (obrigatório) quando um processo de crédito é movido
 * para "Cancelado" ou "Descontinuado". O motivo segue no email enviado ao
 * cliente ("Esta ação deveu-se a ..."), pelo que deve ser escrito em linguagem
 * clara e sem informação interna.
 */
export default function CancelReasonModal({
    open,
    status = 'Cancelado',
    value,
    onChange,
    onConfirm,
    onClose,
    saving = false,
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
                className="bg-white rounded-xl p-6 sm:p-8 max-w-lg w-full shadow-xl"
                onClick={(e) => e.stopPropagation()}
            >
                <h3 className="text-lg font-bold text-gray-900 mb-2">Motivo para {label} o processo</h3>
                <p className="text-sm text-gray-600 mb-4">
                    Indica o motivo desta decisão. <strong>O texto será enviado por email ao cliente</strong> na
                    frase "Esta ação deveu-se a …", por isso escreve-o em linguagem clara e sem detalhes internos.
                </p>
                <textarea
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    rows={4}
                    placeholder="Ex.: pedido de desistência do cliente"
                    className="w-full border border-gray-300 rounded-md p-3 text-sm focus:border-primary focus:ring-primary"
                    autoFocus
                />
                <p className="text-xs text-gray-500 mt-1">
                    {(value || '').trim().length} caracteres (mínimo 5)
                </p>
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
