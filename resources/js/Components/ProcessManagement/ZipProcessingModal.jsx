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
        case 'uploading':
            return <FaSpinner className="w-3.5 h-3.5 text-blue-500 animate-spin flex-shrink-0" />;
        case 'compressed':
        case 'uploaded':
            return <FaCheck className="w-3.5 h-3.5 text-green-600 flex-shrink-0" />;
        case 'passthrough':
            return <FaFile className="w-3.5 h-3.5 text-blue-500 flex-shrink-0" />;
        case 'too_large':
            return <XCircle className="w-3.5 h-3.5 text-red-500 flex-shrink-0" />;
        case 'excluded':
        case 'skipped':
            return <AlertTriangle className="w-3.5 h-3.5 text-amber-500 flex-shrink-0" />;
        case 'error':
        case 'upload_failed':
            return <AlertTriangle className="w-3.5 h-3.5 text-orange-500 flex-shrink-0" />;
        default:
            return <div className="w-3.5 h-3.5 rounded-full border-2 border-neutral-200 flex-shrink-0" />;
    }
}

function stageLabel(state) {
    if (!state) return '';
    const img = state.hasImages;
    const isZip = state.uploadType === 'zip';
    switch (state.stage) {
        case 'extracting':
            return isZip ? 'A extrair ZIP...' : 'A preparar ficheiros...';
        case 'compressing':
            if (img && state.currentFile && state.totalImages) {
                return `A comprimir imagens... (${state.currentFile}/${state.totalImages})`;
            }
            return img ? 'A comprimir imagens...' : 'A processar ficheiros...';
        case 'uploading':
            if (state.currentUpload && state.totalUploads) {
                return `Ficheiro ${state.currentUpload} de ${state.totalUploads}`;
            }
            return 'A preparar envio...';
        case 'done':
            return 'Concluído!';
        case 'too_large':
            return isZip ? 'Não foi possível enviar o ZIP' : 'Não foi possível enviar os ficheiros';
        case 'upload_error':
            return 'Erro ao enviar ficheiros';
        case 'error':
            return isZip ? 'Erro ao processar ZIP' : 'Erro ao processar ficheiros';
        default:
            return '';
    }
}

function stageTitle(state) {
    if (!state) return 'A processar ficheiros...';
    const img = state.hasImages;
    const isZip = state.uploadType === 'zip';
    switch (state.stage) {
        case 'uploading':
            return 'A enviar ficheiros';
        case 'done':
            if (isZip) return img ? 'ZIP otimizado e enviado' : 'ZIP processado e enviado';
            return img ? 'Ficheiros otimizados e enviados' : 'Ficheiros enviados';
        case 'too_large':
            return isZip ? 'ZIP demasiado grande' : 'Ficheiros demasiado grandes';
        case 'upload_error':
            return 'Erro no envio';
        case 'error':
            return 'Erro';
        default:
            if (isZip) return img ? 'A otimizar ZIP...' : 'A processar ZIP...';
            return img ? 'A otimizar ficheiros...' : 'A processar ficheiros...';
    }
}

