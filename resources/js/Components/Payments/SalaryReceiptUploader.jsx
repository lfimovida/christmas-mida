import { useState, useCallback } from 'react';
import { useDropzone } from 'react-dropzone';
import { maybeCompressImage } from '@/lib/compressImage';
import { Button } from '@/Components/ui/button';
import { MdOutlineFileUpload, MdCheckCircle, MdError, MdDelete, MdVisibility, MdDownload, MdClose } from 'react-icons/md';
import { handleToast } from '@/Components/toast';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogFooter } from '@/Components/ui/dialog';
import { apiUrl } from '@/Utils/apiUrl';

export default function SalaryReceiptUploader({
    salaryPaymentId,
    hasReceipt = false,
    receiptFileName = null,
    amount = null,
    onUploadSuccess,
    onDeleteSuccess,
    canDelete = true,
}) {
    const [isUploading, setIsUploading] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);
    const [previewFile, setPreviewFile] = useState(null);
    const [showAmountDialog, setShowAmountDialog] = useState(false);
    const [receiptAmount, setReceiptAmount] = useState(amount?.toString() || '');

    const uploadFile = useCallback(async (file, uploadAmount) => {
        setIsUploading(true);

        try {
            const formData = new FormData();
            formData.append('file', file);
            formData.append('amount', uploadAmount || receiptAmount || amount || '');

            const response = await fetch(apiUrl(`/api/salaries/${salaryPaymentId}/receipt`), {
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
                    message: 'Recibo de salário carregado com sucesso!',
                    type: 'success',
                });
                if (onUploadSuccess) {
                    // Reload the salary payments list
                    onUploadSuccess();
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
            setShowAmountDialog(false);
        }
    }, [salaryPaymentId, receiptAmount, amount, onUploadSuccess]);

    const deleteReceipt = useCallback(async () => {
        if (!confirm('Tem a certeza que deseja eliminar este recibo?')) {
            return;
        }

        setIsDeleting(true);

        try {
            const response = await fetch(apiUrl(`/api/salaries/${salaryPaymentId}/receipt`), {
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
                    // Call the callback to reload data
                    onDeleteSuccess();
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
    }, [salaryPaymentId, onDeleteSuccess]);

    const viewReceipt = () => {
        window.open(apiUrl(`/api/salaries/${salaryPaymentId}/receipt/view`), '_blank');
    };

    const downloadReceipt = () => {
        window.open(apiUrl(`/api/salaries/${salaryPaymentId}/receipt/download`), '_blank');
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
                // Show amount dialog if amount is not set
                if (!amount && !receiptAmount) {
                    setShowAmountDialog(true);
                }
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
    }, [amount, receiptAmount]);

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
            const uploadAmount = receiptAmount || amount;
            if (!uploadAmount || parseFloat(uploadAmount) <= 0) {
                handleToast({
                    message: 'Valor é obrigatório e deve ser maior que zero',
                    type: 'error',
                });
                return;
            }
            uploadFile(previewFile, uploadAmount);
        }
    };

    // If receipt exists, show actions
    if (hasReceipt && receiptFileName) {
        return (
            <div className="flex items-center gap-2">
                <div className="flex items-center gap-2 px-3 py-1.5 bg-green-100 rounded-lg">
                    <MdCheckCircle className="text-green-600" size={18} />
                    <span className="text-sm font-medium text-green-700">Recibo carregado</span>
                    <span className="text-xs text-green-600 truncate max-w-[150px]">{receiptFileName}</span>
                </div>
                <Button
                    variant="outline"
                    size="sm"
                    onClick={viewReceipt}
                    className="h-8"
                >
                    <MdVisibility size={16} className="mr-1" />
                    Ver
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    onClick={downloadReceipt}
                    className="h-8"
                >
                    <MdDownload size={16} className="mr-1" />
                    Descarregar
                </Button>
                {canDelete && (
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={deleteReceipt}
                        disabled={isDeleting}
                        className="h-8 text-red-600 hover:text-red-700 hover:bg-red-50"
                    >
                        <MdDelete size={16} />
                    </Button>
                )}
            </div>
        );
    }

    // Upload area
    return (
        <>
            {previewFile ? (
                <div className="space-y-3">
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
                            onClick={() => {
                                if (!amount && !receiptAmount) {
                                    setShowAmountDialog(true);
                                } else {
                                    handleConfirmUpload();
                                }
                            }}
                            disabled={isUploading}
                            className="h-8 bg-blue-600 text-white hover:bg-blue-700"
                        >
                            {isUploading ? 'A carregar...' : 'Confirmar'}
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => {
                                setPreviewFile(null);
                                setShowAmountDialog(false);
                            }}
                            disabled={isUploading}
                            className="h-8"
                        >
                            <MdClose size={16} />
                        </Button>
                    </div>
                </div>
            ) : (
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
                                : 'Clique ou arraste o recibo aqui'}
                        </p>
                        <p className="text-xs text-gray-500">
                            PDF, JPG ou PNG
                        </p>
                    </div>
                </div>
            )}

            {/* Amount Dialog */}
            <Dialog open={showAmountDialog} onOpenChange={setShowAmountDialog}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Valor do Salário</DialogTitle>
                    </DialogHeader>
                    <div className="py-4">
                        <label className="block text-sm font-medium mb-2">
                            Valor <span className="text-red-500">*</span>
                        </label>
                        <input
                            type="number"
                            step="0.01"
                            value={receiptAmount}
                            onChange={(e) => setReceiptAmount(e.target.value)}
                            className="w-full border rounded-lg px-3 py-2"
                            placeholder="0.00"
                            required
                            autoFocus
                        />
                        <p className="text-xs text-gray-500 mt-2">
                            Este valor será usado para cálculo de custos
                        </p>
                    </div>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => {
                                setShowAmountDialog(false);
                                setPreviewFile(null);
                            }}
                        >
                            Cancelar
                        </Button>
                        <Button
                            onClick={() => {
                                if (!receiptAmount || parseFloat(receiptAmount) <= 0) {
                                    handleToast({
                                        message: 'Valor é obrigatório e deve ser maior que zero',
                                        type: 'error',
                                    });
                                    return;
                                }
                                handleConfirmUpload();
                            }}
                            className="bg-accent hover:bg-accent-hover text-white"
                        >
                            Confirmar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

