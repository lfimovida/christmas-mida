import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import { useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import SelectInput from "@/Components/SelectInput";
import InputError from "@/Components/InputError";
import { PriorityFlag, StarRating } from "./Index";

const STATUS_COLORS = {
    novo: "bg-blue-100 text-blue-800",
    contactado: "bg-indigo-100 text-indigo-800",
    qualificado: "bg-yellow-100 text-yellow-800",
    proposta: "bg-orange-100 text-orange-800",
    ganho: "bg-green-100 text-green-800",
    perdido: "bg-red-100 text-red-800",
};

const SIMULATION_TYPE_LABEL = {
    vp: "Vida Pleno",
    vh: "Vida Habitação",
    health: "Saúde",
    "personal-accidents": "Acidentes Pessoais",
};

function formatEuro(value) {
    return `${Number(value).toLocaleString("pt-PT", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €`;
}

const EVENT_LABEL = {
    created: "Lead criada",
    status_changed: "Mudança de estado",
    assigned: "Atribuição",
    distributed: "Distribuição",
    attempt: "Tentativa de contacto",
    resgatada: "Lead resgatada",
    note: "Nota",
    contacted: "Contacto registado",
    converted: "Conversão em proposta",
};

function formatDateTime(iso) {
    if (!iso) return "";
    try {
        return new Date(iso).toLocaleString("pt-PT");
    } catch {
        return iso;
    }
}

export default function Show({ auth, lead, statuses, sources, interests, outcomes = [], assignableUsers, pool, can = {} }) {
    const { flash = {} } = usePage().props;
    const [editing, setEditing] = useState(false);

    const userOptions = [
        { id: "", name: "— Sem atribuição —" },
        ...assignableUsers.map((u) => ({ id: String(u.id), name: u.name })),
    ];

    const editForm = useForm({
        name: lead.name || "",
        email: lead.email || "",
        phone: lead.phone || "",
        source: lead.source,
        interest: lead.interest,
        status: lead.status,
        notes: lead.notes || "",
    });

    const noteForm = useForm({ note: "", contacted: false });
    const assignForm = useForm({ assigned_consultant_id: lead.assigned_consultant_id ? String(lead.assigned_consultant_id) : "" });
    const attemptForm = useForm({ outcome: "nao_atendeu", note: "" });
    const distributeForm = useForm({ assigned_consultant_id: "" });

    const apanhar = () => router.post(route("leads.claim", lead.id), {}, { preserveScroll: true });
    const distribute = (e) => {
        e.preventDefault();
        distributeForm.post(route("leads.distribute", lead.id), { preserveScroll: true, onSuccess: () => distributeForm.reset() });
    };
    const submitAttempt = (e) => {
        e.preventDefault();
        attemptForm.post(route("leads.attempt", lead.id), { preserveScroll: true, onSuccess: () => attemptForm.setData("note", "") });
    };
    const resgatar = () => {
        if (confirm("Resgatar esta lead? Volta ao centro de leads para redistribuição.")) {
            router.post(route("leads.rescue", lead.id), {}, { preserveScroll: true });
        }
    };
    const setPriority = (value) => router.patch(route("leads.flags", lead.id), { priority_flag: value }, { preserveScroll: true });
    const setRating = (value) => router.patch(route("leads.flags", lead.id), { rating: value }, { preserveScroll: true });

    const saveEdit = (e) => {
        e.preventDefault();
        editForm.put(route("leads.update", lead.id), { onSuccess: () => setEditing(false), preserveScroll: true });
    };

    const submitNote = (e) => {
        e.preventDefault();
        noteForm.post(route("leads.note", lead.id), {
            preserveScroll: true,
            onSuccess: () => noteForm.reset(),
        });
    };

    const changeAssignee = (value) => {
        assignForm.setData("assigned_consultant_id", value);
        router.patch(
            route("leads.assign", lead.id),
            { assigned_consultant_id: value },
            { preserveScroll: true }
        );
    };

    const changeStatus = (value) => {
        router.patch(route("leads.move", lead.id), { status: value }, { preserveScroll: true });
    };

    const convert = () => {
        if (confirm("Converter esta lead em proposta? A lead passa ao estado 'Proposta' e será encaminhado para o simulador.")) {
            router.post(route("leads.convert", lead.id));
        }
    };

    return (
        <AuthenticatedLayout user={auth.user} news={false}>
            <Head title={`Lead — ${lead.name}`} />
            <div className="pt-4 sm:pt-6 lg:pt-10 px-4 sm:px-6 lg:px-12 xl:px-20 pb-10">
                <Link href={route("leads.index")} className="text-sm text-primary hover:underline">
                    ← Voltar às leads
                </Link>

                {flash?.success && (
                    <div className="mt-4 rounded-2xl bg-green-50 border border-green-200 text-green-800 px-4 py-2 text-sm">
                        {flash.success}
                    </div>
                )}

                <div className="mt-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <div>
                        <div className="flex items-center gap-2">
                            <h1 className="text-2xl sm:text-3xl font-black text-primary uppercase">{lead.name}</h1>
                            {lead.priority_flag && <PriorityFlag />}
                        </div>
                        <div className="mt-1 flex flex-wrap items-center gap-2">
                            <span className="text-[11px] font-mono text-gray-400">Nº {lead.reference}</span>
                            <span className={`text-xs font-semibold rounded-full px-3 py-1 ${STATUS_COLORS[lead.status]}`}>
                                {lead.status_label}
                            </span>
                            {lead.is_resgatada && (
                                <span className="text-xs font-semibold rounded-full px-3 py-1 bg-yellow-100 text-yellow-800">
                                    Resgatada
                                </span>
                            )}
                            {lead.in_pool && (
                                <span className="text-xs font-semibold rounded-full px-3 py-1 bg-gray-100 text-gray-700">
                                    No centro
                                </span>
                            )}
                            <span className="text-xs text-gray-500">{lead.interest_label} · {lead.origin_label}</span>
                            <StarRating value={lead.rating} onChange={setRating} />
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {lead.in_pool && (
                            <PrimaryButton onClick={apanhar} disabled={pool?.at_max} disableHoverScale>
                                Apanhar
                            </PrimaryButton>
                        )}
                        {!lead.in_pool && lead.assigned_consultant_id && (
                            <SecondaryButton onClick={resgatar} type="button">
                                Resgatar
                            </SecondaryButton>
                        )}
                        <SelectInput
                            options={statuses}
                            value={lead.status}
                            onChange={(e) => changeStatus(e.target.value)}
                            className="min-w-[10rem]"
                        />
                        {lead.status !== "ganho" && lead.status !== "perdido" && (
                            <PrimaryButton onClick={convert} disableHoverScale>
                                Converter em proposta
                            </PrimaryButton>
                        )}
                    </div>
                </div>

                {lead.in_pool && pool?.at_max && (
                    <div className="mt-3 rounded-2xl px-4 py-2 text-sm border bg-yellow-50 border-yellow-200 text-yellow-800">
                        Máximo de leads atingido ({pool.active_count}/{pool.max_active}). Conclui ou liberta uma lead antes de apanhar esta.
                    </div>
                )}

                <div className="mt-6 grid grid-cols-1 lg:grid-cols-3 gap-6">
                    {/* Left: details + edit */}
                    <div className="lg:col-span-1 flex flex-col gap-4">
                        <div className="bg-white rounded-2xl border border-gray-100 p-5">
                            <div className="flex items-center justify-between mb-3">
                                <span className="font-bold text-primary uppercase text-sm">Detalhes</span>
                                <button onClick={() => setEditing((v) => !v)} className="text-xs text-accent font-semibold">
                                    {editing ? "Cancelar" : "Editar"}
                                </button>
                            </div>

                            {!editing ? (
                                <dl className="text-sm flex flex-col gap-2">
                                    <Row label="Telefone" value={lead.phone || "—"} />
                                    <Row label="Email" value={lead.email || "—"} />
                                    <Row label="Origem" value={lead.source_label} />
                                    <Row label="Interesse" value={lead.interest_label} />
                                    {lead.financing_type && <Row label="Tipo de financiamento" value={lead.financing_type} />}
                                    {lead.requested_capital !== null && lead.requested_capital !== undefined && (
                                        <Row label="Capital requisitado" value={`${Number(lead.requested_capital).toLocaleString("pt-PT", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €`} />
                                    )}
                                    <Row label="Responsável" value={lead.assigned_consultant?.name || "—"} />
                                    <Row label="Proprietário" value={lead.owner?.name || "—"} />
                                    <Row label="Criada por" value={lead.created_by?.name || "—"} />
                                    <Row label="Último contacto" value={lead.last_contacted_at ? formatDateTime(lead.last_contacted_at) : "—"} />
                                    {lead.notes && (
                                        <div className="mt-2">
                                            <dt className="text-gray-400 text-xs uppercase">Notas</dt>
                                            <dd className="whitespace-pre-wrap text-gray-700">{lead.notes}</dd>
                                        </div>
                                    )}
                                    {lead.proposal && (
                                        <Row label="Proposta" value={lead.proposal.number || `#${lead.proposal.id}`} />
                                    )}
                                </dl>
                            ) : (
                                <form onSubmit={saveEdit} className="flex flex-col gap-3">
                                    <TextInput title="Nome" value={editForm.data.name} onChange={(e) => editForm.setData("name", e.target.value)} className="px-4 py-2" errorMessage={editForm.errors.name} />
                                    <TextInput title="Telefone" optional value={editForm.data.phone} onChange={(e) => editForm.setData("phone", e.target.value)} className="px-4 py-2" errorMessage={editForm.errors.phone} />
                                    <TextInput title="Email" optional type="email" value={editForm.data.email} onChange={(e) => editForm.setData("email", e.target.value)} className="px-4 py-2" errorMessage={editForm.errors.email} />
                                    <SelectInput title="Origem" options={sources} value={editForm.data.source} onChange={(e) => editForm.setData("source", e.target.value)} errorMessage={editForm.errors.source} />
                                    <SelectInput title="Interesse" options={interests} value={editForm.data.interest} onChange={(e) => editForm.setData("interest", e.target.value)} errorMessage={editForm.errors.interest} />
                                    <SelectInput title="Estado" options={statuses} value={editForm.data.status} onChange={(e) => editForm.setData("status", e.target.value)} errorMessage={editForm.errors.status} />
                                    <TextAreaInput title="Notas" optional value={editForm.data.notes} onChange={(e) => editForm.setData("notes", e.target.value)} />
                                    <PrimaryButton disabled={editForm.processing}>Guardar</PrimaryButton>
                                </form>
                            )}
                        </div>

                        {/* Public insurance simulations behind this lead (LF-100249) */}
                        {lead.simulations?.length > 0 && (
                            <div className="bg-white rounded-2xl border border-gray-100 p-5">
                                <span className="font-bold text-primary uppercase text-sm">Simulações</span>
                                <ul className="mt-3 flex flex-col gap-3 text-sm">
                                    {lead.simulations.map((simulation) => (
                                        <li key={simulation.id} className="flex flex-col gap-0.5 border-b border-gray-100 last:border-0 pb-2 last:pb-0">
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-semibold text-gray-800">{SIMULATION_TYPE_LABEL[simulation.simulation_type] || simulation.simulation_type}</span>
                                                {simulation.can_view && (
                                                    <Link href={route("simulation.view", simulation.id)} className="text-xs text-accent font-semibold shrink-0">
                                                        Ver simulação
                                                    </Link>
                                                )}
                                            </div>
                                            {simulation.premium_total !== null && simulation.premium_total !== undefined && simulation.premium_total !== "" && (
                                                <span className="text-gray-600">Prémio: {formatEuro(simulation.premium_total)}</span>
                                            )}
                                            {simulation.capital !== null && simulation.capital !== undefined && simulation.capital !== "" && (
                                                <span className="text-gray-600">Capital: {simulation.capital}</span>
                                            )}
                                            {simulation.wants_contact && <span className="text-gray-600">Pediu para ser contactado</span>}
                                            <span className="text-[11px] text-gray-400">{formatDateTime(simulation.created_at)}</span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}

                        {/* Assign */}
                        <div className="bg-white rounded-2xl border border-gray-100 p-5">
                            <span className="font-bold text-primary uppercase text-sm">Atribuição</span>
                            <div className="mt-3">
                                <SelectInput
                                    options={userOptions}
                                    value={assignForm.data.assigned_consultant_id}
                                    onChange={(e) => changeAssignee(e.target.value)}
                                />
                                <InputError message={assignForm.errors.assigned_consultant_id} className="mt-1" />
                            </div>
                        </div>

                        {/* Distribute (directors only, pool leads) */}
                        {can.distribute && lead.in_pool && (
                            <div className="bg-white rounded-2xl border border-gray-100 p-5">
                                <span className="font-bold text-primary uppercase text-sm">Distribuir do centro</span>
                                <form onSubmit={distribute} className="mt-3 flex flex-col gap-2">
                                    <SelectInput
                                        options={[{ id: "", name: "— Escolher consultor —" }, ...assignableUsers.map((u) => ({ id: String(u.id), name: u.name }))]}
                                        value={distributeForm.data.assigned_consultant_id}
                                        onChange={(e) => distributeForm.setData("assigned_consultant_id", e.target.value)}
                                    />
                                    <InputError message={distributeForm.errors.assigned_consultant_id} />
                                    <PrimaryButton disabled={distributeForm.processing || !distributeForm.data.assigned_consultant_id}>
                                        Distribuir
                                    </PrimaryButton>
                                </form>
                            </div>
                        )}

                        {/* Priority flag */}
                        <div className="bg-white rounded-2xl border border-gray-100 p-5">
                            <span className="font-bold text-primary uppercase text-sm">Prioridade</span>
                            <label className="mt-3 flex items-center gap-2 text-sm text-gray-600">
                                <input
                                    type="checkbox"
                                    checked={lead.priority_flag}
                                    onChange={(e) => setPriority(e.target.checked)}
                                    className="rounded"
                                />
                                Marcar como lead prioritária
                            </label>
                        </div>
                    </div>

                    {/* Right: timeline + note */}
                    <div className="lg:col-span-2 flex flex-col gap-4">
                        {/* Contact attempts (1ª tentativa / não atendeu) */}
                        {lead.assigned_consultant_id && (
                            <div className="bg-white rounded-2xl border border-gray-100 p-5">
                                <div className="flex items-center justify-between">
                                    <span className="font-bold text-primary uppercase text-sm">Tentativas de contacto</span>
                                    <span className="text-xs text-gray-500">
                                        {lead.attempt_count > 0
                                            ? `${lead.attempt_count}ª tentativa${lead.contact_outcome_label ? ` · ${lead.contact_outcome_label}` : ""}`
                                            : "Sem tentativas"}
                                    </span>
                                </div>
                                <form onSubmit={submitAttempt} className="mt-3 flex flex-col gap-2">
                                    <div className="flex flex-col sm:flex-row gap-2">
                                        <SelectInput
                                            options={outcomes}
                                            value={attemptForm.data.outcome}
                                            onChange={(e) => attemptForm.setData("outcome", e.target.value)}
                                            className="min-w-[12rem]"
                                        />
                                        <TextInput
                                            value={attemptForm.data.note}
                                            onChange={(e) => attemptForm.setData("note", e.target.value)}
                                            placeholder="Nota (opcional)"
                                            className="flex-1 px-4 py-2"
                                        />
                                        <PrimaryButton disabled={attemptForm.processing}>Registar tentativa</PrimaryButton>
                                    </div>
                                    <p className="text-[11px] text-gray-400">
                                        Após {lead.attempt_count >= 0 ? "3" : ""} tentativas sem resposta ("não atendeu"), a lead é resgatada e volta ao centro.
                                    </p>
                                </form>
                            </div>
                        )}

                        <div className="bg-white rounded-2xl border border-gray-100 p-5">
                            <span className="font-bold text-primary uppercase text-sm">Registar contacto / nota</span>
                            <form onSubmit={submitNote} className="mt-3 flex flex-col gap-2">
                                <TextAreaInput
                                    title={null}
                                    value={noteForm.data.note}
                                    onChange={(e) => noteForm.setData("note", e.target.value)}
                                    placeholder="Escreve uma nota sobre esta lead..."
                                    errorMessage={noteForm.errors.note}
                                />
                                <div className="flex items-center justify-between">
                                    <label className="flex items-center gap-2 text-sm text-gray-600">
                                        <input
                                            type="checkbox"
                                            checked={noteForm.data.contacted}
                                            onChange={(e) => noteForm.setData("contacted", e.target.checked)}
                                            className="rounded"
                                        />
                                        Marcar como contacto efetuado
                                    </label>
                                    <PrimaryButton disabled={noteForm.processing || !noteForm.data.note.trim()}>
                                        Adicionar
                                    </PrimaryButton>
                                </div>
                            </form>
                        </div>

                        <div className="bg-white rounded-2xl border border-gray-100 p-5">
                            <span className="font-bold text-primary uppercase text-sm">Cronologia</span>
                            <ol className="mt-4 relative border-l border-gray-200 ml-2">
                                {lead.timeline.map((entry) => (
                                    <li key={entry.id} className="mb-5 ml-4">
                                        <div className="absolute w-2.5 h-2.5 bg-accent rounded-full -left-[5px] mt-1.5" />
                                        <div className="flex items-center justify-between">
                                            <span className="text-sm font-semibold text-gray-800">
                                                {EVENT_LABEL[entry.event] || entry.event}
                                            </span>
                                            <span className="text-[11px] text-gray-400">{formatDateTime(entry.created_at)}</span>
                                        </div>
                                        {entry.event === "status_changed" && entry.meta && (
                                            <p className="text-xs text-gray-600">
                                                {entry.meta.from_label} → <strong>{entry.meta.to_label}</strong>
                                            </p>
                                        )}
                                        {entry.event === "assigned" && entry.meta && (
                                            <p className="text-xs text-gray-600">
                                                Atribuída a {entry.meta.to || "ninguém"}
                                            </p>
                                        )}
                                        {entry.event === "attempt" && entry.meta && (
                                            <p className="text-xs text-gray-600">
                                                {entry.meta.attempt}ª tentativa — <strong>{entry.meta.outcome_label}</strong>
                                            </p>
                                        )}
                                        {entry.event === "distributed" && (
                                            <p className="text-xs text-gray-600">
                                                {entry.meta?.self ? "Lead apanhada do centro" : "Distribuída do centro de leads"}
                                            </p>
                                        )}
                                        {entry.event === "resgatada" && (
                                            <p className="text-xs text-gray-600">
                                                Devolvida ao centro de leads{entry.meta?.attempts ? ` após ${entry.meta.attempts} tentativas` : ""}
                                            </p>
                                        )}
                                        {entry.note && <p className="text-sm text-gray-700 whitespace-pre-wrap">{entry.note}</p>}
                                        {entry.author && <p className="text-[11px] text-gray-400 mt-0.5">por {entry.author}</p>}
                                    </li>
                                ))}
                                {lead.timeline.length === 0 && (
                                    <li className="ml-4 text-sm text-gray-400">Sem atividade registada.</li>
                                )}
                            </ol>
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

function Row({ label, value }) {
    return (
        <div className="flex justify-between gap-3">
            <dt className="text-gray-400 text-xs uppercase">{label}</dt>
            <dd className="text-gray-700 text-right">{value}</dd>
        </div>
    );
}
