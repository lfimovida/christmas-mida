import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription } from "@/Components/ui/dialog";
import { FaCheck, FaFile, FaSpinner } from "react-icons/fa";
import { AlertTriangle, XCircle } from "lucide-react";

function formatSize(bytes) {
    if (!bytes) return "0 B";
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function FileStatusIcon({ status }) {
    switch (status) {
        case 'compressing':
            return <FaSpinner className="w-3.5 h-3.5 text-blue-500 animate-spin flex-shrink-0" />;
        case 'compressed':
            return <FaCheck className="w-3.5 h-3.5 text-green-600 flex-shrink-0" />;
        case 'passthrough':
            return <FaFile className="w-3.5 h-3.5 text-blue-500 flex-shrink-0" />;
        case 'too_large':
            return <XCircle className="w-3.5 h-3.5 text-red-500 flex-shrink-0" />;
        case 'excluded':
        case 'skipped':
            return <AlertTriangle className="w-3.5 h-3.5 text-amber-500 flex-shrink-0" />;
        case 'error':
            return <AlertTriangle className="w-3.5 h-3.5 text-orange-500 flex-shrink-0" />;
        default:
            return <div className="w-3.5 h-3.5 rounded-full border-2 border-gray-300 flex-shrink-0" />;
    }
}

function stageLabel(state) {
    if (!state) return '';
    const img = state.hasImages;
    switch (state.stage) {
        case 'extracting':
            return 'A extrair ZIP...';
        case 'compressing':
            if (img && state.currentFile && state.totalImages) {
                return `A comprimir imagens... (${state.currentFile}/${state.totalImages})`;
            }
            return img ? 'A comprimir imagens...' : 'A processar ficheiros...';
        case 'repacking':
            return img ? 'A reembalar ZIP...' : 'A preparar ZIP...';
        case 'done':
            return 'Concluído!';
        case 'too_large':
            return 'Não foi possível enviar o ZIP';
        case 'error':
            return 'Erro ao processar ZIP';
        default:
            return '';
    }
}

function stageTitle(state) {
    if (!state) return 'A processar ZIP...';
    const img = state.hasImages;
    switch (state.stage) {
        case 'done':
            return img ? 'ZIP otimizado' : 'ZIP processado';
        case 'too_large':
            return 'ZIP demasiado grande';
        case 'error':
            return 'Erro';
        default:
            return img ? 'A otimizar ZIP...' : 'A processar ZIP...';
    }
}

export default function ZipProcessingModal({ isOpen, onClose, processingState }) {
    const state = processingState;
    const progress = state?.overallProgress ?? 0;
    const files = state?.files ?? [];
    const isDone = state?.stage === 'done';
    const isTooLarge = state?.stage === 'too_large';
    const isError = state?.stage === 'error';
    const isFinished = isDone || isTooLarge || isError;
    const showSummary = (isDone || isTooLarge) && state.originalZipSize && state.optimizedZipSize;
    const reduction = showSummary
        ? Math.round((1 - state.optimizedZipSize / state.originalZipSize) * 100)
        : 0;

    return (
        <Dialog open={isOpen} onOpenChange={(open) => { if (!open && isFinished) onClose(); }}>
            <DialogContent className="sm:max-w-md" onInteractOutside={(e) => e.preventDefault()}>
                <DialogHeader>
                    <DialogTitle>{stageTitle(state)}</DialogTitle>
                    <DialogDescription>{stageLabel(state)}</DialogDescription>
                </DialogHeader>

                {/* Progress bar */}
                <div className="w-full bg-gray-200 rounded-full h-2.5 overflow-hidden">
                    <div
                        className={`h-2.5 rounded-full transition-all duration-300 ${isTooLarge || isError ? 'bg-red-500' : 'bg-primary'}`}
                        style={{ width: `${progress}%` }}
                    />
                </div>

                {/* Too large error message */}
                {isTooLarge && (
                    <div className="flex items-start gap-3 p-3 bg-red-50 border border-red-200 rounded-lg">
                        <XCircle className="w-5 h-5 text-red-500 flex-shrink-0 mt-0.5" />
                        <div className="text-sm text-red-700 space-y-1">
                            {files.length > 0 && (
                                <p>O ZIP resultante ({state.sizeMB} MB) excede o limite de {state.limitMB} MB por ficheiro.</p>
                            )}
                            {state.reason && <p>{state.reason}</p>}
                        </div>
                    </div>
                )}

                {/* File list */}
                {files.length > 0 && (
                    <div className="max-h-48 overflow-y-auto space-y-1.5 text-sm">
                        {files.map((f, i) => (
                            <div key={i} className="flex items-center gap-2">
                                <FileStatusIcon status={f.status} />
                                <span className="truncate flex-1 text-gray-700" title={f.name}>
                                    {f.name.split('/').pop()}
                                </span>
                                {f.status === 'compressed' && f.originalSize > 0 && (
                                    <span className="text-xs text-green-600 whitespace-nowrap">
                                        {formatSize(f.originalSize)} &rarr; {formatSize(f.compressedSize)}
                                    </span>
                                )}
                                {f.status === 'passthrough' && (
                                    <span className="text-xs text-blue-500 whitespace-nowrap">(PDF)</span>
                                )}
                                {f.status === 'too_large' && f.compressedSize > 0 && (
                                    <span className="text-xs text-red-500 whitespace-nowrap">
                                        {formatSize(f.compressedSize)}
                                    </span>
                                )}
                                {f.status === 'error' && (
                                    <span className="text-xs text-orange-500">
                                        {f.compressedSize > 0 && <>{formatSize(f.compressedSize)} — </>}{f.error}
                                    </span>
                                )}
                                {f.status === 'excluded' && (
                                    <span className="text-xs text-amber-500 whitespace-nowrap">Excluído (tipo não suportado)</span>
                                )}
                            </div>
                        ))}
                    </div>
                )}

                {/* Size summary — only show when there was actual reduction */}
                {showSummary && reduction > 0 && (
                    <p className="text-sm text-gray-600 text-center">
                        Original: <strong>{formatSize(state.originalZipSize)}</strong> &rarr; {state.hasImages ? 'Otimizado' : 'Processado'}: <strong>{formatSize(state.optimizedZipSize)}</strong>
                        {' '}<span className={`font-medium ${isTooLarge ? 'text-orange-500' : 'text-green-600'}`}>(-{reduction}%)</span>
                    </p>
                )}

                {/* Buttons */}
                <div className="flex justify-end gap-2 mt-2">
                    {!isFinished && (
                        <button
                            onClick={onClose}
                            className="px-4 py-2 text-sm rounded-lg border border-gray-300 text-gray-700 hover:bg-gray-50 transition-colors"
                        >
                            Cancelar
                        </button>
                    )}
                    {isFinished && (
                        <button
                            onClick={onClose}
                            className="px-4 py-2 text-sm rounded-lg bg-primary text-white hover:bg-primary/90 transition-colors"
                        >
                            Fechar
                        </button>
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}
