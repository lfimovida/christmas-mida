import React, { useEffect, useRef, useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, router, usePage } from "@inertiajs/react";
import { FileText, Search, ChevronRight } from "lucide-react";

const STATUS_META = {
    finalizado: { label: "Finalizados", badge: "bg-green-100 text-green-800" },
    pendente: { label: "Pendentes", badge: "bg-yellow-100 text-yellow-800" },
    rejeitado: { label: "Rejeitados", badge: "bg-red-100 text-red-800" },
};

export default function ConsultantContractsIndex({ consultants = [], counts = {}, filters = {}, statuses = [], roles = [] }) {
    const { auth } = usePage().props;
    const [nome, setNome] = useState(filters.nome || "");
    const estado = filters.estado || null;
    // LF-100291 — filtro por cargo (Consultores, DE, DDJ), vindo dos cartões «Por cargo».
    const cargo = filters.cargo || null;
    const firstRender = useRef(true);

    // Debounced name search — keeps the chosen state filter in the querystring.
    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        const handle = setTimeout(() => {
            router.get(
                route("consultant-contracts.index"),
                { ...(nome ? { nome } : {}), ...(estado ? { estado } : {}), ...(cargo ? { cargo } : {}) },
                { preserveState: true, preserveScroll: true, replace: true }
            );
        }, 350);
        return () => clearTimeout(handle);
    }, [nome]);

    const selectState = (value) => {
        router.get(
            route("consultant-contracts.index"),
            { ...(nome ? { nome } : {}), ...(value ? { estado: value } : {}), ...(cargo ? { cargo } : {}) },
            { preserveState: true, preserveScroll: true, replace: true }
        );
    };

    const selectRole = (value) => {
        router.get(
            route("consultant-contracts.index"),
            { ...(nome ? { nome } : {}), ...(estado ? { estado } : {}), ...(value ? { cargo: value } : {}) },
            { preserveState: true, preserveScroll: true, replace: true }
        );
    };

    const tabs = [
        { value: null, label: "Todos", count: counts.total },
        ...statuses.map((s) => ({ value: s, label: STATUS_META[s]?.label || s, count: counts[s] })),
    ];

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Consulta de Contratos" />

            <div className="max-w-5xl mx-auto py-8 px-4">
                <div className="flex items-center gap-4 mb-6">
                    <button
                        onClick={() => window.history.back()}
                        className="text-accent hover:text-accent/80 text-sm font-medium"
                    >
                        &larr; Voltar
                    </button>
                    <h1 className="text-2xl font-bold text-accent">Consulta de Contratos</h1>
                </div>

                {/* State filter */}
                <div className="flex flex-wrap gap-2 mb-4">
                    {tabs.map((tab) => {
                        const active = (tab.value || null) === (estado || null);
                        return (
                            <button
                                key={tab.label}
                                onClick={() => selectState(tab.value)}
                                className={`px-4 py-2 rounded-full text-sm font-medium transition ${
                                    active
                                        ? "bg-accent text-white"
                                        : "bg-white text-gray-600 border border-gray-200 hover:border-accent/40"
                                }`}
                            >
                                {tab.label}
                                {typeof tab.count === "number" && (
                                    <span className={`ml-2 text-xs ${active ? "text-white/80" : "text-gray-400"}`}>
                                        {tab.count}
                                    </span>
                                )}
                            </button>
                        );
                    })}
                </div>

                {/* Role filter */}
                {roles.length > 0 && (
                    <div className="mb-4">
                        <label htmlFor="contracts-role" className="sr-only">Cargo</label>
                        <select
                            id="contracts-role"
                            value={cargo || ""}
                            onChange={(e) => selectRole(e.target.value || null)}
                            className="w-full sm:w-auto border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-accent focus:border-accent"
                        >
                            <option value="">Todos os cargos</option>
                            {roles.map((r) => (
                                <option key={r.value} value={r.value}>{r.label}</option>
                            ))}
                        </select>
                    </div>
                )}

                {/* Name filter */}
                <div className="relative mb-6">
                    <Search size={18} className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                    <input
                        type="text"
                        value={nome}
                        onChange={(e) => setNome(e.target.value)}
                        placeholder="Procurar pelo nome…"
                        className="w-full border border-gray-300 rounded-lg pl-10 pr-3 py-2.5 text-sm focus:ring-accent focus:border-accent"
                    />
                </div>

                {/* Consultant list */}
                {consultants.length === 0 ? (
                    <div className="bg-white rounded-xl shadow p-10 text-center text-gray-500">
                        Ninguém encontrado com estes filtros.
                    </div>
                ) : (
                    <div className="bg-white rounded-xl shadow divide-y divide-gray-100">
                        {consultants.map((c) => {
                            const meta = STATUS_META[c.status] || {};
                            return (
                                <Link
                                    key={c.id}
                                    href={route("consultant-contracts.show", c.id)}
                                    className="flex items-center justify-between gap-4 px-4 sm:px-6 py-4 hover:bg-gray-50 transition"
                                >
                                    <div className="flex items-center gap-3 min-w-0">
                                        <div className="w-10 h-10 rounded-full bg-primary-light flex items-center justify-center text-primary shrink-0">
                                            <FileText size={18} />
                                        </div>
                                        <div className="min-w-0">
                                            <p className="font-semibold text-gray-800 truncate">{c.name}</p>
                                            <p className="text-xs text-gray-400 truncate">
                                                {[c.role_label, c.email].filter(Boolean).join(" · ")}
                                            </p>
                                        </div>
                                    </div>
                                    <div className="flex items-center gap-3 shrink-0">
                                        {c.has_file && (
                                            <span className="hidden sm:inline text-xs text-gray-400">Contrato carregado</span>
                                        )}
                                        <span className={`px-2.5 py-1 rounded-full text-xs font-semibold ${meta.badge || "bg-gray-100 text-gray-700"}`}>
                                            {meta.label || c.status}
                                        </span>
                                        <ChevronRight size={18} className="text-gray-300" />
                                    </div>
                                </Link>
                            );
                        })}
                    </div>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
