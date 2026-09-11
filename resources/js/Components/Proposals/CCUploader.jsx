import { useState, useCallback, useEffect } from 'react';
import { useDropzone } from 'react-dropzone';
import { MdOutlineFileUpload, MdCheckCircle, MdError, MdDelete, MdVisibility, MdDownload } from 'react-icons/md';
import { handleToast } from '@/Components/toast';
import { router } from '@inertiajs/react';
import { maybeCompressImage } from '@/lib/compressImage';
import { NETWORK_ERROR_TOAST_ID, unfinishedVisitReason } from '@/lib/networkError';

// LF-100070 — o router.post só chama onSuccess OU onError quando o servidor
// responde com uma página Inertia. Se o pedido fica sem resposta (rede caiu a
// meio do upload), é interrompido por outra visita, ou recebe HTML (413/500),
// nenhum dos dois corre e a promessa do upload ficava pendurada para sempre:
// spinner eterno, nenhuma mensagem. O onFinish corre sempre — é aí que se
// rejeita o que ficou por resolver, com a razão.
function trackVisit(reject) {
    let settled = false;
    let exception = null;
    const offException = router.on('exception', (event) => {
        exception = event.detail.exception;
    });

    return {
        settle: () => {
            settled = true;
        },
        settleUnfinished: (visit) => {
            offException();
            if (settled) return;
            settled = true;
            reject(Object.assign(new Error('upload unfinished'), {
                uploadUnfinished: unfinishedVisitReason(visit, exception),
            }));
        },
    };
}

const UNFINISHED_UPLOAD_COPY = {
    network: ['Falha na ligação', 'O documento não foi enviado. Verifique a ligação à internet e tente novamente.'],
    interrupted: ['Carregamento interrompido', 'O envio do documento foi interrompido antes de terminar. Tente novamente.'],
    server: ['O documento não foi carregado', 'O servidor não conseguiu receber o ficheiro. Tente novamente; se voltar a falhar, contacte o suporte.'],
};