export default function ZipProcessingModal({ isOpen, onClose, processingState }) {
    const state = processingState;
    const progress = state?.overallProgress ?? 0;
    const files = state?.files ?? [];
    const isDone = state?.stage === 'done';
    const isTooLarge = state?.stage === 'too_large';
    const isError = state?.stage === 'error';
    const isUploadError = state?.stage === 'upload_error';
    const isFinished = isDone || isTooLarge || isError || isUploadError;
    const hasError = isTooLarge || isError || isUploadError;
    // Calculate total savings from individual file compressions
    const totalOriginal = files.reduce((sum, f) => sum + (f.originalSize || 0), 0);
    const totalCompressed = files.reduce((sum, f) => {
        if (f.status === 'compressed' || f.status === 'uploaded') return sum + (f.compressedSize || f.originalSize || 0);
        if (f.status === 'excluded') return sum;
        return sum + (f.originalSize || 0);
    }, 0);
    const showSummary = isDone && totalOriginal > 0 && totalCompressed < totalOriginal;
    const reduction = showSummary ? Math.round((1 - totalCompressed / totalOriginal) * 100) : 0;

    return (
        <Dialog open={isOpen} onOpenChange={(open) => { if (!open && isFinished) onClose(); }}>
            <DialogContent className="sm:max-w-md" onInteractOutside={(e) => e.preventDefault()}>
                <DialogHeader>
                    <DialogTitle>{stageTitle(state)}</DialogTitle>
                    <DialogDescription>{stageLabel(state)}</DialogDescription>
                </DialogHeader>

                {/* Progress bar */}
                <div className="w-full bg-neutral-100 rounded-full h-2.5 overflow-hidden">
                    <div
                        className={`h-2.5 rounded-full transition-all duration-300 ${hasError ? 'bg-red-500' : 'bg-primary'}`}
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

                {/* Upload error message */}
                {isUploadError && (
                    <div className="flex items-start gap-3 p-3 bg-red-50 border border-red-200 rounded-lg">
                        <XCircle className="w-5 h-5 text-red-500 flex-shrink-0 mt-0.5" />
                        <div className="text-sm text-red-700 space-y-1">
                            <p>{state.uploadError}</p>
                            {state.failedFiles?.length > 0 && (
                                <ul className="list-disc list-inside mt-1">
                                    {state.failedFiles.map((f, i) => (
                                        <li key={i}><strong>{f.name}</strong> — {f.reason}</li>
                                    ))}
                                </ul>
                            )}
                            {state.failedFiles?.length > 0 && (
                                <p className="mt-1 text-red-600 font-medium">Nenhum ficheiro foi importado.</p>
                            )}
                        </div>
                    </div>
                )}

                {/* File list */}
                {files.length > 0 && (
                    <div className="max-h-48 overflow-y-auto space-y-1.5 text-sm">
                        {files.map((f, i) => (
                            <div key={i} className="flex items-center gap-2">
                                <FileStatusIcon status={f.status} />
                                <span className="truncate flex-1 text-neutral-800" title={f.name}>
                                    {f.name.split('/').pop()}
                                </span>
                                {f.status === 'compressed' && f.originalSize > 0 && (
                                    <span className="text-xs text-green-600 whitespace-nowrap">
                                        {formatSize(f.originalSize)} &rarr; {formatSize(f.compressedSize)}
                                    </span>
                                )}
                                {f.status === 'uploaded' && f.originalSize > 0 && f.compressedSize > 0 && f.compressedSize < f.originalSize && (
                                    <span className="text-xs text-green-600 whitespace-nowrap">
                                        {formatSize(f.originalSize)} &rarr; {formatSize(f.compressedSize)}
                                    </span>
                                )}
                                {f.status === 'uploaded' && (!f.compressedSize || f.compressedSize >= f.originalSize) && f.originalSize > 0 && (
                                    <span className="text-xs text-green-600 whitespace-nowrap">
                                        {formatSize(f.originalSize)}
                                    </span>
                                )}
                                {f.status === 'uploading' && f.compressedSize > 0 && (
                                    <span className="text-xs text-blue-500 whitespace-nowrap">
                                        {formatSize(f.compressedSize)}
                                    </span>
                                )}
                                {f.status === 'passthrough' && f.compressedSize > 0 && (
                                    <span className="text-xs text-blue-500 whitespace-nowrap">
                                        {formatSize(f.compressedSize)}
                                    </span>
                                )}
                                {f.status === 'too_large' && f.compressedSize > 0 && (
                                    <span className="text-xs text-red-500 whitespace-nowrap">
                                        {formatSize(f.compressedSize)}
                                    </span>
                                )}
                                {(f.status === 'error' || f.status === 'upload_failed') && (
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
                    <p className="text-sm text-neutral-700 text-center">
                        Original: <strong>{formatSize(totalOriginal)}</strong> &rarr; Otimizado: <strong>{formatSize(totalCompressed)}</strong>
                        {' '}<span className="font-medium text-green-600">(-{reduction}%)</span>
                    </p>
                )}

                {/* Buttons */}
                <div className="flex justify-end gap-2 mt-2">
                    {!isFinished && (
                        <button
                            onClick={onClose}
                            className="px-4 py-2 text-sm rounded-lg border border-neutral-200 text-neutral-800 hover:bg-neutral-50 transition-colors"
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
