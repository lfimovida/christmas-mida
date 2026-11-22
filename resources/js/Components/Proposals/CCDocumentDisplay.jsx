import { useState, useRef } from 'react';
import { MdLock, MdVisibility, MdDownload, MdDelete, MdCheckCircle, MdOutlineFileUpload } from 'react-icons/md';
import { FaSpinner } from 'react-icons/fa';
import { router } from '@inertiajs/react';
import { handleToast } from '@/Components/toast';
import { maybeCompressImage } from '@/lib/compressImage';
import DeleteConfirmationDialog from '@/Components/DeleteConfirmationDialog';

const IDENTITY_TYPE_LABELS = {
    cc: 'Cartão de Cidadão',
    passport: 'Passaporte',
    titulo_residencia: 'Título de Residência',
    other: 'Outro Documento',
};

export default function CCDocumentDisplay({
    documents = [],
    titularName,
    titularType,
    titularId = null,
    canDelete = false,
    canUpload = false,
    proposalId = null,
    identityDocumentType = null, // Type chosen for the titular, used when no document carries one
    addedCcDocuments = [], // LF-101110: a CC added next to a non-CC document (insurance review); the credit page passes none
}) {
    const [isDeleting, setIsDeleting] = useState({});
    const [isUploading, setIsUploading] = useState({});
    const [deleteTarget, setDeleteTarget] = useState(null);
    const frontInputRef = useRef(null);
    const backInputRef = useRef(null);
    const singleInputRef = useRef(null);
    const inputRefs = { front: frontInputRef, back: backInputRef, single: singleInputRef };

    // The identity document type the consultant chose for this titular drives the
    // layout: Cartão de Cidadão has two sides (frente/verso); every other type
    // (passaporte, título de residência, outro) is a single document. Legacy docs
    // predate identity_document_type → treat null as CC.
    const idType = documents.find(d => d.identity_document_type)?.identity_document_type
        || identityDocumentType
        || 'cc';
    const typeLabel = IDENTITY_TYPE_LABELS[idType] || 'Documento de Identificação';
    const isTwoSided = idType === 'cc';

    const sideOf = (d) => d.document_side || d.cc_side;
    const frontDoc = documents.find(d => sideOf(d) === 'front');
    const backDoc = documents.find(d => sideOf(d) === 'back');
    const singleDoc = documents.find(d => sideOf(d) === 'single')
        || (!isTwoSided ? documents.find(d => !['front', 'back'].includes(sideOf(d))) : null);

    // Identity documents the client uploaded through the public docs link don't
    // carry a front/back side, so they don't fit the slots above. Surface them
    // here as extra items (view-only) so the CC the client sent is visible in
    // this section too — kept in sync with the "Documentos pedidos" CC slot.
    // LF-101110: with a CC added, the box holds two documents, each under its own sub-heading.
    const hasAddedCc = addedCcDocuments.length > 0;
    const addedFront = addedCcDocuments.find(d => sideOf(d) === 'front');
    const addedBack = addedCcDocuments.find(d => sideOf(d) === 'back');

    const slotted = new Set([frontDoc, backDoc, singleDoc].filter(Boolean).map(d => d.id));
    const extraDocs = documents.filter(d => !slotted.has(d.id));

    const handleDeleteConfirm = () => {
        if (!deleteTarget) return;

        const documentId = deleteTarget.id;
        setIsDeleting(prev => ({ ...prev, [documentId]: true }));

        router.delete(route('proposals.cc-documents.delete', { documentId }), {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({
                    message: 'Documento eliminado com sucesso',
                    type: 'success',
                });
                setDeleteTarget(null);
            },
            onError: () => {
                handleToast({
                    message: 'Erro ao eliminar documento',
                    type: 'error',
                });
            },
            onFinish: () => {
                setIsDeleting(prev => {
                    const updated = { ...prev };
                    delete updated[documentId];
                    return updated;
                });
            },
        });
    };

    const handleUpload = async (file, side) => {
        if (!file || !proposalId || !titularId) return;

        setIsUploading(prev => ({ ...prev, [side]: true }));

        try {
            const compressedFile = await maybeCompressImage(file);

            const formData = new FormData();
            formData.append('file', compressedFile);
            formData.append('titular_type', titularType);
            formData.append('titular_id', titularId);
            formData.append('document_type', idType);
            formData.append('side', side);

            router.post(route('proposals.cc-documents.upload', { proposalId }), formData, {
                preserveScroll: true,
                forceFormData: true,
                onSuccess: () => {
                    handleToast({
                        message: 'Documento carregado com sucesso',
                        type: 'success',
                    });
                },
                onError: () => {
                    handleToast({
                        message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
                        type: 'error',
                    });
                },
                onFinish: () => {
                    setIsUploading(prev => ({ ...prev, [side]: false }));
                },
            });
        } catch {
            handleToast({ message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.', type: 'error' });
            setIsUploading(prev => ({ ...prev, [side]: false }));
        }
    };

    const formatFileSize = (bytes) => {
        if (!bytes) return '';
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(2) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
    };

    const UploadButton = ({ side, label }) => (
        <div>
            <input
                ref={inputRefs[side]}
                type="file"
                accept=".pdf,.jpg,.jpeg,.png"
                className="hidden"
                onChange={(e) => {
                    if (e.target.files[0]) handleUpload(e.target.files[0], side);
                    e.target.value = '';
                }}
            />
            <button
                onClick={() => inputRefs[side].current?.click()}
                disabled={isUploading[side]}
                className="flex items-center gap-1.5 text-xs text-primary hover:text-primary-dark px-3 py-2 rounded-lg border border-dashed border-neutral-200 hover:border-primary hover:bg-primary-light transition w-full justify-center disabled:opacity-50"
            >
                {isUploading[side] ? (
                    <>
                        <FaSpinner className="animate-spin" size={14} />
                        A carregar...
                    </>
                ) : (
                    <>
                        <MdOutlineFileUpload size={16} />
                        {label}
                    </>
                )}
            </button>
        </div>
    );

    const renderSlot = (doc, side, label, uploadLabel) => (
        <div className="border border-neutral-100 rounded-lg p-3 bg-white">
            <div className="flex items-center justify-between mb-2">
                <span className="text-xs font-semibold text-neutral-800 uppercase">{label}</span>
                {doc && <MdCheckCircle className="text-green-600" size={16} />}
            </div>
            {doc ? (
                <div className="space-y-2">
                    <div className="flex items-center justify-between">
                        <span className="text-xs text-neutral-700 truncate flex-1">{doc.name}</span>
                        <span className="text-xs text-neutral-600 ml-2">{formatFileSize(doc.size)}</span>
                    </div>
                    <div className="flex flex-col gap-2">
                        {doc.is_mock ? (
                            <div className="flex items-center gap-1 text-xs text-neutral-600 px-2 py-1">
                                <span>Documento de Treino</span>
                            </div>
                        ) : doc.purged ? (
                            <div
                                className="flex items-center gap-1 text-xs text-neutral-600 italic px-2 py-1"
                                title="Documento removido após retirada de consentimento RGPD"
                            >
                                <span>🗑️</span>
                                <span>Documento removido (RGPD)</span>
                            </div>
                        ) : (
                            <>
                                <a
                                    href={doc.is_slot_upload ? route('documents.view', doc.id) : route('documents.cc.view', { id: doc.id })}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded-full hover:bg-primary-light transition cursor-pointer"
                                >
                                    <MdVisibility size={14} />
                                    Ver
                                </a>
                                <a
                                    href={doc.is_slot_upload ? route('documents.download', doc.id) : route('documents.cc.download', { id: doc.id })}
                                    download
                                    className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded-full hover:bg-primary-light transition cursor-pointer"
                                >
                                    <MdDownload size={14} />
                                    Descarregar
                                </a>
                            </>
                        )}
                        {canDelete && !doc.purged && !doc.is_slot_upload && (
                            <button
                                onClick={() => setDeleteTarget({ id: doc.id, label })}
                                disabled={isDeleting[doc.id]}
                                className="flex items-center gap-1 text-xs text-red-600 hover:text-red-700 px-2 py-1 rounded-full hover:bg-red-50 transition disabled:opacity-50"
                            >
                                <MdDelete size={14} />
                                {isDeleting[doc.id] ? 'A eliminar...' : 'Eliminar'}
                            </button>
                        )}
                    </div>
                </div>
            ) : canUpload && proposalId && titularId ? (
                <UploadButton side={side} label={uploadLabel} />
            ) : (
                <p className="text-xs text-neutral-600">Não carregado</p>
            )}
        </div>
    );

    if (documents.length === 0) {
        return (
            <div className="p-4 border border-neutral-100 rounded-lg bg-neutral-50">
                <div className="flex items-center gap-2 mb-3">
                    <span className="text-sm font-semibold text-neutral-800">{titularName}</span>
                    <span className="text-xs text-neutral-600">({typeLabel})</span>
                </div>
                {canUpload && proposalId && titularId ? (
                    isTwoSided ? (
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                            <div className="border border-neutral-100 rounded-lg p-3 bg-white">
                                <span className="text-xs font-semibold text-neutral-800 uppercase block mb-2">Frente do CC</span>
                                <UploadButton side="front" label="Carregar frente" />
                            </div>
                            <div className="border border-neutral-100 rounded-lg p-3 bg-white">
                                <span className="text-xs font-semibold text-neutral-800 uppercase block mb-2">Verso do CC</span>
                                <UploadButton side="back" label="Carregar verso" />
                            </div>
                        </div>
                    ) : (
                        <div className="border border-neutral-100 rounded-lg p-3 bg-white">
                            <span className="text-xs font-semibold text-neutral-800 uppercase block mb-2">{typeLabel}</span>
                            <UploadButton side="single" label="Carregar documento" />
                        </div>
                    )
                ) : (
                    <p className="text-xs text-neutral-600">Nenhum documento carregado</p>
                )}
            </div>
        );
    }

    return (
        <div className="p-4 border border-yellow-300 bg-yellow-50 rounded-lg">
            <div className="flex items-center gap-2 mb-3">
                <MdLock className="text-yellow-600" size={18} />
                <span className="text-sm font-semibold text-neutral-900">{titularName}</span>
                <span className="text-xs text-neutral-700">({hasAddedCc ? 'Documento Sensível' : `${typeLabel} - Documento Sensível`})</span>
            </div>

            {hasAddedCc && <h3 className="text-sm font-bold text-neutral-900 mb-2">{typeLabel}</h3>}

            {isTwoSided ? (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                    {renderSlot(frontDoc, 'front', 'Frente do CC', 'Carregar frente')}
                    {renderSlot(backDoc, 'back', 'Verso do CC', 'Carregar verso')}
                </div>
            ) : (
                <div className="grid grid-cols-1">
                    {renderSlot(singleDoc, 'single', hasAddedCc ? 'Documento' : typeLabel, 'Carregar documento')}
                </div>
            )}

            {hasAddedCc && (
                <div className="mt-3 border-t border-yellow-200 pt-3" data-testid="cc-added-next-to-document">
                    <h3 className="text-sm font-bold text-neutral-900 mb-2">Cartão de Cidadão (adicionado)</h3>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                        {renderSlot(addedFront, 'front', 'Frente do CC', 'Carregar frente')}
                        {renderSlot(addedBack, 'back', 'Verso do CC', 'Carregar verso')}
                    </div>
                </div>
            )}

            {extraDocs.length > 0 && (
                <div className="mt-3 border-t border-yellow-200 pt-3">
                    <span className="text-xs font-semibold text-neutral-800 uppercase block mb-2">
                        Cartão de Cidadão enviado pelo cliente
                    </span>
                    <div className="flex flex-col gap-2">
                        {extraDocs.map(doc => (
                            <div key={doc.id} className="flex items-center justify-between gap-2 bg-white border border-neutral-100 rounded-lg px-3 py-2">
                                <span className="text-sm text-neutral-900 truncate" title={doc.name}>{doc.name}</span>
                                {doc.purged ? (
                                    <span className="text-xs text-neutral-600 italic flex items-center gap-1"><span>🗑️</span> Removido (RGPD)</span>
                                ) : (
                                    <a
                                        href={route('documents.view', doc.id)}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded-full hover:bg-primary-light transition cursor-pointer"
                                    >
                                        <MdVisibility size={14} />
                                        Ver
                                    </a>
                                )}
                            </div>
                        ))}
                    </div>
                </div>
            )}

            <DeleteConfirmationDialog
                isOpen={!!deleteTarget}
                onClose={() => setDeleteTarget(null)}
                onConfirm={handleDeleteConfirm}
                title="Eliminar Documento"
                description={`Tem a certeza que deseja eliminar "${deleteTarget?.label}" de ${titularName}? Esta ação não pode ser desfeita.`}
                confirmText="Eliminar"
                loading={deleteTarget ? !!isDeleting[deleteTarget.id] : false}
            />
        </div>
    );
}
