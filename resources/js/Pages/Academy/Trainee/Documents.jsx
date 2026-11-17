import React, { useMemo, useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import {
    FaArrowLeft,
    FaDownload,
    FaExternalLinkAlt,
    FaEye,
    FaFileAlt,
    FaFileExcel,
    FaFileImage,
    FaFilePdf,
    FaFileWord,
    FaFolder,
    FaSearch,
} from 'react-icons/fa';
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import { isWebUrl } from "@/Utils/webUrl";

/**
 * Área do Formando — "Documentos" (XD "Formando - Documentos"): sidebar de
 * Categorias (Formações / Formação de Diretor / Marketing / Carrosseis / …) e
 * grelha de documentos estilo pastas/ficheiros, reutilizando a biblioteca de
 * documentos da Academia.
 */

const fileIcon = (doc) => {
    const source = doc.path || doc.name || '';
    const ext = source.split('.').pop()?.toLowerCase() || '';
    if (!doc.path && doc.url) return <FaExternalLinkAlt className="w-7 h-7 text-white" />;
    switch (ext) {
        case 'pdf':
            return <FaFilePdf className="w-7 h-7 text-white" />;
        case 'jpg':
        case 'jpeg':
        case 'png':
        case 'gif':
        case 'webp':
            return <FaFileImage className="w-7 h-7 text-white" />;
        case 'doc':
        case 'docx':
            return <FaFileWord className="w-7 h-7 text-white" />;
        case 'xls':
        case 'xlsx':
        case 'csv':
            return <FaFileExcel className="w-7 h-7 text-white" />;
        default:
            return <FaFileAlt className="w-7 h-7 text-white" />;
    }
};

const fileKind = (doc) => {
    if (!doc.path && doc.url) return 'Link';
    const ext = (doc.path || doc.name || '').split('.').pop()?.toLowerCase() || '';
    if (['jpg', 'jpeg', 'png', 'gif', 'webp'].includes(ext)) return 'Img';
    if (ext === 'pdf') return 'Pdf';
    if (['doc', 'docx'].includes(ext)) return 'Doc';
    if (['xls', 'xlsx', 'csv'].includes(ext)) return 'Folha';
    return ext ? ext.toUpperCase() : 'Ficheiro';
};

// Ordem das categorias no XD; as restantes vêm a seguir.
const XD_ORDER = ['Formações', 'Formação de Diretor', 'Marketing', 'Carrosseis'];

export default function Documents({ auth, documents = [], categories = [] }) {
    const [selectedCategory, setSelectedCategory] = useState('');
    const [search, setSearch] = useState('');

    // Sidebar: categorias do XD primeiro, depois as outras que tenham documentos.
    const sidebarCategories = useMemo(() => {
        const withDocs = new Set(documents.map((d) => d.category).filter(Boolean));
        const rest = categories.filter((c) => !XD_ORDER.includes(c) && withDocs.has(c));
        return [...XD_ORDER, ...rest];
    }, [categories, documents]);

    const counts = useMemo(() => {
        const map = {};
        documents.forEach((d) => {
            const key = d.category || 'Sem categoria';
            map[key] = (map[key] || 0) + 1;
        });
        return map;
    }, [documents]);

    const filtered = useMemo(() => {
        return documents.filter((d) => {
            if (selectedCategory && (d.category || 'Sem categoria') !== selectedCategory) return false;
            if (search && !(d.name || '').toLowerCase().includes(search.toLowerCase())) return false;
            return true;
        });
    }, [documents, selectedCategory, search]);

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Documentos" />

            <div className="py-6 sm:py-10">
                <div className="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* LF-11 — navegação de regresso ao início do formando. */}
                    <Link
                        href={route('homepage')}
                        className="inline-flex items-center gap-2 mb-4 text-sm font-semibold text-neutral-600 hover:text-primary transition-colors"
                    >
                        <FaArrowLeft /> Voltar ao Início
                    </Link>
                    <div className="flex flex-col lg:flex-row gap-6 items-start">
                        {/* Sidebar de categorias */}
                        <aside className="w-full lg:w-64 shrink-0">
                            <h2 className="font-extrabold text-sm text-neutral-800 mb-3">Categorias</h2>
                            <div className="flex flex-row lg:flex-col flex-wrap gap-2">
                                <button
                                    type="button"
                                    onClick={() => setSelectedCategory('')}
                                    className={`flex items-center gap-2 rounded-full px-4 py-2.5 text-sm font-bold text-left transition-colors ${
                                        selectedCategory === ''
                                            ? 'bg-accent text-accent-foreground'
                                            : 'bg-white text-neutral-800 hover:bg-accent-light'
                                    }`}
                                >
                                    <FaFolder className="shrink-0" /> Todos
                                    <span className="ml-auto text-xs font-semibold opacity-70">{documents.length}</span>
                                </button>
                                {sidebarCategories.map((cat) => (
                                    <button
                                        key={cat}
                                        type="button"
                                        onClick={() => setSelectedCategory(cat)}
                                        className={`flex items-center gap-2 rounded-full px-4 py-2.5 text-sm font-bold text-left transition-colors ${
                                            selectedCategory === cat
                                                ? 'bg-accent text-accent-foreground'
                                                : 'bg-white text-neutral-800 hover:bg-accent-light'
                                        }`}
                                    >
                                        <FaFolder className="shrink-0" /> {cat}
                                        <span className="ml-auto text-xs font-semibold opacity-70">{counts[cat] || 0}</span>
                                    </button>
                                ))}
                            </div>
                        </aside>

                        {/* Grelha de documentos */}
                        <div className="flex-1 w-full min-w-0">
                            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-6">
                                <h1 className="font-black text-2xl sm:text-3xl lg:text-4xl text-primary">Documentos</h1>
                                <div className="relative">
                                    <input
                                        type="text"
                                        value={search}
                                        onChange={(e) => setSearch(e.target.value)}
                                        placeholder="Procura um documento…"
                                        className={cn(fieldClass(), "pl-4 pr-9 w-full sm:w-64")}
                                    />
                                    <FaSearch className="absolute right-3 top-1/2 -translate-y-1/2 text-accent-ink" />
                                </div>
                            </div>

                            <div className="bg-white rounded-2xl shadow-sm p-5 sm:p-6">
                                {filtered.length === 0 ? (
                                    <div className="text-center py-10">
                                        <p className="text-sm text-neutral-600 font-semibold mb-1">Nenhum documento encontrado</p>
                                        <p className="text-xs text-neutral-600">
                                            {selectedCategory
                                                ? `Ainda não há documentos na categoria "${selectedCategory}".`
                                                : 'Quando forem partilhados documentos contigo, eles aparecem aqui.'}
                                        </p>
                                    </div>
                                ) : (
                                    <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-5 gap-4">
                                        {filtered.map((doc) => {
                                            const isExternal = !doc.path && doc.url;
                                            // LF-100495 (auditoria #39): só http(s) vai direto para o href;
                                            // outro esquema passa pela rota do servidor, que o recusa.
                                            const viewHref = isExternal && isWebUrl(doc.url) ? doc.url : route('academy.trainee.documents.view', doc.id);
                                            return (
                                                <div
                                                    key={doc.id}
                                                    className="group rounded-2xl border border-neutral-100 p-4 flex flex-col items-center text-center hover:border-accent hover:shadow-lg transition-all"
                                                >
                                                    <div className="flex items-center justify-center h-16 w-16 rounded-2xl bg-accent mb-3">
                                                        {fileIcon(doc)}
                                                    </div>
                                                    <p className="text-sm font-bold text-neutral-900 line-clamp-2 break-words w-full mb-0.5">
                                                        {doc.name}
                                                    </p>
                                                    <p className="text-xs text-neutral-600 mb-3">{fileKind(doc)}</p>
                                                    <div className="mt-auto flex items-center gap-2">
                                                        <a
                                                            href={viewHref}
                                                            target="_blank"
                                                            rel="noopener noreferrer"
                                                            title="Ver"
                                                            className="flex items-center justify-center h-8 w-8 rounded-full bg-neutral-100 text-neutral-700 hover:bg-accent hover:text-accent-foreground transition-colors"
                                                        >
                                                            <FaEye className="h-3.5 w-3.5" />
                                                        </a>
                                                        {!isExternal && (
                                                            <a
                                                                href={route('academy.trainee.documents.download', doc.id)}
                                                                title="Descarregar"
                                                                className="flex items-center justify-center h-8 w-8 rounded-full bg-neutral-100 text-neutral-700 hover:bg-accent hover:text-accent-foreground transition-colors"
                                                            >
                                                                <FaDownload className="h-3.5 w-3.5" />
                                                            </a>
                                                        )}
                                                    </div>
                                                </div>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
