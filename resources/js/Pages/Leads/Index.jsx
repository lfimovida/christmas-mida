import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import { useMemo, useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import Modal from "@/Components/Modal";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import SelectInput from "@/Components/SelectInput";
import InputError from "@/Components/InputError";

const STATUS_COLORS = {
    novo: "bg-blue-100 text-blue-800 border-blue-200",
    contactado: "bg-indigo-100 text-indigo-800 border-indigo-200",
    qualificado: "bg-yellow-100 text-yellow-800 border-yellow-200",
    proposta: "bg-orange-100 text-orange-800 border-orange-200",
    ganho: "bg-green-100 text-green-800 border-green-200",
    perdido: "bg-red-100 text-red-800 border-red-200",
};

const COLUMN_HEADER = {
    novo: "border-t-blue-400",
    contactado: "border-t-indigo-400",
    qualificado: "border-t-yellow-400",
    proposta: "border-t-orange-400",
    ganho: "border-t-green-400",
    perdido: "border-t-red-400",
};

export default function Index({
    auth,
    columns,
    leads,
    statuses,
    sources,
    interests,
    assignableUsers,
    filters,
    can,
}) {
    const { flash = {} } = usePage().props;
    const [view, setView] = useState(filters?.view || "board");
    const [showCreate, setShowCreate] = useState(false);
    const [dragId, setDragId] = useState(null);
    const [search, setSearch] = useState(filters?.search || "");

    const userOptions = useMemo(
        () => [{ id: "", name: "— Sem atribuição —" }, ...assignableUsers.map((u) => ({ id: String(u.id), name: u.name }))],
        [assignableUsers]
    );

    const { data, setData, post, processing, errors, reset } = useForm({
        name: "",
        email: "",
        phone: "",
        source: "manual",
        interest: "seguro",
        status: "novo",
        assigned_consultant_id: "",
        notes: "",
    });

    const applyFilter = (patch) => {
        router.get(
            route("leads.index"),
            { ...filters, view, ...patch },
            { preserveState: true, preserveScroll: true, replace: true }
        );
    };

    const submitSearch = (e) => {
        e.preventDefault();
        applyFilter({ search });
    };

    const handleCreate = (e) => {
        e.preventDefault();
        post(route("leads.store"), {
            onSuccess: () => {
                setShowCreate(false);
                reset();
            },
        });
    };

    const moveLead = (id, status) => {
        router.patch(
            route("leads.move", id),
            { status },
            { preserveScroll: true, preserveState: false }
        );
    };

    const onDrop = (status) => {
        if (dragId != null) {
            const lead = leads.find((l) => l.id === dragId);
            if (lead && lead.status !== status) moveLead(dragId, status);
        }
        setDragId(null);
    };

    return (
        <AuthenticatedLayout user={auth.user} news={false}>
            <Head title="Leads" />
            <div className="pt-4 sm:pt-6 lg:pt-10 px-4 sm:px-6 lg:px-12 xl:px-20">
                <div className="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
                    <div className="flex flex-col gap-y-1">
                        <span className="uppercase font-black text-2xl sm:text-3xl lg:text-4xl text-primary">
                            Leads
                        </span>
                        <span className="text-xs text-gray-500">
                            {can?.seeAll ? "Todas as leads da L&F" : "As tuas leads e as da tua estrutura"}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <Link
                            href={route("leads.report")}
                            className="inline-flex items-center rounded-3xl border border-primary/20 px-4 py-2 text-sm font-semibold text-primary hover:bg-primary-light transition"
                        >
                            Relatório
                        </Link>
                        <PrimaryButton onClick={() => setShowCreate(true)}>+ Nova lead</PrimaryButton>
                    </div>
                </div>

                {flash?.success && (
                    <div className="mt-4 rounded-2xl bg-green-50 border border-green-200 text-green-800 px-4 py-2 text-sm">
                        {flash.success}
                    </div>
                )}

                {/* Toolbar */}
                <div className="mt-5 flex flex-col lg:flex-row lg:items-center gap-3 lg:justify-between">
                    <div className="inline-flex rounded-3xl bg-primary-light p-1 w-fit">
                        {["board", "list"].map((v) => (
                            <button
                                key={v}
                                onClick={() => {
                                    setView(v);
                                    applyFilter({ view: v });
                                }}
                                className={`px-4 py-1.5 rounded-3xl text-sm font-semibold transition ${
                                    view === v ? "bg-accent text-white" : "text-primary"
                                }`}
                            >
                                {v === "board" ? "Quadro" : "Lista"}
                            </button>
                        ))}
                    </div>

                    <div className="flex flex-col sm:flex-row gap-2">
                        <SelectInput
                            options={[{ id: "", name: "Todos os interesses" }, ...interests]}
                            value={filters?.interest || ""}
                            onChange={(e) => applyFilter({ interest: e.target.value })}
                            className="min-w-[10rem]"
                        />
                        <SelectInput
                            options={[{ id: "", name: "Todas as origens" }, ...sources]}
                            value={filters?.source || ""}
                            onChange={(e) => applyFilter({ source: e.target.value })}
                            className="min-w-[10rem]"
                        />
                        <form onSubmit={submitSearch} className="flex gap-1">
                            <TextInput
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Procurar nome/contacto"
                                className="min-w-[12rem] px-4 py-2"
                            />
                            <SecondaryButton type="submit">Procurar</SecondaryButton>
                        </form>
                    </div>
                </div>

                {/* Board view */}
                {view === "board" ? (
                    <div className="mt-6 flex gap-4 overflow-x-auto pb-6">
                        {columns.map((col) => (
                            <div
                                key={col.status}
                                onDragOver={(e) => e.preventDefault()}
                                onDrop={() => onDrop(col.status)}
                                className={`flex-shrink-0 w-72 bg-gray-50 rounded-2xl border-t-4 ${
                                    COLUMN_HEADER[col.status]
                                } p-3`}
                            >
                                <div className="flex items-center justify-between mb-3 px-1">
                                    <span className="font-bold text-sm text-primary uppercase">{col.label}</span>
                                    <span className="text-xs bg-white rounded-full px-2 py-0.5 text-gray-600">
                                        {col.leads.length}
                                    </span>
                                </div>
                                <div className="flex flex-col gap-2 min-h-[4rem]">
                                    {col.leads.map((lead) => (
                                        <div
                                            key={lead.id}
                                            draggable
                                            onDragStart={() => setDragId(lead.id)}
                                            onDragEnd={() => setDragId(null)}
                                            className="bg-white rounded-xl shadow-sm border border-gray-100 p-3 cursor-grab active:cursor-grabbing hover:shadow-md transition"
                                        >
                                            <Link href={route("leads.show", lead.id)} className="block">
                                                <div className="font-semibold text-sm text-gray-900 truncate">
                                                    {lead.name}
                                                </div>
                                                <div className="text-xs text-gray-500 truncate">
                                                    {lead.phone || lead.email || "—"}
                                                </div>
                                                <div className="mt-2 flex flex-wrap gap-1">
                                                    <span className="text-[10px] uppercase font-bold bg-primary-light text-primary rounded-full px-2 py-0.5">
                                                        {lead.interest_label}
                                                    </span>
                                                    <span className="text-[10px] bg-gray-100 text-gray-600 rounded-full px-2 py-0.5">
                                                        {lead.source_label}
                                                    </span>
                                                </div>
                                                {lead.assigned_consultant && (
                                                    <div className="mt-2 text-[11px] text-gray-500">
                                                        {lead.assigned_consultant.name}
                                                    </div>
                                                )}
                                            </Link>
                                            <select
                                                value={lead.status}
                                                onChange={(e) => moveLead(lead.id, e.target.value)}
                                                className="mt-2 w-full text-[11px] rounded-lg border-gray-200 bg-gray-50 py-1"
                                            >
                                                {statuses.map((s) => (
                                                    <option key={s.id} value={s.id}>
                                                        {s.name}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                    ))}
                                    {col.leads.length === 0 && (
                                        <div className="text-xs text-gray-400 text-center py-4">Sem leads</div>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                ) : (
                    /* List view */
                    <div className="mt-6 overflow-x-auto rounded-2xl border border-gray-100">
                        <table className="min-w-full text-sm">
                            <thead className="bg-primary-light text-primary">
                                <tr>
                                    <th className="text-left px-4 py-3 font-bold">Nome</th>
                                    <th className="text-left px-4 py-3 font-bold">Contacto</th>
                                    <th className="text-left px-4 py-3 font-bold">Interesse</th>
                                    <th className="text-left px-4 py-3 font-bold">Origem</th>
                                    <th className="text-left px-4 py-3 font-bold">Estado</th>
                                    <th className="text-left px-4 py-3 font-bold">Responsável</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100 bg-white">
                                {leads.map((lead) => (
                                    <tr key={lead.id} className="hover:bg-gray-50">
                                        <td className="px-4 py-3">
                                            <Link href={route("leads.show", lead.id)} className="font-semibold text-primary hover:underline">
                                                {lead.name}
                                            </Link>
                                        </td>
                                        <td className="px-4 py-3 text-gray-600">{lead.phone || lead.email || "—"}</td>
                                        <td className="px-4 py-3">{lead.interest_label}</td>
                                        <td className="px-4 py-3 text-gray-600">{lead.source_label}</td>
                                        <td className="px-4 py-3">
                                            <span className={`text-xs font-semibold rounded-full px-2 py-1 border ${STATUS_COLORS[lead.status]}`}>
                                                {lead.status_label}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-gray-600">
                                            {lead.assigned_consultant?.name || "—"}
                                        </td>
                                    </tr>
                                ))}
                                {leads.length === 0 && (
                                    <tr>
                                        <td colSpan={6} className="px-4 py-8 text-center text-gray-400">
                                            Nenhuma lead encontrada.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>

            {/* Create modal */}
            <Modal show={showCreate} onClose={() => setShowCreate(false)} maxWidth="xl">
                <form onSubmit={handleCreate} className="p-6 flex flex-col gap-4">
                    <h2 className="text-xl font-black text-primary uppercase">Nova lead</h2>

                    <div>
                        <TextInput
                            title="Nome"
                            value={data.name}
                            onChange={(e) => setData("name", e.target.value)}
                            className="px-4 py-2"
                            errorMessage={errors.name}
                        />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <TextInput
                            title="Telefone"
                            optional
                            value={data.phone}
                            onChange={(e) => setData("phone", e.target.value)}
                            className="px-4 py-2"
                            errorMessage={errors.phone}
                        />
                        <TextInput
                            title="Email"
                            optional
                            type="email"
                            value={data.email}
                            onChange={(e) => setData("email", e.target.value)}
                            className="px-4 py-2"
                            errorMessage={errors.email}
                        />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <SelectInput
                            title="Origem"
                            options={sources}
                            value={data.source}
                            onChange={(e) => setData("source", e.target.value)}
                            errorMessage={errors.source}
                        />
                        <SelectInput
                            title="Interesse"
                            options={interests}
                            value={data.interest}
                            onChange={(e) => setData("interest", e.target.value)}
                            errorMessage={errors.interest}
                        />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <SelectInput
                            title="Estado"
                            options={statuses}
                            value={data.status}
                            onChange={(e) => setData("status", e.target.value)}
                            errorMessage={errors.status}
                        />
                        <SelectInput
                            title="Atribuir a"
                            options={userOptions}
                            value={data.assigned_consultant_id}
                            onChange={(e) => setData("assigned_consultant_id", e.target.value)}
                            errorMessage={errors.assigned_consultant_id}
                        />
                    </div>
                    <TextAreaInput
                        title="Notas"
                        optional
                        value={data.notes}
                        onChange={(e) => setData("notes", e.target.value)}
                    />
                    <InputError message={errors.phone} />

                    <div className="flex justify-end gap-2 pt-2">
                        <SecondaryButton type="button" onClick={() => setShowCreate(false)}>
                            Cancelar
                        </SecondaryButton>
                        <PrimaryButton disabled={processing}>Criar lead</PrimaryButton>
                    </div>
                </form>
            </Modal>
        </AuthenticatedLayout>
    );
}