// Mesmo id do aviso geral de rede (app.jsx): este, com o botão de repetir,
// substitui-o em vez de aparecerem dois.
function notifyUnfinishedUpload(error, retry) {
    const copy = UNFINISHED_UPLOAD_COPY[error?.uploadUnfinished];
    if (!copy) return; // onError já mostrou a mensagem de validação

    handleToast({
        id: NETWORK_ERROR_TOAST_ID,
        type: 'error',
        message: copy[0],
        description: copy[1],
        action: { label: 'Tentar novamente', onClick: retry },
    });
}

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
    documentType: initialDocumentType = null, // If provided, use this and hide dropdown
    onDocumentTypeChange = null, // Notify the parent when the user picks a document type
}) {
    const [documentType, setDocumentType] = useState(initialDocumentType || 'cc'); // Use provided type or default to CC
    const [frontFile, setFrontFile] = useState(existingFront);
    const [backFile, setBackFile] = useState(existingBack);
    const [singleFile, setSingleFile] = useState(existingFront || existingBack); // For single-side documents
    const [isUploadingFront, setIsUploadingFront] = useState(false);
    const [isUploadingBack, setIsUploadingBack] = useState(false);
    const [isUploadingSingle, setIsUploadingSingle] = useState(false);
    const [isRemovingFront, setIsRemovingFront] = useState(false);
    const [isRemovingBack, setIsRemovingBack] = useState(false);
    const [isRemovingSingle, setIsRemovingSingle] = useState(false);

    // Document type options
    const documentTypes = [
        { value: 'cc', label: 'Cartão de Cidadão' },
        { value: 'passport', label: 'Passaporte' },
        { value: 'titulo_residencia', label: 'Título de Residência' },
        { value: 'other', label: 'Outro' },
    ];

    // Check if document type requires two sides
    const requiresTwoSides = documentType === 'cc';

    // Whether any file is already uploaded for this titular. Changing the document
    // type while files exist would orphan them in the session (the previous type's
    // uploads stay stored), breaking the final validation — so we lock the type
    // selector until the client removes them.
    const hasAnyUpload = !!(frontFile || backFile || singleFile);

    // Update state when existing files change
    useEffect(() => {
        setFrontFile(existingFront);
        setBackFile(existingBack);
        // If we have a single-side document (passport, etc.) and it's in existingFront, also set singleFile
        if (existingFront && !existingBack && initialDocumentType && initialDocumentType !== 'cc') {
            setSingleFile(existingFront);
        } else if (existingFront || existingBack) {
            setSingleFile(existingFront || existingBack);
        } else {
            setSingleFile(null);
        }
    }, [existingFront, existingBack, initialDocumentType]);

    // Update document type when initialDocumentType prop changes
    useEffect(() => {
        if (initialDocumentType) {
            setDocumentType(initialDocumentType);
        }
    }, [initialDocumentType]);

    // router.post (Inertia v1.x) returns void, so `await` resolves instantly.
    // Wrap in a real Promise that only settles when the server responds — otherwise the
    // green "carregado" state would paint before the upload is actually persisted.
    const uploadFile = useCallback((file, side) => {
        return new Promise((resolve, reject) => {
            const formData = new FormData();
            formData.append('file', file);
            formData.append('titular_type', titularType);
            formData.append('document_type', documentType);
            formData.append('side', side);

            const sideLabel = side === 'front' ? 'frente' : side === 'back' ? 'verso' : 'documento';
            const docTypeLabel = documentTypes.find(dt => dt.value === documentType)?.label || 'Documento';
            const errorMessage = 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.';

            if (proposalId) {
                const titularIdValue = titularId ||
                                      existingFront?.titular_id ||
                                      existingBack?.titular_id ||
                                      '';
                if (!titularIdValue) {
                    reject(new Error('Titular ID is required for existing proposal upload'));
                    return;
                }
                formData.append('titular_id', titularIdValue);
                const { settle, settleUnfinished } = trackVisit(reject);
                router.post(route('proposals.cc-documents.upload', { proposalId }), formData, {
                    forceFormData: true,
                    preserveScroll: true,
                    preserveState: false,
                    onSuccess: (page) => {
                        settle();
                        handleToast({
                            message: `${docTypeLabel} ${sideLabel} carregado com sucesso!`,
                            type: 'success',
                        });
                        router.reload({
                            only: ['ccDocuments', 'titularsForCC'],
                            preserveScroll: true,
                            onFinish: () => {
                                const flashDoc = page.props?.flash?.document;
                                if (flashDoc && flashDoc.id) {
                                    const docState = {
                                        id: flashDoc.id,
                                        name: flashDoc.name,
                                        size: flashDoc.size,
                                        view_url: flashDoc.view_url || route('documents.cc.view', { id: flashDoc.id }),
                                        download_url: flashDoc.download_url || route('documents.cc.download', { id: flashDoc.id }),
                                    };
                                    if (side === 'front') {
                                        setFrontFile(docState);
                                    } else {
                                        setBackFile(docState);
                                    }
                                }
                                if (onUploadSuccess) {
                                    onUploadSuccess(side, flashDoc || { name: file.name, size: file.size });
                                }
                                resolve();
                            },
                        });
                    },
                    onError: () => {
                        settle();
                        handleToast({ message: errorMessage, type: 'error' });
                        reject(new Error('upload failed'));
                    },
                    onFinish: settleUnfinished,
                });
            } else {
                formData.append('titular_index', titularIndex);
                const { settle, settleUnfinished } = trackVisit(reject);
                router.post(route('proposal.upload-cc'), formData, {
                    forceFormData: true,
                    preserveScroll: true,
                    preserveState: true,
                    onSuccess: () => {
                        settle();
                        handleToast({
                            message: `${docTypeLabel} ${sideLabel} carregado com sucesso!`,
                            type: 'success',
                        });
                        if (onUploadSuccess) {
                            onUploadSuccess(side, { name: file.name, size: file.size });
                        }
                        resolve();
                    },
                    onError: () => {
                        settle();
                        handleToast({ message: errorMessage, type: 'error' });
                        reject(new Error('upload failed'));
                    },
                    onFinish: settleUnfinished,
                });
            }
        });
    }, [titularType, titularIndex, proposalId, titularId, existingFront, existingBack, onUploadSuccess, documentType]);

    const onDropFront = useCallback(async (acceptedFiles) => {
        const file = acceptedFiles[0];
        if (!file) return;

        if (!file.type.startsWith('image/') && file.size > 16 * 1024 * 1024) {
            handleToast({ message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.', type: 'error' });
            return;
        }

        let compressed;
        try {
            compressed = await maybeCompressImage(file);
        } catch (err) {
            if (err?.imageTooLarge) {
                handleToast({
                    message: 'Imagem demasiado grande',
                    type: 'error',
                    description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
                });
            }
            return;
        }

        setIsUploadingFront(true);
        try {
            await uploadFile(compressed, 'front');
            // For session-based uploads the server doesn't return a flash document, so we
            // paint the green card from local metadata. For existing-proposal uploads the
            // server-confirmed state (id, view_url, ...) is already set inside uploadFile.
            if (!proposalId) {
                const preview = compressed.type.startsWith('image/') ? URL.createObjectURL(compressed) : null;
                setFrontFile({
                    name: compressed.name,
                    size: compressed.size,
                    preview: preview,
                    isPdf: compressed.type === 'application/pdf'
                });
            }
        } catch (error) {
            console.error('Upload error:', error);
            notifyUnfinishedUpload(error, () => onDropSingle(acceptedFiles));
            notifyUnfinishedUpload(error, () => onDropBack(acceptedFiles));
            notifyUnfinishedUpload(error, () => onDropFront(acceptedFiles));
        } finally {
            setIsUploadingFront(false);
        }
    }, [uploadFile, proposalId]);

    const onDropBack = useCallback(async (acceptedFiles) => {
        const file = acceptedFiles[0];
        if (!file) return;

        if (!file.type.startsWith('image/') && file.size > 16 * 1024 * 1024) {
            handleToast({ message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.', type: 'error' });
            return;
        }

        let compressed;
        try {
            compressed = await maybeCompressImage(file);
        } catch (err) {
            if (err?.imageTooLarge) {
                handleToast({
                    message: 'Imagem demasiado grande',
                    type: 'error',
                    description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
                });
            }
            return;
        }

        setIsUploadingBack(true);
        try {
            await uploadFile(compressed, 'back');
            if (!proposalId) {
                const preview = compressed.type.startsWith('image/') ? URL.createObjectURL(compressed) : null;
                setBackFile({
                    name: compressed.name,
                    size: compressed.size,
                    preview: preview,
                    isPdf: compressed.type === 'application/pdf'
                });
            }
        } catch (error) {
            console.error('Upload error:', error);
        } finally {
            setIsUploadingBack(false);
        }
    }, [uploadFile, proposalId]);

    const onDropSingle = useCallback(async (acceptedFiles) => {
        const file = acceptedFiles[0];
        if (!file) return;

        if (!file.type.startsWith('image/') && file.size > 16 * 1024 * 1024) {
            handleToast({ message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.', type: 'error' });
            return;
        }

        let compressed;
        try {
            compressed = await maybeCompressImage(file);
        } catch (err) {
            if (err?.imageTooLarge) {
                handleToast({
                    message: 'Imagem demasiado grande',
                    type: 'error',
                    description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
                });
            }
            return;
        }

        setIsUploadingSingle(true);
        try {
            await uploadFile(compressed, 'single');
            if (!proposalId) {
                const preview = compressed.type.startsWith('image/') ? URL.createObjectURL(compressed) : null;
                setSingleFile({
                    name: compressed.name,
                    size: compressed.size,
                    preview: preview,
                    isPdf: compressed.type === 'application/pdf'
                });
            }
        } catch (error) {
            console.error('Upload error:', error);
        } finally {
            setIsUploadingSingle(false);
        }
    }, [uploadFile, proposalId]);

    const { getRootProps: getRootPropsFront, getInputProps: getInputPropsFront, isDragActive: isDragActiveFront } = useDropzone({
        accept: {
            'image/jpeg': ['.jpg', '.jpeg'],
            'image/png': ['.png'],
            'application/pdf': ['.pdf'],
        },
        multiple: false,
        onDrop: onDropFront,
        onDropRejected: (fileRejections) => {
            const { errors } = fileRejections[0];
            if (errors[0]?.code === 'file-invalid-type') {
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
        multiple: false,
        onDrop: onDropBack,
        onDropRejected: (fileRejections) => {
            const { errors } = fileRejections[0];
            if (errors[0]?.code === 'file-invalid-type') {
                handleToast({
                    message: 'Tipo de ficheiro inválido',
                    type: 'error',
                    description: 'Os formatos permitidos são JPG, PNG e PDF.',
                });
            }
        },
    });

    const { getRootProps: getRootPropsSingle, getInputProps: getInputPropsSingle, isDragActive: isDragActiveSingle } = useDropzone({
        accept: {
            'image/jpeg': ['.jpg', '.jpeg'],
            'image/png': ['.png'],
            'application/pdf': ['.pdf'],
        },
        multiple: false,
        onDrop: onDropSingle,
        onDropRejected: (fileRejections) => {
            const { errors } = fileRejections[0];
            if (errors[0]?.code === 'file-invalid-type') {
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
            if (isRemovingFront) return;
            // If it's a session-based file (no id), delete from session
            if (!proposalId && frontFile && !frontFile.id) {
                setIsRemovingFront(true);
                try {
                    await router.delete(route('proposal.delete-cc'), {
                        data: {
                            titular_type: titularType,
                            titular_index: titularIndex,
                            document_type: documentType,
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
                        onFinish: () => {
                            setIsRemovingFront(false);
                        },
                    });
                } catch (error) {
                    console.error('Error removing file:', error);
                    setIsRemovingFront(false);
                    handleToast({
                        message: 'Erro ao remover documento',
                        type: 'error',
                    });
                }
            } else {
                // Existing-proposal file with id: only clear local state so the dropzone
                // reveals for a replacement upload. Don't notify the parent — its onRemove
                // triggers router.reload, which re-reads existingFront from the DB and
                // the useEffect would restore the file, making the click look like a no-op.
                // The upload endpoint replaces the document via replaceIdentityDocument.
                // Actual deletion lives on the dedicated MdDelete button (canDelete branch).
                setFrontFile(null);
            }
        } else if (side === 'back') {
            if (isRemovingBack) return;
            // If it's a session-based file (no id), delete from session
            if (!proposalId && backFile && !backFile.id) {
                setIsRemovingBack(true);
                try {
                    await router.delete(route('proposal.delete-cc'), {
                        data: {
                            titular_type: titularType,
                            titular_index: titularIndex,
                            document_type: documentType,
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
                        onFinish: () => {
                            setIsRemovingBack(false);
                        },
                    });
                } catch (error) {
                    console.error('Error removing file:', error);
                    setIsRemovingBack(false);
                    handleToast({
                        message: 'Erro ao remover documento',
                        type: 'error',
                    });
                }
            } else {
                // Same reasoning as the 'front' branch above: only clear local state.
                setBackFile(null);
            }
        } else {
            // single (non-CC documents: passaporte, título de residência, etc.)
            if (isRemovingSingle) return;
            // Session-based file (no id): delete from the session so the upload
            // doesn't stay orphaned and the type selector can unlock cleanly.
            if (!proposalId && singleFile && !singleFile.id) {
                setIsRemovingSingle(true);
                try {
                    await router.delete(route('proposal.delete-cc'), {
                        data: {
                            titular_type: titularType,
                            titular_index: titularIndex,
                            document_type: documentType,
                            side: 'single',
                        },
                        preserveScroll: true,
                        preserveState: true,
                        onSuccess: () => {
                            setSingleFile(null);
                            if (onRemove) onRemove('single');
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
                        onFinish: () => {
                            setIsRemovingSingle(false);
                        },
                    });
                } catch (error) {
                    console.error('Error removing file:', error);
                    setIsRemovingSingle(false);
                    handleToast({
                        message: 'Erro ao remover documento',
                        type: 'error',
                    });
                }
            } else {
                // Existing-proposal file with id: only clear local state.
                setSingleFile(null);
                if (onRemove) onRemove('single');
            }
        }
    };

    const formatFileSize = (bytes) => {
        if (!bytes) return '';
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(2) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
    };

    const renderUploadArea = () => {
        if (requiresTwoSides) {
            return (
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
                                
                                {frontFile && (
                                    <button
                                        type="button"
                                        onClick={() => removeFile('front')}
                                        disabled={isRemovingFront}
                                        className="mt-2 text-xs text-primary hover:text-primary-dark underline disabled:opacity-50 disabled:cursor-not-allowed disabled:no-underline"
                                    >
                                        {isRemovingFront ? 'A remover...' : (frontFile?.id ? 'Substituir ficheiro' : 'Remover ficheiro')}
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
                                        JPG, PNG ou PDF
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
                                
                                {backFile && (
                                    <button
                                        type="button"
                                        onClick={() => removeFile('back')}
                                        disabled={isRemovingBack}
                                        className="mt-2 text-xs text-primary hover:text-primary-dark underline disabled:opacity-50 disabled:cursor-not-allowed disabled:no-underline"
                                    >
                                        {isRemovingBack ? 'A remover...' : (backFile?.id ? 'Substituir ficheiro' : 'Remover ficheiro')}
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
                                        JPG, PNG ou PDF
                                    </p>
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            );
        } else {
            return (
                <div className="flex flex-col gap-2">
                    <label className="text-xs font-semibold text-gray-700 uppercase">
                        Documento
                    </label>
                    {singleFile ? (
                        <div className="relative border border-green-300 bg-green-50 rounded-lg p-3">
                            <div className="flex items-center justify-between mb-2">
                                <div className="flex items-center gap-2 flex-1 min-w-0">
                                    <MdCheckCircle className="text-green-600 flex-shrink-0" size={20} />
                                    <div className="flex flex-col min-w-0 flex-1">
                                        <span className="text-xs font-medium text-gray-800 truncate">
                                            {singleFile.name}
                                        </span>
                                        <span className="text-xs text-gray-500">
                                            {formatFileSize(singleFile.size)}
                                        </span>
                                    </div>
                                </div>
                            </div>
                            
                            {singleFile.preview && !singleFile.isPdf && (
                                <img
                                    src={singleFile.preview}
                                    alt="Preview"
                                    className="mt-2 w-full h-32 object-contain rounded border border-gray-200"
                                />
                            )}
                            {singleFile.isPdf && !singleFile.id && (
                                <div className="mt-2 w-full h-32 flex items-center justify-center bg-gray-100 rounded border border-gray-200">
                                    <div className="text-center">
                                        <MdOutlineFileUpload size={32} className="text-gray-400 mx-auto mb-2" />
                                        <p className="text-xs text-gray-600">PDF carregado</p>
                                    </div>
                                </div>
                            )}
                            
                            {singleFile && (
                                <button
                                    type="button"
                                    onClick={() => removeFile('single')}
                                    disabled={isRemovingSingle}
                                    className="mt-2 text-xs text-primary hover:text-primary-dark underline disabled:opacity-50 disabled:cursor-not-allowed disabled:no-underline"
                                >
                                    {isRemovingSingle ? 'A remover...' : (singleFile?.id ? 'Substituir ficheiro' : 'Remover ficheiro')}
                                </button>
                            )}
                        </div>
                    ) : (
                        <div
                            {...getRootPropsSingle()}
                            className={`border-2 border-dashed rounded-lg p-6 cursor-pointer transition-colors ${
                                isDragActiveSingle
                                    ? 'border-primary bg-primary-light'
                                    : 'border-gray-300 hover:border-primary'
                            } ${isUploadingSingle ? 'opacity-50 pointer-events-none' : ''}`}
                        >
                            <input {...getInputPropsSingle()} />
                            <div className="flex flex-col items-center justify-center gap-2">
                                <MdOutlineFileUpload
                                    size={32}
                                    className={isDragActiveSingle ? 'text-primary' : 'text-gray-400'}
                                />
                                <p className="text-xs text-center text-gray-600">
                                    {isDragActiveSingle
                                        ? 'Solte o ficheiro aqui'
                                        : 'Clique ou arraste para carregar'}
                                </p>
                                <p className="text-xs text-gray-400">
                                    JPG, PNG ou PDF
                                </p>
                            </div>
                        </div>
                    )}
                </div>
            );
        }
    };

    return (
        <div className="flex flex-col gap-4 p-4 border border-gray-200 rounded-lg">
            <div className="flex items-center gap-2 flex-wrap">
                <span className="text-primary uppercase font-bold text-sm">
                    {titularName}
                </span>
                <span className="text-xs text-gray-500">
                    (Documento de Identificação)
                </span>
            </div>

            {/* Document Type Selector - Only show if documentType prop not provided */}
            {!initialDocumentType && (
                <div className="flex flex-col gap-2">
                    <label className="text-xs font-semibold text-gray-700 uppercase">
                        Tipo de Documento
                    </label>
                    <select
                        value={documentType}
                        onChange={(e) => {
                            // Guard: never change type while files exist (selector is
                            // disabled in that case, but keep this defensive).
                            if (hasAnyUpload) return;
                            setDocumentType(e.target.value);
                            onDocumentTypeChange?.(e.target.value);
                            setFrontFile(null);
                            setBackFile(null);
                            setSingleFile(null);
                        }}
                        className="text-sm border border-gray-300 rounded px-3 py-2 focus:outline-none focus:ring-2 focus:ring-primary disabled:bg-gray-100 disabled:cursor-not-allowed disabled:text-gray-500"
                        disabled={hasAnyUpload} // Lock while any file is uploaded — remove first to switch type
                    >
                        {documentTypes.map((type) => (
                            <option key={type.value} value={type.value}>
                                {type.label}
                            </option>
                        ))}
                    </select>
                    {hasAnyUpload && (
                        <p className="text-xs text-amber-600 flex items-start gap-1">
                            <MdError className="flex-shrink-0 mt-0.5" size={13} />
                            <span>Para mudar o tipo de documento, remove primeiro o(s) ficheiro(s) carregado(s).</span>
                        </p>
                    )}
                </div>
            )}
            
            {/* Show document type label when provided via prop */}
            {initialDocumentType && (
                <div className="flex flex-col gap-1">
                    <span className="text-xs font-semibold text-gray-700 uppercase">
                        Tipo de Documento
                    </span>
                    <span className="text-sm text-gray-600">
                        {documentTypes.find(dt => dt.value === documentType)?.label || 'Cartão de Cidadão'}
                    </span>
                </div>
            )}

            {renderUploadArea()}
        </div>
    );
}
