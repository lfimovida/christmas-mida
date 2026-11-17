import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import { useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import SelectInput from "@/Components/SelectInput";
import InputError from "@/Components/InputError";
import DeleteConfirmationDialog from "@/Components/DeleteConfirmationDialog";
import { PriorityFlag, StarRating } from "./Index";
import { LEAD_STATUS_TONE, statusBadge } from "@/lib/statusStyles";

const STATUS_COLORS = Object.fromEntries(
    Object.keys(LEAD_STATUS_TONE).map((k) => [k, statusBadge(LEAD_STATUS_TONE, k)]),
);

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
    // LF-1137 — cada simulação no Simulador de Crédito é uma entrada própria.
    // Uma pessoa que volta a simular com a lead fechada ganha uma lead NOVA
    // ligada à mesma pessoa (André, 05/09, tarde) — ver «Outras leads desta
    // pessoa».
    simulation: "Simulação de crédito",
};

function formatDateTime(iso) {
    if (!iso) return "";
    try {
        return new Date(iso).toLocaleString("pt-PT");
    } catch {
        return iso;
    }
}

function formatDate(iso) {
    if (!iso) return "—";
    try {
        return new Date(iso).toLocaleDateString("pt-PT", { day: "2-digit", month: "2-digit", year: "numeric" });
    } catch {
        return iso;
    }
}

function formatMoney(value) {
    if (value === null || value === undefined) return "—";
    return `${Number(value).toLocaleString("pt-PT", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €`;
}

// LF-1137 — a simulação que trouxe uma lead do Simulador de Crédito público,
// com os consentimentos dados nesse passo. A evidência é honesta: o formulário
// público não recolhe assinatura nem dados de dispositivo, por isso a única
// prova é o momento da submissão.
function CreditSimulationCard({ lead }) {
    const sim = lead.credit_simulation;
    if (!sim) return null;

    const requested = [
        sim.request_call ? "Contacto de um gestor de crédito" : null,
        sim.request_email ? "Receber a simulação por email" : null,
    ].filter(Boolean);

    return (
        <div className="bg-white rounded-2xl border border-neutral-50 p-5">
            <div className="flex items-center justify-between">
                <span className="font-bold text-primary uppercase text-sm">Simulação de crédito</span>
                <span className="text-xs text-neutral-600">
                    {sim.submission_count > 1 ? `${sim.submission_count} simulações · última ` : ""}
                    {formatDateTime(sim.last_submitted_at || sim.created_at)}
                </span>
            </div>
            <dl className="mt-3 text-sm flex flex-col gap-2">
                <Row label="Pediu" value={requested.join(" · ") || "—"} />
                <Row label="Montante do crédito" value={formatMoney(sim.loan_amount)} />
                <Row label="Valor de aquisição" value={formatMoney(sim.acquisition_value)} />
                <Row label="Prazo" value={sim.term_years ? `${sim.term_years} anos` : "—"} />
                {/* LF-100235 — o tipo de financiamento escolhido pelo cliente.
                    Muda os impostos de escritura (numa transferência ou medida
                    100% não há IMT nem Selo da aquisição): sem ele à vista, a
                    Gestora refazia a simulação em «Aquisição» e obtinha números
                    diferentes dos que o cliente viu. */}
                <Row label="Tipo de financiamento" value={sim.financing_type_label || "—"} />
                <Row label="Nascimento 1.º titular" value={formatDate(sim.birth_date_1)} />
                <Row label="Nascimento 2.º titular" value={formatDate(sim.birth_date_2)} />
            </dl>
            <div className="mt-4 border-t border-neutral-50 pt-3">
                <span className="text-xs font-semibold text-neutral-600 uppercase">Consentimentos</span>
                <dl className="mt-2 text-sm flex flex-col gap-2">
                    <Row label="Tratamento de dados" value={sim.data_consent ? "Aceite" : "Não"} />
                    <Row label="Política de privacidade" value={sim.privacy_consent ? "Aceite" : "Não"} />
                    <Row label="Comunicações comerciais" value={lead.marketing_state_label || (sim.marketing_consent ? "Pendente de confirmação" : "Não")} />
                </dl>
                <p className="mt-3 text-xs text-neutral-600">
                    Evidência: o tratamento de dados e a política de privacidade foram aceites na submissão do
                    formulário público, em {formatDateTime(sim.created_at)}. As comunicações comerciais seguem o
                    registo de marketing (confirmação por email e eventual retirada).
                </p>
            </div>
        </div>
    );
}

