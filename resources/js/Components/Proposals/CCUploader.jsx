import { useState, useCallback, useEffect, useRef } from 'react';
import { useDropzone } from 'react-dropzone';
import { MdOutlineFileUpload, MdCheckCircle, MdError, MdDelete, MdVisibility, MdDownload, MdRemoveCircleOutline } from 'react-icons/md';
import { handleToast, dismissToast } from '@/Components/toast';
import { router } from '@inertiajs/react';
import { maybeCompressImage } from '@/lib/compressImage';
import { unfinishedVisitReason, uploadToastId } from '@/lib/networkError';
import { runUploadDrop, SIZE_ERROR_MESSAGE } from '@/lib/ccUploadDrop';
import { queueVisit, isSkippedVisit, asInterruptedUpload, notifyDroppedAction, whenPageStays } from '@/lib/emissionVisitQueue';
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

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

// Cartão verde pintado com os metadados locais (uploads de sessão).
function previewStateFor(file) {
    return {
        name: file.name,
        size: file.size,
        preview: file.type.startsWith('image/') ? URL.createObjectURL(file) : null,
        isPdf: file.type === 'application/pdf',
    };
}

export default function CCUploader({
    titularName,
    titularType,
    titularIndex,
    titularToken = null, // LF-100554 — who the page showed for this slot (insurance emission)
    onUploadSuccess,
    onRemove,
    existingFront = null,
    existingBack = null,
    proposalId = null, // If provided, uploads to existing proposal
    titularId = null, // Explicit titular ID for existing proposals
    canDelete = false, // Allow deletion of existing files
    purgedFront = null, // LF-1773: dd/mm/aaaa when this side's file was erased (RGPD); the slot then takes a new upload
    purgedBack = null,
    documentType: initialDocumentType = null, // If provided, use this and hide dropdown
    onDocumentTypeChange = null, // Notify the parent when the user picks a document type
    defaultDocumentType = null, // Starting type when the dropdown stays (the type of files already uploaded)
    embedded = false, // LF-101110: a second document inside another uploader's box (no border, no name line)
    children = null, // LF-101110: rendered at the end of the box (the insurance review's CC next to a passport)
    heading = null, // LF-101110: a sub-heading naming the document, in place of «Tipo de Documento»
    headingNote = null, // LF-101110: one line under the sub-heading
    keepPageState = false, // LF-101110: an upload to an existing proposal keeps the page's state (no remount)
}) {
    const [documentType, setDocumentType] = useState(initialDocumentType || defaultDocumentType || 'cc'); // Use provided type or default to CC
    // LF-1773: an erased file reads as removed in its own slot (no size, no links).
    const purgedLine = (date) => (
        <div className="flex items-center gap-2 rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-xs text-neutral-700" data-testid="cc-slot-purged">
            <MdRemoveCircleOutline className="flex-shrink-0 text-neutral-500" size={16} aria-hidden="true" />
            <span>Apagado (RGPD) a {date}</span>
        </div>
    );
    const [frontFile, setFrontFile] = useState(existingFront);
    const [backFile, setBackFile] = useState(existingBack);
    const [singleFile, setSingleFile] = useState(existingFront || existingBack); // For single-side documents
    const [isUploadingFront, setIsUploadingFront] = useState(false);
    const [isUploadingBack, setIsUploadingBack] = useState(false);
    const [isUploadingSingle, setIsUploadingSingle] = useState(false);
    const [isRemovingFront, setIsRemovingFront] = useState(false);
    const [isRemovingBack, setIsRemovingBack] = useState(false);
    const [isRemovingSingle, setIsRemovingSingle] = useState(false);
    // LF-101110: a refused file is said next to its slot, and focus never drops to the page:
    // after an upload it moves to the next empty slot (or stays in this one), after a refusal
    // it goes back to the slot's upload zone.
    const [slotErrors, setSlotErrors] = useState({});
    const [focusAfter, setFocusAfter] = useState(null);
    const serverErrors = useRef({});
    const frontSlotRef = useRef(null);
    const backSlotRef = useRef(null);
    const singleSlotRef = useRef(null);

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
    // LF-100561 — a file uploading or waiting in the queue keeps the type it
    // was chosen with: switching meanwhile filed it under the old type.
    const isUploadingAny = isUploadingFront || isUploadingBack || isUploadingSingle;
    const typeLocked = hasAnyUpload || isUploadingAny;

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
    // LF-100561 — in the emission wizard, through its visit queue: a second
    // file chosen while this one uploads waits instead of cancelling it.
    const uploadFile = useCallback((file, side) => {
        const visit = () => new Promise((resolve, reject) => {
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
                    preserveState: keepPageState,
                    onSuccess: (page) => {
                        settle();
                        handleToast({
                            message: `${docTypeLabel} ${sideLabel} carregado com sucesso!`,
                            type: 'success',
                            // Names the document and side; the server only says «identidade».
                            overridesFlash: true,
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
                                    } else if (side === 'single') {
                                        setSingleFile(docState);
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
                    onError: (errors) => {
                        settle();
                        serverErrors.current[side] = errors?.file || null;
                        handleToast({ message: errors?.file || errorMessage, type: 'error' });
                        reject(new Error('upload failed'));
                    },
                    onFinish: settleUnfinished,
                });
            } else {
                formData.append('titular_index', titularIndex);
                if (titularToken) {
                    formData.append('titular_token', titularToken);
                }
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
                            // Names the document and side; the server only says «identidade».
                            overridesFlash: true,
                        });
                        // The queue waits for resolve(): a throwing callback must not hold it.
                        try {
                            if (onUploadSuccess) {
                                onUploadSuccess(side, { name: file.name, size: file.size });
                            }
                        } finally {
                            resolve();
                        }
                    },
                    onError: (errors) => {
                        settle();
                        serverErrors.current[side] = errors?.file || null;
                        handleToast({ message: errors?.file || errorMessage, type: 'error' });
                        reject(new Error('upload failed'));
                    },
                    onFinish: settleUnfinished,
                });
            }
        });

        // A dropped upload gets the «Carregamento interrompido» notice
        // (runUploadDrop) when the page stayed; leaving it says nothing.
        return proposalId ? visit() : queueVisit(visit).catch(async (error) => {
            if (isSkippedVisit(error) && !(await whenPageStays())) throw error;
            throw asInterruptedUpload(error);
        });
    }, [titularType, titularIndex, titularToken, proposalId, titularId, existingFront, existingBack, onUploadSuccess, documentType, keepPageState]);

    // Um aviso com «Tentar novamente» é persistente, e o sonner não vive dentro
    // da árvore React: sem isto, o aviso levantado na proposta A sobrevivia à
    // navegação e o botão — que fecha sobre o uploadFile antigo — anexava o
    // documento à proposta ERRADA.
    useEffect(() => () => {
        ['front', 'back', 'single'].forEach((side) => dismissToast(uploadToastId(side)));
    }, []);

    // Revisão do merge-train (F1): o retry repete o upload com o tipo de
    // documento em que falhou. Trocar o tipo (CC → Passaporte) fecha os avisos
    // pendentes, senão «Tentar novamente» gravava um CC a quem é passaporte.
    useEffect(() => {
        ['front', 'back', 'single'].forEach((side) => dismissToast(uploadToastId(side)));
    }, [documentType]);

    // Revisão E1 — uma zona de upload = uma chamada ao fluxo partilhado. O aviso
    // de falha com «Tentar novamente» vive lá dentro (runUploadDrop), por isso
    // nenhuma das três se pode voltar a esquecer dele: era o que acontecia à
    // frente e ao verso, que falhavam sem dizer nada ao cliente.
    const dropHandlerFor = (side, setUploading, setFile) => async (acceptedFiles) => {
        setSlotErrors((prev) => ({ ...prev, [side]: null }));
        serverErrors.current[side] = null;
        const result = await runUploadDrop({
            acceptedFiles,
            side,
            compress: maybeCompressImage,
            toast: handleToast,
            dismiss: dismissToast,
            upload: (file) => uploadFile(file, side),
            setUploading,
            onUploaded: (file) => {
                // Num upload de sessão o servidor não devolve documento; num upload para
                // uma proposta existente o estado confirmado já foi posto no uploadFile.
                if (!proposalId) setFile(previewStateFor(file));
            },
        });
        if (result === 'skipped') return;
        if (result !== 'uploaded') {
            setSlotErrors((prev) => ({
                ...prev,
                [side]: serverErrors.current[side]
                    || (result === 'compression-failed' ? 'A imagem excede os limites de processamento do browser. Redimensione-a e tente novamente.' : SIZE_ERROR_MESSAGE),
            }));
        }
        setFocusAfter({ side, ok: result === 'uploaded', at: Date.now() });
    };

    // The uploaded file can reach the slot a render after the upload settles (the reload's props
    // sync it in): until the target exists the request stays pending, for a couple of seconds.
    useEffect(() => {
        if (!focusAfter) return;
        if (Date.now() - focusAfter.at > 2000) {
            setFocusAfter(null);
            return;
        }
        const slots = { front: frontSlotRef, back: backSlotRef, single: singleSlotRef };
        const zoneOf = (side) => slots[side]?.current?.querySelector('[tabindex="0"]');
        const { side, ok } = focusAfter;
        const nextEmpty = side === 'front' ? zoneOf('back') : side === 'back' ? zoneOf('front') : null;
        const target = ok
            // The next empty slot, else the slot just used («Substituir ficheiro» on its file).
            ? nextEmpty || slots[side]?.current?.querySelector('[data-replace-file]')
            : zoneOf(side);
        if (!target) return;
        target.focus();
        setFocusAfter(null);
    }, [focusAfter, frontFile, backFile, singleFile]);

    const slotError = (side) => slotErrors[side] ? (
        <p role="alert" className="flex items-start gap-1 text-xs text-red-700" data-testid="cc-slot-error">
            <MdError className="mt-0.5 flex-shrink-0" size={14} aria-hidden="true" />
            <span>{slotErrors[side]}</span>
        </p>
    ) : null;
    const docTypeName = documentTypes.find((dt) => dt.value === documentType)?.label || 'Documento';

    const onDropFront = dropHandlerFor('front', setIsUploadingFront, setFrontFile);
    const onDropBack = dropHandlerFor('back', setIsUploadingBack, setBackFile);
    const onDropSingle = dropHandlerFor('single', setIsUploadingSingle, setSingleFile);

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

    // A session-based file (no id) is deleted from the wizard session, through
    // its visit queue (LF-100561) and with the person the page showed, so a
    // page left open while the people changed is refused.
    const removeSessionFile = async (side, setFile, setRemoving) => {
        setRemoving(true);
        try {
            await queueVisit(() => new Promise((settled) => router.delete(route('proposal.delete-cc'), {
                data: {
                    titular_type: titularType,
                    titular_index: titularIndex,
                    document_type: documentType,
                    side,
                    ...(titularToken ? { titular_token: titularToken } : {}),
                },
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    setFile(null);
                    if (onRemove) onRemove(side);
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
                    setRemoving(false);
                    settled();
                },
            })));
        } catch (error) {
            setRemoving(false);
            // Dropped while waiting: the file is still there, and the user is told.
            if (isSkippedVisit(error)) {
                notifyDroppedAction();
                return;
            }
            console.error('Error removing file:', error?.message);
            handleToast({
                message: 'Erro ao remover documento',
                type: 'error',
            });
        }
    };

    const removeFile = async (side) => {
        if (side === 'front') {
            if (isRemovingFront) return;
            // If it's a session-based file (no id), delete from session
            if (!proposalId && frontFile && !frontFile.id) {
                await removeSessionFile('front', setFrontFile, setIsRemovingFront);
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
                await removeSessionFile('back', setBackFile, setIsRemovingBack);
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
                await removeSessionFile('single', setSingleFile, setIsRemovingSingle);
            } else {
                // Same reasoning as the 'front' branch above: only clear local state.
                // Notifying the parent reloaded existingFront and put the file back,
                // so «Substituir ficheiro» did nothing for a single document (LF-1495).
                setSingleFile(null);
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
                    <div ref={frontSlotRef} className="flex flex-col gap-2">
                        <label className="text-xs font-semibold text-neutral-800 uppercase">
                            Frente do CC
                        </label>
                        {!frontFile && purgedFront && purgedLine(purgedFront)}
                        {slotError('front')}
                        {frontFile ? (
                            <div className="relative border border-green-300 bg-green-50 rounded-lg p-3">
                                <div className="flex items-center justify-between mb-2">
                                    <div className="flex items-center gap-2 flex-1 min-w-0">
                                        <MdCheckCircle className="text-green-600 flex-shrink-0" size={20} />
                                        <div className="flex flex-col min-w-0 flex-1">
                                            <span className="text-xs font-medium text-neutral-900 truncate">
                                                {frontFile.name}
                                            </span>
                                            <span className="text-xs text-neutral-600">
                                                {formatFileSize(frontFile.size)}
                                            </span>
                                            {frontFile.tag && <span className="text-xs font-semibold text-neutral-800" data-testid="cc-file-tag">{frontFile.tag}</span>}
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
                                            className="text-red-500 hover:text-red-700 flex-shrink-0 ml-2 p-1 hover:bg-red-50 rounded-full transition-colors"
                                            aria-label={`Apagar frente do ${docTypeName}`}
                                        >
                                            <MdDelete size={18} aria-hidden="true" />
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
                                                className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded-full hover:bg-primary-light transition-colors cursor-pointer"
                                            >
                                                <MdVisibility size={14} />
                                                Ver
                                            </a>
                                        )}
                                        {frontFile.download_url && (
                                            <a
                                                href={frontFile.download_url}
                                                download
                                                className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded-full hover:bg-primary-light transition-colors cursor-pointer"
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
                                        className="mt-2 w-full h-32 object-contain rounded-lg border border-neutral-100"
                                    />
                                )}
                                {frontFile.isPdf && !frontFile.id && (
                                    <div className="mt-2 w-full h-32 flex items-center justify-center bg-neutral-50 rounded-lg border border-neutral-100">
                                        <div className="text-center">
                                            <MdOutlineFileUpload size={32} className="text-neutral-600 mx-auto mb-2" />
                                            <p className="text-xs text-neutral-700">PDF carregado</p>
                                        </div>
                                    </div>
                                )}
                                
                                {frontFile && (
                                    <button
                                        type="button"
                                        onClick={() => removeFile('front')}
                                        data-replace-file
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
                                        : 'border-neutral-200 hover:border-primary'
                                } ${isUploadingFront ? 'opacity-50 pointer-events-none' : ''}`}
                            >
                                <input {...getInputPropsFront()} />
                                <div className="flex flex-col items-center justify-center gap-2">
                                    <MdOutlineFileUpload
                                        size={32}
                                        className={isDragActiveFront ? 'text-primary' : 'text-neutral-600'}
                                    />
                                    <p className="text-xs text-center text-neutral-700">
                                        {isDragActiveFront
                                            ? 'Solte o ficheiro aqui'
                                            : 'Clique ou arraste para carregar'}
                                    </p>
                                    <p className="text-xs text-neutral-600">
                                        JPG, PNG ou PDF
                                    </p>
                                </div>
                            </div>
                        )}
                    </div>

                    {/* Back Upload */}
                    <div ref={backSlotRef} className="flex flex-col gap-2">
                        <label className="text-xs font-semibold text-neutral-800 uppercase">
                            Verso do CC
                        </label>
                        {!backFile && purgedBack && purgedLine(purgedBack)}
                        {slotError('back')}
                        {backFile ? (
                            <div className="relative border border-green-300 bg-green-50 rounded-lg p-3">
                                <div className="flex items-center justify-between mb-2">
                                    <div className="flex items-center gap-2 flex-1 min-w-0">
                                        <MdCheckCircle className="text-green-600 flex-shrink-0" size={20} />
                                        <div className="flex flex-col min-w-0 flex-1">
                                            <span className="text-xs font-medium text-neutral-900 truncate">
                                                {backFile.name}
                                            </span>
                                            <span className="text-xs text-neutral-600">
                                                {formatFileSize(backFile.size)}
                                            </span>
                                            {backFile.tag && <span className="text-xs font-semibold text-neutral-800" data-testid="cc-file-tag">{backFile.tag}</span>}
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
                                            className="text-red-500 hover:text-red-700 flex-shrink-0 ml-2 p-1 hover:bg-red-50 rounded-full transition-colors"
                                            aria-label={`Apagar verso do ${docTypeName}`}
                                        >
                                            <MdDelete size={18} aria-hidden="true" />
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
                                                className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded-full hover:bg-primary-light transition-colors cursor-pointer"
                                            >
                                                <MdVisibility size={14} />
                                                Ver
                                            </a>
                                        )}
                                        {backFile.download_url && (
                                            <a
                                                href={backFile.download_url}
                                                download
                                                className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded-full hover:bg-primary-light transition-colors cursor-pointer"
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
                                        className="mt-2 w-full h-32 object-contain rounded-lg border border-neutral-100"
                                    />
                                )}
                                {backFile.isPdf && !backFile.id && (
                                    <div className="mt-2 w-full h-32 flex items-center justify-center bg-neutral-50 rounded-lg border border-neutral-100">
                                        <div className="text-center">
                                            <MdOutlineFileUpload size={32} className="text-neutral-600 mx-auto mb-2" />
                                            <p className="text-xs text-neutral-700">PDF carregado</p>
                                        </div>
                                    </div>
                                )}
                                
                                {backFile && (
                                    <button
                                        type="button"
                                        onClick={() => removeFile('back')}
                                        data-replace-file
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
                                        : 'border-neutral-200 hover:border-primary'
                                } ${isUploadingBack ? 'opacity-50 pointer-events-none' : ''}`}
                            >
                                <input {...getInputPropsBack()} />
                                <div className="flex flex-col items-center justify-center gap-2">
                                    <MdOutlineFileUpload
                                        size={32}
                                        className={isDragActiveBack ? 'text-primary' : 'text-neutral-600'}
                                    />
                                    <p className="text-xs text-center text-neutral-700">
                                        {isDragActiveBack
                                            ? 'Solte o ficheiro aqui'
                                            : 'Clique ou arraste para carregar'}
                                    </p>
                                    <p className="text-xs text-neutral-600">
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
                <div ref={singleSlotRef} className="flex flex-col gap-2">
                    <label className="text-xs font-semibold text-neutral-800 uppercase">
                        Documento
                    </label>
                    {!singleFile && purgedFront && purgedLine(purgedFront)}
                    {slotError('single')}
                    {singleFile ? (
                        <div className="relative border border-green-300 bg-green-50 rounded-lg p-3">
                            <div className="flex items-center justify-between mb-2">
                                <div className="flex items-center gap-2 flex-1 min-w-0">
                                    <MdCheckCircle className="text-green-600 flex-shrink-0" size={20} />
                                    <div className="flex flex-col min-w-0 flex-1">
                                        <span className="text-xs font-medium text-neutral-900 truncate">
                                            {singleFile.name}
                                        </span>
                                        <span className="text-xs text-neutral-600">
                                            {formatFileSize(singleFile.size)}
                                        </span>
                                            {singleFile.tag && <span className="text-xs font-semibold text-neutral-800" data-testid="cc-file-tag">{singleFile.tag}</span>}
                                    </div>
                                </div>
                            </div>

                            {singleFile.id && (singleFile.view_url || singleFile.download_url) && (
                                <div className="flex flex-col gap-2 mb-2">
                                    {singleFile.view_url && (
                                        <a
                                            href={singleFile.view_url}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded-lg hover:bg-primary-light transition-colors cursor-pointer"
                                        >
                                            <MdVisibility size={14} />
                                            Ver
                                        </a>
                                    )}
                                    {singleFile.download_url && (
                                        <a
                                            href={singleFile.download_url}
                                            download
                                            className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded-lg hover:bg-primary-light transition-colors cursor-pointer"
                                        >
                                            <MdDownload size={14} />
                                            Descarregar
                                        </a>
                                    )}
                                </div>
                            )}

                            {singleFile.preview && !singleFile.isPdf && (
                                <img
                                    src={singleFile.preview}
                                    alt="Preview"
                                    className="mt-2 w-full h-32 object-contain rounded-lg border border-neutral-100"
                                />
                            )}
                            {singleFile.isPdf && !singleFile.id && (
                                <div className="mt-2 w-full h-32 flex items-center justify-center bg-neutral-50 rounded-lg border border-neutral-100">
                                    <div className="text-center">
                                        <MdOutlineFileUpload size={32} className="text-neutral-600 mx-auto mb-2" />
                                        <p className="text-xs text-neutral-700">PDF carregado</p>
                                    </div>
                                </div>
                            )}
                            
                            {singleFile && (
                                <button
                                    type="button"
                                    onClick={() => removeFile('single')}
                                    data-replace-file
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
                                    : 'border-neutral-200 hover:border-primary'
                            } ${isUploadingSingle ? 'opacity-50 pointer-events-none' : ''}`}
                        >
                            <input {...getInputPropsSingle()} />
                            <div className="flex flex-col items-center justify-center gap-2">
                                <MdOutlineFileUpload
                                    size={32}
                                    className={isDragActiveSingle ? 'text-primary' : 'text-neutral-600'}
                                />
                                <p className="text-xs text-center text-neutral-700">
                                    {isDragActiveSingle
                                        ? 'Solte o ficheiro aqui'
                                        : 'Clique ou arraste para carregar'}
                                </p>
                                <p className="text-xs text-neutral-600">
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
        <div className={embedded ? "flex flex-col gap-4" : "flex flex-col gap-4 p-4 border border-neutral-100 rounded-lg"}>
            {!embedded && (
                <div className="flex items-center gap-2 flex-wrap">
                    <span className="text-primary uppercase font-bold text-sm">
                        {titularName}
                    </span>
                    <span className="text-xs text-neutral-600">
                        (Documento de Identificação)
                    </span>
                </div>
            )}

            {/* Document Type Selector - Only show if documentType prop not provided */}
            {!initialDocumentType && (
                <div className="flex flex-col gap-2">
                    <label className="text-xs font-semibold text-neutral-800 uppercase">
                        Tipo de Documento
                    </label>
                    <select
                        value={documentType}
                        onChange={(e) => {
                            // Guard: never change type while files exist (selector is
                            // disabled in that case, but keep this defensive).
                            if (typeLocked) return;
                            setDocumentType(e.target.value);
                            onDocumentTypeChange?.(e.target.value);
                            setFrontFile(null);
                            setBackFile(null);
                            setSingleFile(null);
                        }}
                        className={cn(fieldClass(), "pr-10")}
                        disabled={typeLocked} // Lock while any file is uploaded or uploading — remove first to switch type
                    >
                        {documentTypes.map((type) => (
                            <option key={type.value} value={type.value}>
                                {type.label}
                            </option>
                        ))}
                    </select>
                    {typeLocked && (
                        <p className="text-xs text-amber-600 flex items-start gap-1">
                            <MdError className="flex-shrink-0 mt-0.5" size={13} />
                            <span>{hasAnyUpload
                                ? 'Para mudar o tipo de documento, remove primeiro o(s) ficheiro(s) carregado(s).'
                                : 'Aguarde que o carregamento termine para mudar o tipo de documento.'}</span>
                        </p>
                    )}
                </div>
            )}
            
            {/* LF-101110: a sub-heading naming the document (one box holding two documents) */}
            {heading && (
                <div className="flex flex-col gap-1">
                    <h3 className="text-sm font-bold text-neutral-900">{heading}</h3>
                    {headingNote && <p className="text-xs text-neutral-700">{headingNote}</p>}
                </div>
            )}

            {/* Show document type label when provided via prop */}
            {initialDocumentType && !heading && (
                <div className="flex flex-col gap-1">
                    <span className="text-xs font-semibold text-neutral-800 uppercase">
                        Tipo de Documento
                    </span>
                    <span className="text-sm text-neutral-700">
                        {documentTypes.find(dt => dt.value === documentType)?.label || 'Cartão de Cidadão'}
                    </span>
                </div>
            )}

            {renderUploadArea()}

            {children}
        </div>
    );
}
