import { useState, useCallback } from 'react';
import { useDropzone } from 'react-dropzone';
import { router } from '@inertiajs/react';
import { maybeCompressImage } from '@/lib/compressImage';
import { Button } from '@/Components/ui/button';
import { MdOutlineFileUpload, MdCheckCircle, MdError, MdDelete, MdVisibility, MdDownload, MdClose, MdEdit } from 'react-icons/md';
import { handleToast } from '@/Components/toast';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { apiUrl } from '@/utils/apiUrl';

export default function ReceiptUploader({
    commissionId,
    hasReceipt = false,
    receiptFileName = null,
    onUploadSuccess,
    onDeleteSuccess,
    canDelete = true,
    isPaid = false,
}) {
    const [isUploading, setIsUploading] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);
    const [previewFile, setPreviewFile] = useState(null);
    const [showPreviewDialog, setShowPreviewDialog] = useState(false);
    const [isEditing, setIsEditing] = useState(false);

    const uploadFile = useCallback(async (file) => {
        setIsUploading(true);

        try {
            const formData = new FormData();
            formData.append('file', file);

            const response = await fetch(apiUrl(`/api/commissions/${commissionId}/receipt`), {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: formData,
            });

            const result = await response.json();

            if (result.success) {
                handleToast({
                    message: hasReceipt ? 'Recibo substituído com sucesso!' : 'Recibo carregado com sucesso!',
                    type: 'success',
                });
                setIsEditing(false);
                if (onUploadSuccess) {
                    onUploadSuccess(result.receipt);
                } else {
                    // Only reload if no callback provided (for backward compatibility)
                    router.reload({ 
                        only: ['monthlySummaries', 'commissions'],
                        preserveScroll: true 
                    });
                }
            } else {
                throw new Error('O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.');
            }
        } catch (error) {
            handleToast({
                message: error.message || 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
                type: 'error',
            });
        } finally {
            setIsUploading(false);
            setPreviewFile(null);
        }
    }, [commissionId, onUploadSuccess]);

    const deleteReceipt = useCallback(async () => {
        if (!confirm('Tem a certeza que deseja eliminar este recibo?')) {
            return;
        }

        setIsDeleting(true);

        try {
            const response = await fetch(apiUrl(`/api/commissions/${commissionId}/receipt`), {
                method: 'DELETE',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'),
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            const result = await response.json();

            if (result.success) {
                handleToast({
                    message: 'Recibo eliminado com sucesso!',
                    type: 'success',
                });
                if (onDeleteSuccess) {
                    onDeleteSuccess();
                } else {
                    // Only reload if no callback provided (for backward compatibility)
                    router.reload({ 
                        only: ['monthlySummaries', 'commissions'],
                        preserveScroll: true 
                    });
                }
            } else {
                throw new Error(result.message || 'Erro ao eliminar recibo');
            }
        } catch (error) {
            handleToast({
                message: error.message || 'Erro ao eliminar recibo',
                type: 'error',
            });
        } finally {
            setIsDeleting(false);
        }
    }, [commissionId, onDeleteSuccess]);

    const viewReceipt = () => {
        window.open(apiUrl(`/api/commissions/${commissionId}/receipt/view`), '_blank');
    };

    const downloadReceipt = () => {
        window.open(apiUrl(`/api/commissions/${commissionId}/receipt/download`), '_blank');
    };

    const onDrop = useCallback(async (acceptedFiles) => {
        const file = acceptedFiles[0];
        if (file) {
            // Validate file type
            const validTypes = ['application/pdf', 'image/jpeg', 'image/jpg', 'image/png'];
            if (!validTypes.includes(file.type)) {
                handleToast({
                    message: 'Tipo de ficheiro inválido. Use PDF, JPG ou PNG.',
                    type: 'error',
                });
                return;
            }

            // Validate file size (16MB max) for non-image files only.
            // Images are compressed before upload so any size is acceptable here.
            if (!file.type.startsWith('image/') && file.size > 16 * 1024 * 1024) {
                handleToast({
                    message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
                    type: 'error',
                });
                return;
            }

            try {
                const compressed = await maybeCompressImage(file);
                setPreviewFile(compressed);
            } catch (err) {
                if (err?.imageTooLarge) {
                    handleToast({
                        message: 'Imagem demasiado grande',
                        type: 'error',
                        description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
                    });
                }
            }
        }
    }, []);

    const { getRootProps, getInputProps, isDragActive } = useDropzone({
        onDrop,
        accept: {
            'application/pdf': ['.pdf'],
            'image/jpeg': ['.jpg', '.jpeg'],
            'image/png': ['.png'],
        },
        multiple: false,
    });

    const handleConfirmUpload = () => {
        if (previewFile) {
            uploadFile(previewFile);
        }
    };

    const canEdit = hasReceipt && !isPaid;

    // If receipt exists and not in edit mode, show status with edit button (if allowed)
    if (hasReceipt && receiptFileName && !isEditing) {
        return (
            <div className="flex items-center gap-2">
                <div className="flex items-center gap-2 px-3 py-1.5 bg-green-100 rounded-lg">
                    <MdCheckCircle className="text-green-600" size={18} />
                    <span className="text-sm font-medium text-green-700">Recibo carregado</span>
                    <span className="text-xs text-green-600 truncate max-w-[150px]">{receiptFileName}</span>
                </div>
                {canEdit && (
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => setIsEditing(true)}
                        className="h-8"
                    >
                        <MdEdit size={16} className="mr-1" />
                        Editar
                    </Button>
                )}
            </div>
        );
    }

    // Upload area
    return (
        <>
            {previewFile ? (
                <div className="flex items-center gap-2 p-3 bg-blue-50 rounded-lg border border-blue-200">
                    <MdCheckCircle className="text-blue-600" size={20} />
                    <div className="flex-1">
                        <p className="text-sm font-medium text-blue-900">{previewFile.name}</p>
                        <p className="text-xs text-blue-600">
                            {(previewFile.size / 1024).toFixed(2)} KB
                        </p>
                    </div>
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={handleConfirmUpload}
                        disabled={isUploading}
                        className="h-8 bg-blue-600 text-white hover:bg-blue-700"
                    >
                        {isUploading ? 'A carregar...' : hasReceipt ? 'Substituir' : 'Confirmar'}
                    </Button>
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => {
                            setPreviewFile(null);
                            if (isEditing) {
                                setIsEditing(false);
                            }
                        }}
                        disabled={isUploading}
                        className="h-8"
                    >
                        <MdClose size={16} />
                    </Button>
                </div>
            ) : (
                <div className="space-y-2">
                    {isEditing && (
                        <div className="flex items-center justify-between mb-2">
                            <p className="text-sm text-gray-600">Substituir recibo existente</p>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => setIsEditing(false)}
                                className="h-7"
                            >
                                Cancelar
                            </Button>
                        </div>
                    )}
                    <div
                        {...getRootProps()}
                        className={`
                            border-2 border-dashed rounded-lg p-4 cursor-pointer transition-colors
                            ${isDragActive ? 'border-accent bg-accent/10' : 'border-gray-300 hover:border-accent hover:bg-gray-50'}
                            ${isUploading ? 'opacity-50 cursor-not-allowed' : ''}
                        `}
                    >
                        <input {...getInputProps()} disabled={isUploading} />
                        <div className="flex flex-col items-center justify-center gap-2">
                            <MdOutlineFileUpload
                                size={32}
                                className={isDragActive ? 'text-accent' : 'text-gray-400'}
                            />
                            <p className="text-sm text-center text-gray-600">
                                {isDragActive
                                    ? 'Solte o ficheiro aqui'
                                    : isEditing
                                    ? 'Clique ou arraste o novo recibo aqui'
                                    : 'Clique ou arraste o recibo aqui'}
                            </p>
                            <p className="text-xs text-gray-500">
                                PDF, JPG ou PNG
                            </p>
                        </div>
                    </div>
                </div>
            )}

            {/* Preview Dialog */}
            {previewFile && (
                <Dialog open={showPreviewDialog} onOpenChange={setShowPreviewDialog}>
                    <DialogContent className="max-w-4xl">
                        <DialogHeader>
                            <DialogTitle>Pré-visualização do Recibo</DialogTitle>
                        </DialogHeader>
                        <div className="mt-4">
                            {previewFile.type.startsWith('image/') ? (
                                <img
                                    src={URL.createObjectURL(previewFile)}
                                    alt="Preview"
                                    className="max-w-full h-auto rounded"
                                />
                            ) : (
                                <div className="flex items-center justify-center p-8 bg-gray-100 rounded">
                                    <p className="text-gray-600">Pré-visualização não disponível para PDF</p>
                                </div>
                            )}
                        </div>
                    </DialogContent>
                </Dialog>
            )}
        </>
    );
}