// LF-1137 (André, 05/09, tarde) — a PESSOA por trás da lead: o que ela tem
// (email, telefone) e qual das leads dela trouxe cada contacto. Uma lead é um
// cartão; a pessoa liga os cartões.
function PersonCard({ person }) {
    if (!person) return null;

    return (
        <div className="bg-white rounded-2xl border border-neutral-50 p-5">
            <div className="flex items-center justify-between">
                <span className="font-bold text-primary uppercase text-sm">Pessoa</span>
                <span className="text-xs text-neutral-600">
                    {person.leads_count === 1 ? "1 lead" : `${person.leads_count} leads`}
                </span>
            </div>
            <dl className="mt-3 text-sm flex flex-col gap-2">
                <Row label="Nome" value={person.name || "— (não indicado)"} />
                <Row label="Email" value={<span className="break-all">{person.email ? `${person.email}${person.email_from ? ` (via ${person.email_from})` : ""}` : "—"}</span>} />
                <Row label="Telefone" value={person.phone ? `${person.phone}${person.phone_from ? ` (via ${person.phone_from})` : ""}` : "—"} />
            </dl>
            {person.hidden_contacts > 0 && (
                <p className="mt-2 text-xs text-neutral-600">
                    {person.hidden_contacts === 1 ? "1 contacto" : `${person.hidden_contacts} contactos`} noutra lead fora do seu âmbito (não mostrado).
                </p>
            )}
            <p className="mt-3 text-xs text-neutral-600">
                A pessoa junta os contactos de todas as leads dela (encontrada por email ou telefone); cada lead guarda os
                contactos que foram indicados nessa lead.
            </p>
        </div>
    );
}

// LF-1137 (André, 05/09, tarde) — as outras leads da mesma pessoa, da mais
// recente para a mais antiga. Só se liga o que quem vê pode abrir; o total
// diz sempre quantas há.
function PersonLeadsCard({ person, leads, total }) {
    if (!person || total === 0) return null;
    const hidden = total - leads.length;

    return (
        <div className="bg-white rounded-2xl border border-neutral-50 p-5">
            <div className="flex items-center justify-between">
                <span className="font-bold text-primary uppercase text-sm">Outras leads desta pessoa</span>
                <span className="text-xs text-neutral-600">{total === 1 ? "1 lead" : `${total} leads`}</span>
            </div>
            <ul className="mt-3 flex flex-col gap-2">
                {leads.map((other) => (
                    <li key={other.id} className="text-sm border border-neutral-50 rounded-2xl px-3 py-2">
                        <div className="flex items-center justify-between gap-2">
                            <Link href={route("leads.show", other.id)} className="font-semibold text-primary hover:underline">
                                {other.reference}
                            </Link>
                            <span className={`text-xs font-semibold rounded-full px-2 py-0.5 ${STATUS_COLORS[other.status] || "bg-neutral-50 text-neutral-800"}`}>
                                {other.status_label}
                            </span>
                        </div>
                        <div className="mt-0.5 text-xs text-neutral-600">
                            {other.origin_label} · {other.assigned_consultant?.name ? `responsável ${other.assigned_consultant.name}` : "sem responsável"}
                        </div>
                        <div className="text-xs text-neutral-600">
                            Criada {formatDate(other.created_at)}
                            {other.is_closed ? ` · fechada ${formatDate(other.closed_at)}` : ""}
                        </div>
                    </li>
                ))}
            </ul>
            {hidden > 0 && (
                <p className="mt-2 text-xs text-neutral-600">
                    {hidden === 1 ? "1 lead fora do seu âmbito" : `${hidden} leads fora do seu âmbito`} (sem acesso ao detalhe).
                </p>
            )}
        </div>
    );
}

