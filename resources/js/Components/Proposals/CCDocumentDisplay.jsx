import { useState } from 'react';
import { MdLock, MdVisibility, MdDownload, MdDelete, MdCheckCircle } from 'react-icons/md';
import { router } from '@inertiajs/react';
import { handleToast } from '@/Components/toast';

export default function CCDocumentDisplay({ 
    documents = [], 
    titularName, 
    titularType,
    canDelete = false,
    proposalId = null 
}) {
    const [isDeleting, setIsDeleting] = useState({});

    // Group documents by side
    const frontDoc = documents.find(doc => doc.cc_side === 'front');
    const backDoc = documents.find(doc => doc.cc_side === 'back');

    const handleDelete = async (documentId) => {
        if (!confirm('Tem a certeza que deseja eliminar este documento?')) {
            return;
        }

        setIsDeleting(prev => ({ ...prev, [documentId]: true }));

        router.delete(route('proposals.cc-documents.delete', { documentId }), {
            preserveScroll: true,
            onSuccess: () => {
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
            onFinish: () => {
                setIsDeleting(prev => {
                    const updated = { ...prev };
                    delete updated[documentId];
                    return updated;
                });
            },
        });
    };

    const formatFileSize = (bytes) => {
        if (!bytes) return '';
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(2) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
    };

    if (documents.length === 0) {
        return (
            <div className="p-4 border border-gray-200 rounded-lg bg-gray-50">
                <div className="flex items-center gap-2 mb-2">
                    <span className="text-sm font-semibold text-gray-700">{titularName}</span>
                    <span className="text-xs text-gray-500">(Cartão de Cidadão)</span>
                </div>
                <p className="text-xs text-gray-500">Nenhum documento carregado</p>
            </div>
        );
    }

    return (
        <div className="p-4 border border-yellow-300 bg-yellow-50 rounded-lg">
            <div className="flex items-center gap-2 mb-3">
                <MdLock className="text-yellow-600" size={18} />
                <span className="text-sm font-semibold text-gray-800">{titularName}</span>
                <span className="text-xs text-gray-600">(Cartão de Cidadão - Documento Sensível)</span>
            </div>

            <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                {/* Front Document */}
                <div className="border border-gray-200 rounded-lg p-3 bg-white">
                    <div className="flex items-center justify-between mb-2">
                        <span className="text-xs font-semibold text-gray-700 uppercase">
                            Frente do CC
                        </span>
                        {frontDoc && (
                            <MdCheckCircle className="text-green-600" size={16} />
                        )}
                    </div>
                    {frontDoc ? (
                        <div className="space-y-2">
                            <div className="flex items-center justify-between">
                                <span className="text-xs text-gray-600 truncate flex-1">
                                    {frontDoc.name}
                                </span>
                                <span className="text-xs text-gray-400 ml-2">
                                    {formatFileSize(frontDoc.size)}
                                </span>
                            </div>
                            <div className="flex flex-col gap-2">
                                {frontDoc.is_mock ? (
                                    <div className="flex items-center gap-1 text-xs text-gray-500 px-2 py-1">
                                        <span>Documento de Treino</span>
                                    </div>
                                ) : (
                                    <>
                                        <a
                                            href={route('documents.cc.view', { id: frontDoc.id })}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded hover:bg-primary-light transition cursor-pointer"
                                        >
                                            <MdVisibility size={14} />
                                            Ver
                                        </a>
                                        <a
                                            href={route('documents.cc.download', { id: frontDoc.id })}
                                            download
                                            className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded hover:bg-primary-light transition cursor-pointer"
                                        >
                                            <MdDownload size={14} />
                                            Descarregar
                                        </a>
                                    </>
                                )}
                                {canDelete && (
                                    <button
                                        onClick={() => handleDelete(frontDoc.id)}
                                        disabled={isDeleting[frontDoc.id]}
                                        className="flex items-center gap-1 text-xs text-red-600 hover:text-red-700 px-2 py-1 rounded hover:bg-red-50 transition disabled:opacity-50"
                                    >
                                        <MdDelete size={14} />
                                        {isDeleting[frontDoc.id] ? 'A eliminar...' : 'Eliminar'}
                                    </button>
                                )}
                            </div>
                        </div>
                    ) : (
                        <p className="text-xs text-gray-400">Não carregado</p>
                    )}
                </div>

                {/* Back Document */}
                <div className="border border-gray-200 rounded-lg p-3 bg-white">
                    <div className="flex items-center justify-between mb-2">
                        <span className="text-xs font-semibold text-gray-700 uppercase">
                            Verso do CC
                        </span>
                        {backDoc && (
                            <MdCheckCircle className="text-green-600" size={16} />
                        )}
                    </div>
                    {backDoc ? (
                        <div className="space-y-2">
                            <div className="flex items-center justify-between">
                                <span className="text-xs text-gray-600 truncate flex-1">
                                    {backDoc.name}
                                </span>
                                <span className="text-xs text-gray-400 ml-2">
                                    {formatFileSize(backDoc.size)}
                                </span>
                            </div>
                            <div className="flex flex-col gap-2">
                                {backDoc.is_mock ? (
                                    <div className="flex items-center gap-1 text-xs text-gray-500 px-2 py-1">
                                        <span>Documento de Treino</span>
                                    </div>
                                ) : (
                                    <>
                                        <a
                                            href={route('documents.cc.view', { id: backDoc.id })}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded hover:bg-primary-light transition cursor-pointer"
                                        >
                                            <MdVisibility size={14} />
                                            Ver
                                        </a>
                                        <a
                                            href={route('documents.cc.download', { id: backDoc.id })}
                                            download
                                            className="flex items-center gap-1 text-xs text-primary hover:text-primary-dark px-2 py-1 rounded hover:bg-primary-light transition cursor-pointer"
                                        >
                                            <MdDownload size={14} />
                                            Descarregar
                                        </a>
                                    </>
                                )}
                                {canDelete && (
                                    <button
                                        onClick={() => handleDelete(backDoc.id)}
                                        disabled={isDeleting[backDoc.id]}
                                        className="flex items-center gap-1 text-xs text-red-600 hover:text-red-700 px-2 py-1 rounded hover:bg-red-50 transition disabled:opacity-50"
                                    >
                                        <MdDelete size={14} />
                                        {isDeleting[backDoc.id] ? 'A eliminar...' : 'Eliminar'}
                                    </button>
                                )}
                            </div>
                        </div>
                    ) : (
                        <p className="text-xs text-gray-400">Não carregado</p>
                    )}
                </div>
            </div>
        </div>
    );
}

