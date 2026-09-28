import React, { useEffect, useRef, useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, router, usePage } from "@inertiajs/react";
import { handleToast } from "@/Components/toast";
import { UploadCloud, FileText, Trash2, ExternalLink } from "lucide-react";

const STATUS_META = {
    finalizado: { label: "Finalizado", badge: "bg-green-100 text-green-800" },
    pendente: { label: "Pendente", badge: "bg-yellow-100 text-yellow-800" },
    rejeitado: { label: "Rejeitado", badge: "bg-red-100 text-red-800" },
};

function formatSize(bytes) {
    if (!bytes) return "";
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(0)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function formatDate(iso) {
    if (!iso) return "—";
    return new Date(iso).toLocaleString("pt-PT");
}

export default function ConsultantContractShow({ consultant, contract, statuses = [] }) {
    const { auth, flash } = usePage().props;
    const [file, setFile] = useState(null);
    const [uploading, setUploading] = useState(false);
    const [error, setError] = useState("");
    const inputRef = useRef(null);

    useEffect(() => {
        if (flash?.success) handleToast({ message: flash.success, type: "success" });
        if (flash?.error) handleToast({ message: flash.error, type: "error" });
    }, [flash]);

    const submit = (e) => {
        e.preventDefault();
        if (!file) {
            setError("Escolha um ficheiro para carregar.");
            return;
        }
        setUploading(true);
        setError("");
        router.post(
            route("consultant-contracts.store", consultant.id),
            { file },
            {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: () => {
                    setFile(null);
                    if (inputRef.current) inputRef.current.value = "";
                },
                onError: (errors) => setError(errors.file || "Erro ao carregar o ficheiro."),
                onFinish: () => setUploading(false),
            }
        );
    };

    const changeStatus = (status) => {
        router.patch(route("consultant-contracts.status", consultant.id), { status }, { preserveScroll: true });
    };

    const removeContract = () => {
        router.delete(route("consultant-contracts.destroy", consultant.id), { preserveScroll: true });
    };

    const meta = STATUS_META[contract?.status] || {};

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Contrato — ${consultant.name}`} />

            <div className="max-w-3xl mx-auto py-8 px-4">
                <div className="flex items-center gap-4 mb-6">
                    <Link
                        href={route("consultant-contracts.index")}
                        className="text-accent-ink hover:text-accent-ink/80 text-sm font-medium"
                    >
                        &larr; Voltar
                    </Link>
                    <h1 className="text-2xl font-bold text-accent-ink truncate">{consultant.name}</h1>
                    <span className={`ml-auto px-3 py-1 rounded-full text-sm font-semibold ${meta.badge || "bg-neutral-50 text-neutral-800"}`}>
                        {meta.label || contract?.status}
                    </span>
                </div>

                {consultant.email && (
                    <p className="text-sm text-neutral-600 mb-6">{consultant.email}</p>
                )}

                {/* Current contract */}
                <div className="bg-white rounded-2xl shadow-sm p-6 mb-6">
                    <h2 className="text-lg font-semibold text-accent-ink mb-4">Contrato</h2>
                    {contract?.has_file ? (
                        <div className="flex items-center justify-between gap-4 flex-wrap">
                            <div className="flex items-center gap-3 min-w-0">
                                <div className="w-11 h-11 rounded-lg bg-primary-light flex items-center justify-center text-primary shrink-0">
                                    <FileText size={20} />
                                </div>
                                <div className="min-w-0">
                                    <p className="font-medium text-neutral-900 truncate">{contract.original_name || "Contrato"}</p>
                                    <p className="text-xs text-neutral-600">
                                        {formatSize(contract.size)} · Carregado em {formatDate(contract.uploaded_at)}
                                    </p>
                                </div>
                            </div>
                            <div className="flex items-center gap-2">
                                <a
                                    href={contract.view_url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-accent-ink border border-accent/40 rounded-lg hover:bg-accent/5"
                                >
                                    <ExternalLink size={16} /> Ver contrato
                                </a>
                                <button
                                    onClick={removeContract}
                                    className="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-red-600 border border-red-200 rounded-lg hover:bg-red-50"
                                >
                                    <Trash2 size={16} /> Remover
                                </button>
                            </div>
                        </div>
                    ) : (
                        <p className="text-sm text-neutral-600">Ainda não existe contrato carregado para este consultor.</p>
                    )}
                </div>

                {/* Upload */}
                <div className="bg-white rounded-2xl shadow-sm p-6 mb-6">
                    <h2 className="text-lg font-semibold text-accent-ink mb-1">
                        {contract?.has_file ? "Substituir contrato" : "Carregar contrato"}
                    </h2>
                    <p className="text-xs text-neutral-600 mb-4">
                        PDF ou imagem (JPG, PNG, WEBP), até 20&nbsp;MB. Ao carregar, o contrato fica marcado como <strong>Finalizado</strong>.
                    </p>
                    <form onSubmit={submit} className="space-y-4">
                        <label className="flex flex-col items-center justify-center gap-2 border-2 border-dashed border-neutral-200 rounded-2xl p-8 cursor-pointer hover:border-accent/50 transition text-center">
                            <UploadCloud size={28} className="text-neutral-600" />
                            <span className="text-sm text-neutral-700">
                                {file ? file.name : "Clique para escolher o ficheiro"}
                            </span>
                            <input
                                ref={inputRef}
                                type="file"
                                accept=".pdf,.jpg,.jpeg,.png,.webp"
                                className="hidden"
                                onChange={(e) => { setFile(e.target.files?.[0] || null); setError(""); }}
                            />
                        </label>
                        {error && <p className="text-sm text-red-600">{error}</p>}
                        <button
                            type="submit"
                            disabled={uploading || !file}
                            className="w-full sm:w-auto px-5 py-2.5 text-sm bg-accent text-accent-foreground rounded-lg hover:bg-accent/90 disabled:opacity-60"
                        >
                            {uploading ? "A carregar…" : "Guardar contrato"}
                        </button>
                    </form>
                </div>

                {/* State */}
                <div className="bg-white rounded-2xl shadow-sm p-6">
                    <h2 className="text-lg font-semibold text-accent-ink mb-4">Estado do contrato</h2>
                    <div className="flex flex-wrap gap-2">
                        {statuses.map((s) => {
                            const active = contract?.status === s;
                            const sm = STATUS_META[s] || {};
                            return (
                                <button
                                    key={s}
                                    onClick={() => changeStatus(s)}
                                    className={`px-4 py-2 rounded-full text-sm font-medium transition ${
                                        active
                                            ? "bg-accent text-accent-foreground"
                                            : "bg-white text-neutral-700 border border-neutral-100 hover:border-accent/40"
                                    }`}
                                >
                                    {sm.label || s}
                                </button>
                            );
                        })}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