export default function Show({ auth, lead, statuses, sources, interests, outcomes = [], assignableUsers, pool, can = {}, person = null, personLeads = [], personLeadsTotal = 0 }) {
    const { flash = {}, errors = {} } = usePage().props;
    const [editing, setEditing] = useState(false);
    const [confirmingDelete, setConfirmingDelete] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const displayName = lead.display_name || lead.name || lead.email || lead.phone || lead.reference;

    // LF-1137 — apagamento RGPD: leva a simulação, os consentimentos de
    // marketing e as notificações internas; fica só a linha de auditoria.
    const confirmDelete = () => {
        setDeleting(true);
        router.delete(route("leads.destroy", lead.id), {
            onFinish: () => {
                setDeleting(false);
                setConfirmingDelete(false);
            },
        });
    };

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
        const outcome = lead.interest === "seguro"
            ? "abre-se a emissão da proposta de seguro com os dados da lead"
            : "é criado o processo de crédito";
        if (confirm(`Converter esta lead em proposta? A lead passa ao estado «Proposta» e ${outcome}.`)) {
            router.post(route("leads.convert", lead.id));
        }
    };

    return (
        <AuthenticatedLayout user={auth.user} news={false}>
            <Head title={`Lead — ${displayName}`} />
            <div className="pt-4 sm:pt-6 lg:pt-10 px-4 sm:px-6 lg:px-12 xl:px-20 pb-10">
                <Link href={route("leads.index")} className="text-sm text-primary hover:underline">
                    ← Voltar às leads
                </Link>

                {flash?.success && (
                    <div className="mt-4 rounded-2xl bg-green-50 border border-green-200 text-green-800 px-4 py-2 text-sm">
                        {flash.success}
                    </div>
                )}

                {/* Why a conversion was refused (e.g. the lead has no name yet) — #286 validation 17/09, A8. */}
                {errors?.convert && (
                    <div className="mt-4 rounded-2xl bg-red-50 border border-red-200 text-red-800 px-4 py-2 text-sm">
                        {errors.convert}
                    </div>
                )}

                <div className="mt-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <div>
                        <div className="flex items-center gap-2">
                            <h1 className="text-2xl sm:text-3xl font-black text-primary uppercase">{displayName}</h1>
                            {lead.priority_flag && <PriorityFlag />}
                        </div>
                        <div className="mt-1 flex flex-wrap items-center gap-2">
                            <span className="text-xs font-mono text-neutral-600">Nº {lead.reference}</span>
                            <span className={`text-xs font-semibold rounded-full px-3 py-1 ${STATUS_COLORS[lead.status]}`}>
                                {lead.status_label}
                            </span>
                            {lead.is_resgatada && (
                                <span className="text-xs font-semibold rounded-full px-3 py-1 bg-yellow-100 text-yellow-800">
                                    Resgatada
                                </span>
                            )}
                            {lead.in_pool && (
                                <span className="text-xs font-semibold rounded-full px-3 py-1 bg-neutral-50 text-neutral-800">
                                    No centro
                                </span>
                            )}
                            <span className="text-xs text-neutral-600">{lead.interest_label} · {lead.origin_label}</span>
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
                        {can.delete && (
                            <SecondaryButton onClick={() => setConfirmingDelete(true)} type="button" className="!text-red-600 !border-red-200">
                                Apagar lead
                            </SecondaryButton>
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
                        <div className="bg-white rounded-2xl border border-neutral-50 p-5">
                            <div className="flex items-center justify-between mb-3">
                                <span className="font-bold text-primary uppercase text-sm">Detalhes</span>
                                <button onClick={() => setEditing((v) => !v)} className="text-xs text-accent-ink font-semibold">
                                    {editing ? "Cancelar" : "Editar"}
                                </button>
                            </div>

                            {!editing ? (
                                <dl className="text-sm flex flex-col gap-2">
                                    {!lead.name && <Row label="Nome" value="— (não indicado)" />}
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
                                            <dt className="text-neutral-600 text-xs uppercase">Notas</dt>
                                            <dd className="whitespace-pre-wrap text-neutral-800">{lead.notes}</dd>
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
                                    {/* Revisão #286 — a origem de uma lead do simulador é um facto, não se edita. */}
                                    {lead.source === "simulador_credito" ? (
                                        <div className="text-sm">
                                            <div className="font-semibold text-neutral-800">Origem</div>
                                            <div className="text-neutral-600">Simulador de Crédito (não editável)</div>
                                        </div>
                                    ) : (
                                        <SelectInput title="Origem" options={sources} value={editForm.data.source} onChange={(e) => editForm.setData("source", e.target.value)} errorMessage={editForm.errors.source} />
                                    )}
                                    <SelectInput title="Interesse" options={interests} value={editForm.data.interest} onChange={(e) => editForm.setData("interest", e.target.value)} errorMessage={editForm.errors.interest} />
                                    <SelectInput title="Estado" options={statuses} value={editForm.data.status} onChange={(e) => editForm.setData("status", e.target.value)} errorMessage={editForm.errors.status} />
                                    <TextAreaInput title="Notas" optional value={editForm.data.notes} onChange={(e) => editForm.setData("notes", e.target.value)} />
                                    <PrimaryButton disabled={editForm.processing}>Guardar</PrimaryButton>
                                </form>
                            )}
                        </div>

                        <CreditSimulationCard lead={lead} />

                        <PersonCard person={person} />
                        <PersonLeadsCard person={person} leads={personLeads} total={personLeadsTotal} />
                        {/* Public insurance simulations behind this lead (LF-100249) */}
                        {lead.simulations?.length > 0 && (
                            <div className="bg-white rounded-2xl border border-neutral-50 p-5">
                                <span className="font-bold text-primary uppercase text-sm">Simulações</span>
                                <ul className="mt-3 flex flex-col gap-3 text-sm">
                                    {lead.simulations.map((simulation) => (
                                        <li key={simulation.id} className="flex flex-col gap-0.5 border-b border-neutral-50 last:border-0 pb-2 last:pb-0">
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-semibold text-neutral-900">{SIMULATION_TYPE_LABEL[simulation.simulation_type] || simulation.simulation_type}</span>
                                                {simulation.can_view && (
                                                    <Link href={route("simulation.view", simulation.id)} className="text-xs text-accent-ink font-semibold shrink-0">
                                                        Ver simulação
                                                    </Link>
                                                )}
                                            </div>
                                            {simulation.premium_total !== null && simulation.premium_total !== undefined && simulation.premium_total !== "" && (
                                                <span className="text-neutral-700">Prémio: {formatEuro(simulation.premium_total)}</span>
                                            )}
                                            {simulation.capital !== null && simulation.capital !== undefined && simulation.capital !== "" && (
                                                <span className="text-neutral-700">Capital: {simulation.capital}</span>
                                            )}
                                            {simulation.wants_contact && <span className="text-neutral-700">Pediu para ser contactado</span>}
                                            <span className="text-xs text-neutral-600">{formatDateTime(simulation.created_at)}</span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}

                        {/* Assign */}
                        <div className="bg-white rounded-2xl border border-neutral-50 p-5">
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
                            <div className="bg-white rounded-2xl border border-neutral-50 p-5">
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
                        <div className="bg-white rounded-2xl border border-neutral-50 p-5">
                            <span className="font-bold text-primary uppercase text-sm">Prioridade</span>
                            <label className="mt-3 flex items-center gap-2 text-sm text-neutral-700">
                                <input
                                    type="checkbox"
                                    checked={lead.priority_flag}
                                    onChange={(e) => setPriority(e.target.checked)}
                                    className="rounded-none"
                                />
                                Marcar como lead prioritária
                            </label>
                        </div>
                    </div>

                    {/* Right: timeline + note */}
                    <div className="lg:col-span-2 flex flex-col gap-4">
                        {/* Contact attempts (1ª tentativa / não atendeu) */}
                        {lead.assigned_consultant_id && (
                            <div className="bg-white rounded-2xl border border-neutral-50 p-5">
                                <div className="flex items-center justify-between">
                                    <span className="font-bold text-primary uppercase text-sm">Tentativas de contacto</span>
                                    <span className="text-xs text-neutral-600">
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
                                    <p className="text-xs text-neutral-600">
                                        Após {lead.attempt_count >= 0 ? "3" : ""} tentativas sem resposta ("não atendeu"), a lead é resgatada e volta ao centro.
                                    </p>
                                </form>
                            </div>
                        )}

                        <div className="bg-white rounded-2xl border border-neutral-50 p-5">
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
                                    <label className="flex items-center gap-2 text-sm text-neutral-700">
                                        <input
                                            type="checkbox"
                                            checked={noteForm.data.contacted}
                                            onChange={(e) => noteForm.setData("contacted", e.target.checked)}
                                            className="rounded-none"
                                        />
                                        Marcar como contacto efetuado
                                    </label>
                                    <PrimaryButton disabled={noteForm.processing || !noteForm.data.note.trim()}>
                                        Adicionar
                                    </PrimaryButton>
                                </div>
                            </form>
                        </div>

                        <div className="bg-white rounded-2xl border border-neutral-50 p-5">
                            <span className="font-bold text-primary uppercase text-sm">Cronologia</span>
                            <ol className="mt-4 relative border-l border-neutral-100 ml-2">
                                {lead.timeline.map((entry) => (
                                    <li key={entry.id} className="mb-5 ml-4">
                                        <div className="absolute w-2.5 h-2.5 bg-accent rounded-full -left-[5px] mt-1.5" />
                                        <div className="flex items-center justify-between">
                                            <span className="text-sm font-semibold text-neutral-900">
                                                {EVENT_LABEL[entry.event] || entry.event}
                                            </span>
                                            <span className="text-xs text-neutral-600">{formatDateTime(entry.created_at)}</span>
                                        </div>
                                        {entry.event === "status_changed" && entry.meta && (
                                            <p className="text-xs text-neutral-700">
                                                {entry.meta.from_label} → <strong>{entry.meta.to_label}</strong>
                                            </p>
                                        )}
                                        {entry.event === "assigned" && entry.meta && (
                                            <p className="text-xs text-neutral-700">
                                                Atribuída a {entry.meta.to || "ninguém"}
                                                {entry.meta.from ? ` (antes: ${entry.meta.from})` : ""}
                                            </p>
                                        )}
                                        {entry.event === "attempt" && entry.meta && (
                                            <p className="text-xs text-neutral-700">
                                                {entry.meta.attempt}ª tentativa — <strong>{entry.meta.outcome_label}</strong>
                                            </p>
                                        )}
                                        {entry.event === "distributed" && (
                                            <p className="text-xs text-neutral-700">
                                                {entry.meta?.self ? "Lead apanhada do centro" : "Distribuída do centro de leads"}
                                            </p>
                                        )}
                                        {entry.event === "resgatada" && (
                                            <p className="text-xs text-neutral-700">
                                                Devolvida ao centro de leads{entry.meta?.attempts ? ` após ${entry.meta.attempts} tentativas` : ""}
                                            </p>
                                        )}
                                        {entry.event === "simulation" && entry.meta && (
                                            <dl className="mt-1 grid grid-cols-2 gap-x-3 gap-y-0.5 text-xs text-neutral-700">
                                                {entry.meta.submission && (
                                                    <div className="col-span-2 text-xs uppercase tracking-wide text-neutral-600">
                                                        {entry.meta.submission}ª simulação
                                                    </div>
                                                )}
                                                <dt className="text-neutral-600">Montante</dt>
                                                <dd className="text-right">{formatMoney(entry.meta.loan_amount)}</dd>
                                                <dt className="text-neutral-600">Valor de aquisição</dt>
                                                <dd className="text-right">{formatMoney(entry.meta.acquisition_value)}</dd>
                                                <dt className="text-neutral-600">Prazo</dt>
                                                <dd className="text-right">{entry.meta.term_years ? `${entry.meta.term_years} anos` : "—"}</dd>
                                                {entry.meta.financing_type_label && (
                                                    <>
                                                        <dt className="text-neutral-600">Tipo de financiamento</dt>
                                                        <dd className="text-right">{entry.meta.financing_type_label}</dd>
                                                    </>
                                                )}
                                                <dt className="text-neutral-600">Nascimento 1.º titular</dt>
                                                <dd className="text-right">{formatDate(entry.meta.birth_date_1)}</dd>
                                                {entry.meta.birth_date_2 && (
                                                    <>
                                                        <dt className="text-neutral-600">Nascimento 2.º titular</dt>
                                                        <dd className="text-right">{formatDate(entry.meta.birth_date_2)}</dd>
                                                    </>
                                                )}
                                                <dt className="text-neutral-600">Pedido</dt>
                                                <dd className="text-right">{entry.meta.request_label || "—"}</dd>
                                                {Array.isArray(entry.meta.submitted_contacts) && entry.meta.submitted_contacts.length > 0 && (
                                                    <>
                                                        <dt className="text-neutral-600">Contacto indicado</dt>
                                                        <dd className="text-right">{entry.meta.submitted_contacts.join(" · ")} (a lead mantém os seus)</dd>
                                                    </>
                                                )}
                                            </dl>
                                        )}
                                        {entry.event === "simulation" ? null : entry.note && <p className="text-sm text-neutral-800 whitespace-pre-wrap">{entry.note}</p>}
                                        {entry.author && <p className="text-xs text-neutral-600 mt-0.5">por {entry.author}</p>}
                                    </li>
                                ))}
                                {lead.timeline.length === 0 && (
                                    <li className="ml-4 text-sm text-neutral-600">Sem atividade registada.</li>
                                )}
                            </ol>
                        </div>
                    </div>
                </div>
            </div>

            <DeleteConfirmationDialog
                isOpen={confirmingDelete}
                onClose={() => setConfirmingDelete(false)}
                onConfirm={confirmDelete}
                loading={deleting}
                title="Apagar lead"
                itemName={displayName}
                itemType="lead"
                confirmText="Apagar Definitivamente"
                description={`Vai apagar definitivamente a lead de "${displayName}"${lead.email ? ` (${lead.email})` : ""}, incluindo a cronologia, os dados da simulação e os consentimentos de marketing. Fica registado quem apagou e quando, sem guardar os dados pessoais. Esta ação não pode ser desfeita.`}
            />
        </AuthenticatedLayout>
    );
}

function Row({ label, value }) {
    return (
        <div className="flex justify-between gap-3">
            <dt className="text-neutral-600 text-xs uppercase">{label}</dt>
            <dd className="text-neutral-800 text-right">{value}</dd>
        </div>
    );
}
