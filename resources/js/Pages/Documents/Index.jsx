import React, { useState } from "react";
import { Head, Link, router } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SearchableUserSelect from "@/Components/SearchableUserSelect";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

export default function DocumentsIndex({ auth, documents, users, pagination = null, filters = {} }) {
    const [previewDoc, setPreviewDoc] = useState(null);
    // LF-100575: an <img> cannot show the server's sentence for a missing or
    // unreadable file, so a failed image preview says it here instead.
    const [failedPreviewId, setFailedPreviewId] = useState(null);

    const isPreviewable = (doc) => {
        const ext = doc.path?.split('.').pop()?.toLowerCase() || '';
        return ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'].includes(ext);
    };

    const isPdfFile = (doc) => {
        const ext = doc.path?.split('.').pop()?.toLowerCase() || '';
        return ext === 'pdf';
    };
    const formatDate = (dateString) => {
        if (!dateString) return "N/A";
        try {
            return new Date(dateString).toLocaleDateString("pt-PT", {
                day: "2-digit",
                month: "2-digit",
                year: "numeric",
                hour: "2-digit",
                minute: "2-digit",
            });
        } catch {
            return dateString;
        }
    };

    const formatFileSize = (bytes) => {
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
    };

    const handleDelete = (id, name) => {
        if (confirm(`Tem certeza que deseja eliminar o documento "${name}"?`)) {
            router.delete(route("documents.destroy", id));
        }
    };

    const [filterUserId, setFilterUserId] = React.useState(filters.user_id ?? "");
    // LF-100369 G8 — pesquisa por nome (no servidor, paginada a 25).
    const [search, setSearch] = React.useState(filters.q ?? "");

    const reload = (params) => {
        router.get(route("documents.manage"), params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const handleFilterChange = (userId) => {
        setFilterUserId(userId);
        reload({ user_id: userId || null, q: search || null });
    };

    const submitSearch = (e) => {
        e.preventDefault();
        reload({ user_id: filterUserId || null, q: search.trim() || null });
    };

    const userOptions = [
        { id: "", name: "Todos os utilizadores" },
        ...users.map((user) => ({ id: user.id, name: user.name })),
    ];

    return (
        <>
            <Head title="Gerir Documentos" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Gerir Documentos
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-7xl mx-auto sm:px-6 lg:px-8 px-4">
                        <div className="mb-6 flex flex-col gap-4">
                            <h1 className="uppercase font-black text-3xl sm:text-4xl lg:text-5xl text-primary">Documentos</h1>
                            <div className="flex flex-col sm:flex-row gap-4 items-stretch sm:items-end">
                                <div className="w-full sm:w-64 flex-shrink-0">
                                    <SearchableUserSelect
                                        title="Filtrar por utilizador"
                                        options={userOptions}
                                        value={filterUserId}
                                        onChange={handleFilterChange}
                                        placeholder="Todos os utilizadores"
                                        optional
                                    />
                                </div>
                                <form onSubmit={submitSearch} role="search" className="flex w-full sm:w-80 gap-2">
                                    <label htmlFor="documents-search" className="sr-only">Procurar documentos por nome</label>
                                    <input
                                        id="documents-search"
                                        type="search"
                                        value={search}
                                        onChange={(e) => setSearch(e.target.value)}
                                        placeholder="Procurar por nome…"
                                        className={cn(fieldClass(), "flex-1 min-w-0")}
                                    />
                                    <Button variant="dark" type="submit">
                                        Procurar
                                    </Button>
                                </form>
                                <Link href={route("documents.create")} className="w-full sm:w-auto">
                                    <PrimaryButton className="w-full sm:w-auto">Criar Novo Documento</PrimaryButton>
                                </Link>
                            </div>
                        </div>

                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <div className="p-4 sm:p-6">
                                {documents && documents.length > 0 ? (
                                    <div className="space-y-4">
                                        {documents.map((item) => (
                                            <div
                                                key={item.id}
                                                className="border-2 border-neutral-100 rounded-lg p-3 sm:p-4 hover:border-primary transition-colors"
                                            >
                                                <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-3 sm:gap-4">
                                                    <div className="flex-1 min-w-0">
                                                        <div className="flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-3 mb-2">
                                                            <h3 className="font-bold text-base sm:text-lg text-primary break-words">
                                                                {item.name}
                                                            </h3>
                                                            <span
                                                                className={`px-2 py-1 rounded-lg text-xs font-semibold whitespace-nowrap ${
                                                                    item.is_public
                                                                        ? "bg-green-100 text-green-800"
                                                                        : "bg-blue-100 text-blue-800"
                                                                }`}
                                                            >
                                                                {item.is_public ? "Público" : "Privado"}
                                                            </span>
                                                        </div>
                                                        <div className="flex flex-col sm:flex-row sm:flex-wrap gap-2 sm:gap-4 text-xs text-neutral-600">
                                                            {item.creator && (
                                                                <span className="break-words">Criado por: {item.creator}</span>
                                                            )}
                                                            {item.assigned_role && (
                                                                <span className="px-2 py-0.5 bg-purple-100 text-purple-800 rounded-lg whitespace-nowrap">
                                                                    Função: {item.assigned_role}
                                                                </span>
                                                            )}
                                                            {item.assigned_users && item.assigned_users.length > 0 && (
                                                                <span className="break-words">
                                                                    Atribuído a: {item.assigned_users.map(u => u.name).join(", ")}
                                                                </span>
                                                            )}
                                                            <span className="whitespace-nowrap">Tamanho: {formatFileSize(item.size)}</span>
                                                            <span className="whitespace-nowrap">Criado em: {formatDate(item.created_at)}</span>
                                                        </div>
                                                    </div>
                                                    <div className="flex flex-col sm:flex-row gap-2 flex-shrink-0 w-full sm:w-auto">
                                                        {isPreviewable(item) && (
                                                            <button
                                                                onClick={() => { setFailedPreviewId(null); setPreviewDoc(item); }}
                                                                className="bg-neutral-500 hover:bg-neutral-700 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm w-full sm:w-auto"
                                                            >
                                                                Pré-visualizar
                                                            </button>
                                                        )}
                                                        <a
                                                            href={route('documents.download', item.id)}
                                                            className="bg-green-500 hover:bg-green-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm w-full sm:w-auto"
                                                        >
                                                            Download
                                                        </a>
                                                        <Link
                                                            href={route("documents.edit", item.id)}
                                                            className="bg-accent text-accent-foreground px-4 py-2 rounded-full font-bold transition-colors text-center text-sm w-full sm:w-auto"
                                                        >
                                                            Editar
                                                        </Link>
                                                        <Button variant="danger" className="w-full sm:w-auto"
                                                            onClick={() => handleDelete(item.id, item.name)}
                                                        >
                                                            Eliminar
                                                        </Button>
                                                    </div>
                                                </div>
                                            </div>
                                        ))}
                                        {pagination && pagination.last_page > 1 && (
                                            <nav aria-label="Páginas de documentos" className="flex items-center justify-between gap-4 pt-4">
                                                {pagination.prev_url ? (
                                                    <Link href={pagination.prev_url} preserveScroll className="rounded-full border border-neutral-500 px-4 py-2 font-semibold text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-accent">Anterior</Link>
                                                ) : <span />}
                                                <span className="text-sm text-neutral-700">
                                                    Página {pagination.current_page} de {pagination.last_page} · {pagination.total} documentos
                                                </span>
                                                {pagination.next_url ? (
                                                    <Link href={pagination.next_url} preserveScroll className="rounded-full border border-neutral-500 px-4 py-2 font-semibold text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-accent">Seguinte</Link>
                                                ) : <span />}
                                            </nav>
                                        )}
                                    </div>
                                ) : filters.q ? (
                                    <p role="status" className="text-center py-12 text-neutral-700 text-lg">
                                        Nenhum documento com «{filters.q}» no nome.
                                    </p>
                                ) : (
                                    <div className="text-center py-12">
                                        <p className="text-neutral-600 text-lg">
                                            Ainda não há documentos criados.
                                        </p>
                                        <PrimaryButton href={route("documents.create")} className="mt-4 inline-block">Criar Primeiro Documento</PrimaryButton>
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                </div>

                {/* Preview Modal */}
                <Modal show={!!previewDoc} onClose={() => setPreviewDoc(null)} maxWidth="2xl">
                    {previewDoc && (
                        <div className="p-6">
                            <div className="flex justify-between items-center mb-4">
                                <h3 className="text-lg font-semibold text-neutral-900">{previewDoc.name}</h3>
                                <button
                                    onClick={() => setPreviewDoc(null)}
                                    className="text-neutral-600 hover:text-neutral-700"
                                >
                                    <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" />
                                    </svg>
                                </button>
                            </div>
                            <div className="flex justify-center">
                                {isPdfFile(previewDoc) ? (
                                    <iframe
                                        src={route('documents.view', previewDoc.id)}
                                        className="w-full h-[70vh] border rounded-lg"
                                        title={previewDoc.name}
                                    />
                                ) : failedPreviewId === previewDoc.id ? (
                                    <p className="py-12 text-center text-sm text-neutral-600">
                                        Não foi possível mostrar este ficheiro. Contacte o suporte.
                                    </p>
                                ) : (
                                    <img
                                        src={route('documents.view', previewDoc.id)}
                                        alt={previewDoc.name}
                                        onError={() => setFailedPreviewId(previewDoc.id)}
                                        className="max-w-full max-h-[70vh] object-contain rounded-lg"
                                    />
                                )}
                            </div>
                            <div className="mt-4 flex justify-end gap-2">
                                <a
                                    href={route('documents.download', previewDoc.id)}
                                    className="bg-green-500 hover:bg-green-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                >
                                    Download
                                </a>
                                <button
                                    onClick={() => setPreviewDoc(null)}
                                    className="bg-neutral-500 hover:bg-neutral-700 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                >
                                    Fechar
                                </button>
                            </div>
                        </div>
                    )}
                </Modal>
            </AuthenticatedLayout>
        </>
    );
}

