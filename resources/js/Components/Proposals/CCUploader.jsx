import { useState, useCallback, useEffect } from 'react';
import { useDropzone } from 'react-dropzone';
import { MdOutlineFileUpload, MdCheckCircle, MdError, MdDelete, MdVisibility, MdDownload } from 'react-icons/md';
import { handleToast } from '@/Components/toast';
import { router } from '@inertiajs/react';

export default function CCUploader({
    titularName,
    titularType,
    titularIndex,
    onUploadSuccess,
    onRemove,
    existingFront = null,
    existingBack = null,
    proposalId = null, // If provided, uploads to existing proposal
    titularId = null, // Explicit titular ID for existing proposals
    canDelete = false, // Allow deletion of existing files
}) {
    const [frontFile, setFrontFile] = useState(existingFront);
    const [backFile, setBackFile] = useState(existingBack);
    const [isUploadingFront, setIsUploadingFront] = useState(false);
    const [isUploadingBack, setIsUploadingBack] = useState(false);

    // Update state when existing files change
    useEffect(() => {
        setFrontFile(existingFront);
        setBackFile(existingBack);
    }, [existingFront, existingBack]);

    const uploadFile = useCallback(async (file, side) => {
        const formData = new FormData();
        formData.append('file', file);
        formData.append('titular_type', titularType);
        formData.append('side', side);
        
        if (proposalId) {
            // Upload to existing proposal
            // Get titular_id from props, existing documents, or fallback
            const titularIdValue = titularId || 
                                  existingFront?.titular_id || 
                                  existingBack?.titular_id || 
                                  '';
            if (!titularIdValue) {
                throw new Error('Titular ID is required for existing proposal upload');
            }
            formData.append('titular_id', titularIdValue);
            return router.post(route('proposals.cc-documents.upload', { proposalId }), formData, {
                forceFormData: true,
                preserveScroll: true,
                preserveState: false, // Reload state to get updated documents from database
                onSuccess: (page) => {
                    handleToast({
                        message: `CC ${side === 'front' ? 'frente' : 'verso'} carregado com sucesso!`,
                        type: 'success',
                    });
                    // Reload page data to show updated documents from database
                    // Files are already saved to database, so reload will fetch them
                    router.reload({ 
                        only: ['ccDocuments', 'titularsForCC'], 
                        preserveScroll: true,
                        onFinish: () => {
                            // Update local state after reload
                            const flashDoc = page.props?.flash?.document;
                            if (flashDoc && flashDoc.id) {
                                if (side === 'front') {
                                    setFrontFile({
                                        id: flashDoc.id,
                                        name: flashDoc.name,
                                        size: flashDoc.size,
                                        view_url: flashDoc.view_url || route('documents.cc.view', { id: flashDoc.id }),
                                        download_url: flashDoc.download_url || route('documents.cc.download', { id: flashDoc.id }),
                                    });
                                } else {
                                    setBackFile({
                                        id: flashDoc.id,
                                        name: flashDoc.name,
                                        size: flashDoc.size,
                                        view_url: flashDoc.view_url || route('documents.cc.view', { id: flashDoc.id }),
                                        download_url: flashDoc.download_url || route('documents.cc.download', { id: flashDoc.id }),
                                    });
                                }
                            }
                            if (onUploadSuccess) {
                                onUploadSuccess(side, flashDoc || { name: file.name, size: file.size });
                            }
                        }
                    });
                },
                onError: (errors) => {
                    handleToast({
                        message: `Erro ao carregar CC ${side === 'front' ? 'frente' : 'verso'}`,
                        type: 'error',
                        description: errors.file || errors.message || 'Tente novamente',
                    });
                },
            });
        } else {
            // Upload during proposal creation (session-based)
            formData.append('titular_index', titularIndex);
            return router.post(route('proposal.upload-cc'), formData, {
                forceFormData: true,
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    handleToast({
                        message: `CC ${side === 'front' ? 'frente' : 'verso'} carregado com sucesso!`,
                        type: 'success',
                    });
                    if (onUploadSuccess) {
                        onUploadSuccess(side, { name: file.name, size: file.size });
                    }
                },
                onError: (errors) => {
                    handleToast({
                        message: `Erro ao carregar CC ${side === 'front' ? 'frente' : 'verso'}`,
                        type: 'error',
                        description: errors.file || errors.message || 'Tente novamente',
                    });
                },
            });
        }
    }, [titularType, titularIndex, proposalId, titularId, existingFront, existingBack, onUploadSuccess]);

    const onDropFront = useCallback(async (acceptedFiles) => {
        const file = acceptedFiles[0];
        if (!file) return;

        setIsUploadingFront(true);
        try {
            await uploadFile(file, 'front');
            // Only create preview for images, not PDFs
            const preview = file.type.startsWith('image/') ? URL.createObjectURL(file) : null;
            setFrontFile({ 
                name: file.name, 
                size: file.size, 
                preview: preview,
                isPdf: file.type === 'application/pdf'
            });
        } catch (error) {
            console.error('Upload error:', error);
            handleToast({
                message: 'Erro ao carregar ficheiro',
                type: 'error',
                description: error.message || 'Ocorreu um erro inesperado. Por favor, tente novamente.',
            });
        } finally {
            setIsUploadingFront(false);
        }
    }, [uploadFile]);

    const onDropBack = useCallback(async (acceptedFiles) => {
        const file = acceptedFiles[0];
        if (!file) return;

        setIsUploadingBack(true);
        try {
            await uploadFile(file, 'back');
            // Only create preview for images, not PDFs
            const preview = file.type.startsWith('image/') ? URL.createObjectURL(file) : null;
            setBackFile({ 
                name: file.name, 
                size: file.size, 
                preview: preview,
                isPdf: file.type === 'application/pdf'
            });
        } catch (error) {
            console.error('Upload error:', error);
            handleToast({
                message: 'Erro ao carregar ficheiro',
                type: 'error',
                description: error.message || 'Ocorreu um erro inesperado. Por favor, tente novamente.',
            });
        } finally {
            setIsUploadingBack(false);
        }
    }, [uploadFile]);

    const { getRootProps: getRootPropsFront, getInputProps: getInputPropsFront, isDragActive: isDragActiveFront } = useDropzone({
        accept: {
            'image/jpeg': ['.jpg', '.jpeg'],
            'image/png': ['.png'],
            'application/pdf': ['.pdf'],
        },
        maxSize: 2 * 1024 * 1024, // 2MB
        multiple: false,
        onDrop: onDropFront,
        onDropRejected: (fileRejections) => {
            const { errors } = fileRejections[0];
            if (errors[0]?.code === 'file-too-large') {
                handleToast({
                    message: 'Ficheiro muito grande',
                    type: 'error',
                    description: 'O tamanho máximo permitido é 2MB.',
                });
            } else if (errors[0]?.code === 'file-invalid-type') {
                handleToast({
                    message: 'Tipo de ficheiro inválido',
                    type: 'error',
                    description: 'Os formatos permitidos são JPG, PNG e PDF.',
                });
            }
        },
    });

    const { getRootProps: getRootPropsBack, getInputProps: getInputPropsBack, isDragActive: isDragActiveBack } = useDropzone({
        accept: {
            'image/jpeg': ['.jpg', '.jpeg'],
            'image/png': ['.png'],
            'application/pdf': ['.pdf'],
        },
        maxSize: 2 * 1024 * 1024, // 2MB
        multiple: false,
        onDrop: onDropBack,
        onDropRejected: (fileRejections) => {
            const { errors } = fileRejections[0];
            if (errors[0]?.code === 'file-too-large') {
                handleToast({
                    message: 'Ficheiro muito grande',
                    type: 'error',
                    description: 'O tamanho máximo permitido é 2MB.',
                });
            } else if (errors[0]?.code === 'file-invalid-type') {
                handleToast({
                    message: 'Tipo de ficheiro inválido',
                    type: 'error',
                    description: 'Os formatos permitidos são JPG, PNG e PDF.',
                });
            }
        },
    });

    const removeFile = async (side) => {
        if (side === 'front') {
            // If it's a session-based file (no id), delete from session
            if (!proposalId && frontFile && !frontFile.id) {
                try {
                    await router.delete(route('proposal.delete-cc'), {
                        data: {
                            titular_type: titularType,
                            titular_index: titularIndex,
                            side: 'front',
                        },
                        preserveScroll: true,
                        preserveState: true,
                        onSuccess: () => {
                            setFrontFile(null);
                            if (onRemove) onRemove('front');
                            handleToast({
                                message: 'Documento removido com sucesso',
                                type: 'success',
                            });
                        },
                        onError: (errors) => {
                            handleToast({
                                message: 'Erro ao remover documento',
                                type: 'error',
                                description: errors.file || errors.message || 'Tente novamente',
                            });
                        },
                    });
                } catch (error) {
                    console.error('Error removing file:', error);
                    handleToast({
                        message: 'Erro ao remover documento',
                        type: 'error',
                    });
                }
            } else {
                // For existing files with id, just clear local state
                // The delete button with canDelete prop handles actual deletion
                setFrontFile(null);
                if (onRemove) onRemove('front');
            }
        } else {
            // If it's a session-based file (no id), delete from session
            if (!proposalId && backFile && !backFile.id) {
                try {
                    await router.delete(route('proposal.delete-cc'), {
                        data: {
                            titular_type: titularType,
                            titular_index: titularIndex,
                            side: 'back',
                        },
                        preserveScroll: true,
                        preserveState: true,
                        onSuccess: () => {
                            setBackFile(null);
                            if (onRemove) onRemove('back');
                            handleToast({
                                message: 'Documento removido com sucesso',
                                type: 'success',
                            });
                        },
                        onError: (errors) => {
                            handleToast({
                                message: 'Erro ao remover documento',
                                type: 'error',
                                description: errors.file || errors.message || 'Tente novamente',
                            });
                        },
                    });
                } catch (error) {
                    console.error('Error removing file:', error);
                    handleToast({
                        message: 'Erro ao remover documento',
                        type: 'error',
                    });
                }
            } else {
                // For existing files with id, just clear local state
                // The delete button with canDelete prop handles actual deletion
                setBackFile(null);
                if (onRemove) onRemove('back');
            }
        }
    };

    const formatFileSize = (bytes) => {
        if (!bytes) return '';
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(2) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
    };

    return (
        <div className="flex flex-col gap-4 p-4 border border-gray-200 rounded-lg">
            <div className="flex items-center gap-2">
                <span className="text-primary uppercase font-bold text-sm">
                    {titularName}
                </span>
                <span className="text-xs text-gray-500">
                    (Cartão de Cidadão)
                </span>
            </div>

            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                {/* Front Upload */}
                <div className="flex flex-col gap-2">
                    <label className="text-xs font-semibold text-gray-700 uppercase">
                        Frente do CC
                    </label>
                    {frontFile ? (
                        <div className="relative border border-green-300 bg-green-50 rounded-lg p-3">
                            <div className="flex items-center justify-between mb-2">
                                <div className="flex items-center gap-2 flex-1 min-w-0">
                                    <MdCheckCircle className="text-green-600 flex-shrink-0" size={20} />
                                    <div className="flex flex-col min-w-0 flex-1">
                                        <span className="text-xs font-medium text-gray-800 truncate">
                                            {frontFile.name}
                                        </span>
                                        <span className="text-xs text-gray-500">
                                            {formatFileSize(frontFile.size)}
                                        </span>
                                    </div>
                                </div>
                                {canDelete && frontFile.id && (
                                    <button
                                        type="button"
                                        onClick={() => {
                                            if (confirm('Tem a certeza que deseja eliminar este documento?')) {
                                                router.delete(route('proposals.cc-documents.delete', { documentId: frontFile.id }), {
                                                    preserveScroll: true,
                                                    onSuccess: () => {
                                                        setFrontFile(null);
                                                        if (onRemove) onRemove('front');
                                                        handleToast({
                                                            message: 'Documento eliminado com sucesso',
                                                            type: 'success',
                                                        });
                                                    },
                                                    onError: () => {
                                                        handleToast({
                                                            message: 'Erro ao eliminar documento',
                                                            type: 'error',
                                                        });
                                                    },
                                                });
                                            }
                                        }}
                                        className="text-red-500 hover:text-red-700 flex-shrink-0 ml-2 p-1 hover:bg-red-50 rounded transition-colors"
                                    >
                                        <MdDelete size={18} />
                                    </button>
                                )}
                            </div>
                            
                            {/* View/Download buttons for existing files */}
                            {frontFile.id && (frontFile.view_url || frontFile.download_url) && (
                                <div className="flex flex-col gap-2 mb-2">
                                    {frontFile.view_url && (
                                        <a
                                            href={frontFile.view_url}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded hover:bg-primary-light transition-colors cursor-pointer"
                                        >
                                            <MdVisibility size={14} />
                                            Ver
                                        </a>
                                    )}
                                    {frontFile.download_url && (
                                        <a
                                            href={frontFile.download_url}
                                            download
                                            className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded hover:bg-primary-light transition-colors cursor-pointer"
                                        >
                                            <MdDownload size={14} />
                                            Descarregar
                                        </a>
                                    )}
                                </div>
                            )}
                            
                            {/* Preview for newly uploaded files */}
                            {frontFile.preview && !frontFile.isPdf && (
                                <img
                                    src={frontFile.preview}
                                    alt="Preview"
                                    className="mt-2 w-full h-32 object-contain rounded border border-gray-200"
                                />
                            )}
                            {frontFile.isPdf && !frontFile.id && (
                                <div className="mt-2 w-full h-32 flex items-center justify-center bg-gray-100 rounded border border-gray-200">
                                    <div className="text-center">
                                        <MdOutlineFileUpload size={32} className="text-gray-400 mx-auto mb-2" />
                                        <p className="text-xs text-gray-600">PDF carregado</p>
                                    </div>
                                </div>
                            )}
                            
                            {/* Replace button - show for both existing files (with id) and session-based files (without id) */}
                            {frontFile && (
                                <button
                                    type="button"
                                    onClick={() => removeFile('front')}
                                    className="mt-2 text-xs text-primary hover:text-primary-dark underline"
                                >
                                    Substituir ficheiro
                                </button>
                            )}
                        </div>
                    ) : (
                        <div
                            {...getRootPropsFront()}
                            className={`border-2 border-dashed rounded-lg p-6 cursor-pointer transition-colors ${
                                isDragActiveFront
                                    ? 'border-primary bg-primary-light'
                                    : 'border-gray-300 hover:border-primary'
                            } ${isUploadingFront ? 'opacity-50 pointer-events-none' : ''}`}
                        >
                            <input {...getInputPropsFront()} />
                            <div className="flex flex-col items-center justify-center gap-2">
                                <MdOutlineFileUpload
                                    size={32}
                                    className={isDragActiveFront ? 'text-primary' : 'text-gray-400'}
                                />
                                <p className="text-xs text-center text-gray-600">
                                    {isDragActiveFront
                                        ? 'Solte o ficheiro aqui'
                                        : 'Clique ou arraste para carregar'}
                                </p>
                                <p className="text-xs text-gray-400">
                                    JPG, PNG ou PDF (máx. 2MB)
                                </p>
                            </div>
                        </div>
                    )}
                </div>

                {/* Back Upload */}
                <div className="flex flex-col gap-2">
                    <label className="text-xs font-semibold text-gray-700 uppercase">
                        Verso do CC
                    </label>
                    {backFile ? (
                        <div className="relative border border-green-300 bg-green-50 rounded-lg p-3">
                            <div className="flex items-center justify-between mb-2">
                                <div className="flex items-center gap-2 flex-1 min-w-0">
                                    <MdCheckCircle className="text-green-600 flex-shrink-0" size={20} />
                                    <div className="flex flex-col min-w-0 flex-1">
                                        <span className="text-xs font-medium text-gray-800 truncate">
                                            {backFile.name}
                                        </span>
                                        <span className="text-xs text-gray-500">
                                            {formatFileSize(backFile.size)}
                                        </span>
                                    </div>
                                </div>
                                {canDelete && backFile.id && (
                                    <button
                                        type="button"
                                        onClick={() => {
                                            if (confirm('Tem a certeza que deseja eliminar este documento?')) {
                                                router.delete(route('proposals.cc-documents.delete', { documentId: backFile.id }), {
                                                    preserveScroll: true,
                                                    onSuccess: () => {
                                                        setBackFile(null);
                                                        if (onRemove) onRemove('back');
                                                        handleToast({
                                                            message: 'Documento eliminado com sucesso',
                                                            type: 'success',
                                                        });
                                                    },
                                                    onError: () => {
                                                        handleToast({
                                                            message: 'Erro ao eliminar documento',
                                                            type: 'error',
                                                        });
                                                    },
                                                });
                                            }
                                        }}
                                        className="text-red-500 hover:text-red-700 flex-shrink-0 ml-2 p-1 hover:bg-red-50 rounded transition-colors"
                                    >
                                        <MdDelete size={18} />
                                    </button>
                                )}
                            </div>
                            
                            {/* View/Download buttons for existing files */}
                            {backFile.id && (backFile.view_url || backFile.download_url) && (
                                <div className="flex flex-col gap-2 mb-2">
                                    {backFile.view_url && (
                                        <a
                                            href={backFile.view_url}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded hover:bg-primary-light transition-colors cursor-pointer"
                                        >
                                            <MdVisibility size={14} />
                                            Ver
                                        </a>
                                    )}
                                    {backFile.download_url && (
                                        <a
                                            href={backFile.download_url}
                                            download
                                            className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded hover:bg-primary-light transition-colors cursor-pointer"
                                        >
                                            <MdDownload size={14} />
                                            Descarregar
                                        </a>
                                    )}
                                </div>
                            )}
                            
                            {/* Preview for newly uploaded files */}
                            {backFile.preview && !backFile.isPdf && (
                                <img
                                    src={backFile.preview}
                                    alt="Preview"
                                    className="mt-2 w-full h-32 object-contain rounded border border-gray-200"
                                />
                            )}
                            {backFile.isPdf && !backFile.id && (
                                <div className="mt-2 w-full h-32 flex items-center justify-center bg-gray-100 rounded border border-gray-200">
                                    <div className="text-center">
                                        <MdOutlineFileUpload size={32} className="text-gray-400 mx-auto mb-2" />
                                        <p className="text-xs text-gray-600">PDF carregado</p>
                                    </div>
                                </div>
                            )}
                            
                            {/* Replace button - show for both existing files (with id) and session-based files (without id) */}
                            {backFile && (
                                <button
                                    type="button"
                                    onClick={() => removeFile('back')}
                                    className="mt-2 text-xs text-primary hover:text-primary-dark underline"
                                >
                                    Substituir ficheiro
                                </button>
                            )}
                        </div>
                    ) : (
                        <div
                            {...getRootPropsBack()}
                            className={`border-2 border-dashed rounded-lg p-6 cursor-pointer transition-colors ${
                                isDragActiveBack
                                    ? 'border-primary bg-primary-light'
                                    : 'border-gray-300 hover:border-primary'
                            } ${isUploadingBack ? 'opacity-50 pointer-events-none' : ''}`}
                        >
                            <input {...getInputPropsBack()} />
                            <div className="flex flex-col items-center justify-center gap-2">
                                <MdOutlineFileUpload
                                    size={32}
                                    className={isDragActiveBack ? 'text-primary' : 'text-gray-400'}
                                />
                                <p className="text-xs text-center text-gray-600">
                                    {isDragActiveBack
                                        ? 'Solte o ficheiro aqui'
                                        : 'Clique ou arraste para carregar'}
                                </p>
                                <p className="text-xs text-gray-400">
                                    JPG, PNG ou PDF (máx. 2MB)
                                </p>
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}

