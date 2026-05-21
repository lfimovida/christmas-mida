import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head } from '@inertiajs/react';
import { FaFile, FaFilePdf, FaFileImage, FaFileWord, FaFileExcel, FaDownload, FaCalendarAlt, FaTag } from 'react-icons/fa';

export default function Documents({ auth, documents }) {
    const [filterCategory, setFilterCategory] = useState('');

    const isExternalLink = (doc) => {
        // If there's no path, it's an external link
        return !doc.path && doc.url && (doc.url.startsWith('http://') || doc.url.startsWith('https://'));
    };

    const formatFileSize = (bytes) => {
        if (!bytes) return '-';
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
    };

    const getFileIcon = (fileName) => {
        const ext = fileName?.split('.').pop()?.toLowerCase() || '';
        switch (ext) {
            case 'pdf':
                return <FaFilePdf className="w-5 h-5 text-red-600" />;
            case 'jpg':
            case 'jpeg':
            case 'png':
            case 'gif':
            case 'webp':
                return <FaFileImage className="w-5 h-5 text-blue-600" />;
            case 'doc':
            case 'docx':
                return <FaFileWord className="w-5 h-5 text-blue-700" />;
            case 'xls':
            case 'xlsx':
                return <FaFileExcel className="w-5 h-5 text-green-600" />;
            default:
                return <FaFile className="w-5 h-5 text-gray-600" />;
        }
    };

    const filteredDocuments = filterCategory
        ? documents.filter(doc => doc.category === filterCategory)
        : documents;

    // Allowed categories for Trainees - always show these in the filter
    const allowedCategories = [
        'Formações',
        'Acompanhamento',
        'Documento Orientador',
        'Diplomas'
    ];

    // Always show all allowed categories in the filter (even if no documents exist)
    const categories = allowedCategories;

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={<h2 className="font-semibold text-xl text-gray-800 leading-tight">Meus Documentos</h2>}
        >
            <Head title="Meus Documentos" />

            <div className="py-12">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                    {/* Filters - Always show for Trainees */}
                    <div className="mb-6 bg-white rounded-lg shadow-sm p-4">
                        <div className="flex items-center gap-4 flex-wrap">
                            <span className="text-sm font-medium text-gray-700">Filtrar por categoria:</span>
                            <button
                                onClick={() => setFilterCategory('')}
                                className={`px-3 py-1 rounded-full text-sm font-medium transition-colors ${
                                    !filterCategory
                                        ? 'bg-blue-100 text-blue-800'
                                        : 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                                }`}
                            >
                                Todas
                            </button>
                            {categories.map((category) => (
                                <button
                                    key={category}
                                    onClick={() => setFilterCategory(category)}
                                    className={`px-3 py-1 rounded-full text-sm font-medium transition-colors ${
                                        filterCategory === category
                                            ? 'bg-blue-100 text-blue-800'
                                            : 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                                    }`}
                                >
                                    {category}
                                </button>
                            ))}
                        </div>
                    </div>

                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        {filteredDocuments && filteredDocuments.length > 0 ? (
                            <>
                                {/* Desktop Table View */}
                                <div className="hidden md:block overflow-x-auto">
                                    <table className="min-w-full divide-y divide-gray-200">
                                        <thead className="bg-gray-50">
                                            <tr>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Documento</th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Categoria</th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Tamanho</th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Data</th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Ações</th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-gray-200">
                                            {filteredDocuments.map((doc) => (
                                                <tr key={doc.id} className="hover:bg-gray-50 transition-colors">
                                                    <td className="px-6 py-4 whitespace-nowrap">
                                                        <div className="flex items-center gap-3">
                                                            {getFileIcon(doc.name)}
                                                            <span className="font-medium text-gray-900">{doc.name}</span>
                                                        </div>
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap">
                                                        {doc.category ? (
                                                            <span className="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-blue-100 text-blue-800">
                                                                <FaTag className="w-3 h-3" />
                                                                {doc.category}
                                                            </span>
                                                        ) : (
                                                            <span className="text-gray-400">-</span>
                                                        )}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                        {isExternalLink(doc) ? (
                                                            <span className="px-2 py-1 bg-purple-100 text-purple-800 rounded text-xs">
                                                                Link Externo
                                                            </span>
                                                        ) : (
                                                            formatFileSize(doc.size)
                                                        )}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                        <div className="flex items-center gap-1">
                                                            <FaCalendarAlt className="w-3 h-3" />
                                                            {new Date(doc.created_at).toLocaleDateString('pt-PT')}
                                                        </div>
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap">
                                                        {isExternalLink(doc) ? (
                                                            <a
                                                                href={doc.url}
                                                                target="_blank"
                                                                rel="noopener noreferrer"
                                                                className="inline-flex items-center gap-2 px-3 py-1.5 text-sm font-medium text-purple-600 hover:text-purple-800 hover:bg-purple-50 rounded-md transition-colors"
                                                            >
                                                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                                                                </svg>
                                                                Abrir Link
                                                            </a>
                                                        ) : (
                                                            <a
                                                                href={route('academy.documents.download', doc.id)}
                                                                target="_blank"
                                                                rel="noopener noreferrer"
                                                                className="inline-flex items-center gap-2 px-3 py-1.5 text-sm font-medium text-blue-600 hover:text-blue-800 hover:bg-blue-50 rounded-md transition-colors"
                                                            >
                                                                <FaDownload className="w-4 h-4" />
                                                                Descarregar
                                                            </a>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>

                                {/* Mobile Card View */}
                                <div className="md:hidden space-y-4">
                                    {filteredDocuments.map((doc) => (
                                        <div key={doc.id} className="border border-gray-200 rounded-lg p-4 hover:bg-gray-50 transition-colors">
                                            <div className="flex items-start justify-between mb-3">
                                                <div className="flex items-center gap-3 flex-1 min-w-0">
                                                    {getFileIcon(doc.name)}
                                                    <div className="flex-1 min-w-0">
                                                        <h3 className="font-medium text-gray-900 truncate">{doc.name}</h3>
                                                        {doc.category && (
                                                            <span className="inline-flex items-center gap-1 mt-1 px-2 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800">
                                                                <FaTag className="w-2.5 h-2.5" />
                                                                {doc.category}
                                                            </span>
                                                        )}
                                                    </div>
                                                </div>
                                            </div>
                                            <div className="flex flex-wrap gap-4 text-sm text-gray-600 mb-3">
                                                <span className="flex items-center gap-1">
                                                    <FaCalendarAlt className="w-3 h-3" />
                                                    {new Date(doc.created_at).toLocaleDateString('pt-PT')}
                                                </span>
                                                {!isExternalLink(doc) && <span>{formatFileSize(doc.size)}</span>}
                                                {isExternalLink(doc) && (
                                                    <span className="px-2 py-0.5 bg-purple-100 text-purple-800 rounded text-xs">
                                                        Link Externo
                                                    </span>
                                                )}
                                            </div>
                                            {isExternalLink(doc) ? (
                                                <a
                                                    href={doc.url}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="inline-flex items-center gap-2 w-full justify-center px-4 py-2 text-sm font-medium text-purple-600 bg-purple-50 hover:bg-purple-100 rounded-md transition-colors"
                                                >
                                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                                                    </svg>
                                                    Abrir Link
                                                </a>
                                            ) : (
                                                <a
                                                    href={route('academy.documents.download', doc.id)}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="inline-flex items-center gap-2 w-full justify-center px-4 py-2 text-sm font-medium text-blue-600 bg-blue-50 hover:bg-blue-100 rounded-md transition-colors"
                                                >
                                                    <FaDownload className="w-4 h-4" />
                                                    Descarregar
                                                </a>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            </>
                        ) : (
                            <div className="text-center py-12">
                                <FaFile className="w-16 h-16 text-gray-300 mx-auto mb-4" />
                                <p className="text-gray-500 text-lg mb-2">
                                    {filterCategory ? 'Nenhum documento nesta categoria' : 'Nenhum documento disponível'}
                                </p>
                                <p className="text-gray-400 text-sm">
                                    {filterCategory
                                        ? 'Tente selecionar outra categoria ou remover o filtro.'
                                        : 'Os documentos atribuídos a si aparecerão aqui quando forem carregados.'}
                                </p>
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}




