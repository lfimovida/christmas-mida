import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import { useEffect, useMemo, useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import Modal from "@/Components/Modal";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import SelectInput from "@/Components/SelectInput";
import InputError from "@/Components/InputError";
import { LEAD_STATUS_TONE, statusBadgeBordered, statusTopBorder } from "@/lib/statusStyles";
import { Button } from "@/Components/ui/button";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import { dismissMidaPrefill, markFormOpen, takePrefill } from "@/Components/Mida/prefill.js";

const STATUS_COLORS = Object.fromEntries(
    Object.keys(LEAD_STATUS_TONE).map((k) => [k, statusBadgeBordered(LEAD_STATUS_TONE, k)]),
);

// LF-1402 — os estados de Lead::marketingState(), com o texto de Lead::marketingStateLabel().
const MARKETING_FILTER_OPTIONS = [
    { id: "", name: "Todos os consentimentos" },
    { id: "confirmed", name: "Consentiu (confirmado)" },
    { id: "pending", name: "Pendente de confirmação" },
    { id: "no_email", name: "Sem email para confirmar" },
    { id: "withdrawn", name: "Retirado" },
    { id: "declined", name: "Não consentiu" },
    { id: "unknown", name: "Sem registo" },
];

const COLUMN_HEADER = Object.fromEntries(
    Object.keys(LEAD_STATUS_TONE).map((k) => [k, statusTopBorder(LEAD_STATUS_TONE, k)]),
);

export default function Index({
    auth,
    columns,
    leads,
    statuses,
    sources,
    interests,
    origins = [],
    assignableUsers,
    filters,
    pool,
    can,
    deletionLog = [],
    micrositeUrl = null,
}) {
    const { flash = {} } = usePage().props;
    const [micrositeCopied, setMicrositeCopied] = useState(false);

    const copyMicrosite = async () => {
        if (!micrositeUrl) return;
        try {
            await navigator.clipboard.writeText(micrositeUrl);
            setMicrositeCopied(true);
            setTimeout(() => setMicrositeCopied(false), 2000);
        } catch {
            // Clipboard bloqueado (contexto não seguro): o link continua
            // visível e clicável, por isso não há nada a recuperar aqui.
        }
    };
    const [view, setView] = useState(filters?.view || "board");
    const [deletionLogOpen, setDeletionLogOpen] = useState(false);
    const [showCreate, setShowCreate] = useState(false);
    // LF-100598 — o formulário foi aberto preenchido pela Mida.
    const [prefilledByMida, setPrefilledByMida] = useState(false);
    const [dragId, setDragId] = useState(null);
    const [search, setSearch] = useState(filters?.search || "");
    const activeOrigin = filters?.origin || "todas";

    const userOptions = useMemo(
        () => [{ id: "", name: "— Sem atribuição —" }, ...assignableUsers.map((u) => ({ id: String(u.id), name: u.name }))],
        [assignableUsers]
    );

    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({
        name: "",
        email: "",
        phone: "",
        source: "pessoal",
        interest: "seguro",
        status: "novo",
        assigned_consultant_id: "",
        priority_flag: false,
        rating: 0,
        notes: "",
    });

    // LF-1559 — a Mida preparou esta lead (open_page): o formulário abre-se
    // preenchido para a pessoa rever e gravar ela própria. Uma escolha que este
    // ecrã não oferece fica com o valor de origem.
    useEffect(() => {
        // LF-100640 — no create form where creating is refused (training mode).
        if (!can?.create) return;
        const values = takePrefill("lead_create", ["name", "phone", "email", "interest", "source", "notes"]);
        if (!values) return;
        const offered = (options, value) => (options || []).some((o) => String(o?.value ?? o?.id ?? o) === value);
        if (values.source && !offered(sources, values.source)) delete values.source;
        if (values.interest && !offered(interests, values.interest)) delete values.interest;
        setData((current) => ({ ...current, ...values }));
        setPrefilledByMida(true);
        setShowCreate(true);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // LF-100712 — a Mida sabe se o formulário «Nova lead» ainda está aberto
    // (open_form no contexto da página), para não o reabrir tal e qual.
    useEffect(() => {
        markFormOpen("lead_create", showCreate);
        return () => markFormOpen("lead_create", false);
    }, [showCreate]);

    // Cancelar / fechar: repõe o formulário só se veio da Mida (LF-100598).
    const closeCreate = () => {
        setPrefilledByMida(dismissMidaPrefill(prefilledByMida, () => {
            reset();
            clearErrors();
        }));
        setShowCreate(false);
    };

    const applyFilter = (patch) => {
        // `filters` traz o filtro de campanha já resolvido (campaign_id +
        // campaign_name); o servidor espera-o como `campanha`. Sem esta
        // tradução, mudar de origem perdia o filtro em silêncio — e o
        // ecrã continuava a dizer que estava filtrado. LF-100243.
        const { campaign_id: campaignId, campaign_name: _name, ...rest } = filters || {};
        router.get(
            route("leads.index"),
            { ...rest, campanha: campaignId || undefined, view, ...patch },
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
                setPrefilledByMida(false);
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

    const apanhar = (id) => {
        router.post(route("leads.claim", id), {}, { preserveScroll: true });
    };

    return (
        <AuthenticatedLayout user={auth.user} news={false}>
            <Head title="Leads" />
            <div className="pt-4 sm:pt-6 lg:pt-10 px-4 sm:px-6 lg:px-12 xl:px-20">
                <div className="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
                    <div className="flex flex-col gap-y-1">
                        <h1 className="uppercase font-black text-2xl sm:text-3xl lg:text-4xl text-primary">
                            Leads
                        </h1>
                        <span className="text-xs text-neutral-600">
                            {can?.seeAll ? "Todas as leads da L&F" : "As tuas leads e as da tua estrutura"}
                        </span>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Link
                            href={route("leads.report")}
                            className="inline-flex items-center rounded-full border border-primary/20 px-4 py-2 text-sm font-semibold text-primary hover:bg-primary-light transition"
                        >
                            Relatório
                        </Link>
                        {/* LF-1402 — o registo de consentimentos de marketing, com o escopo desta lista. */}
                        {can?.consents && (
                            <Link
                                href={route("leads.consents")}
                                className="inline-flex items-center rounded-full border border-primary/20 px-4 py-2 text-sm font-semibold text-primary hover:bg-primary-light transition"
                            >
                                Consentimentos
                            </Link>
                        )}
                        {/* LF-1137 — exportação CSV da origem/pesquisa (e campanha, LF-100243) ativas (a do
                            LF-1131 para as leads do simulador, agora aqui). */}
                        {can?.export && (
                            <a
                                href={route("leads.export", { origin: activeOrigin, search: filters?.search || "", ...(filters?.campaign_id ? { campanha: filters.campaign_id } : {}) })}
                                className="inline-flex items-center rounded-full border border-primary/20 px-4 py-2 text-sm font-semibold text-primary hover:bg-primary-light transition"
                            >
                                Exportar CSV
                            </a>
                        )}
                        {/* LF-100481 — a exportação do simulador (colunas da simulação) já não tem
                            separador; fica aqui, em «Todas». */}
                        {can?.export && activeOrigin === "todas" && (
                            <a
                                href={route("leads.export", { origin: "simulador", search: filters?.search || "", ...(filters?.campaign_id ? { campanha: filters.campaign_id } : {}) })}
                                className="inline-flex items-center rounded-2xl border border-primary/20 px-4 py-2 text-sm font-semibold text-primary hover:bg-primary-light transition"
                            >
                                Exportar leads do simulador (CSV)
                            </a>
                        )}
                        {can?.create && (
                            <PrimaryButton onClick={() => setShowCreate(true)}>+ Nova lead</PrimaryButton>
                        )}
                    </div>
                </div>

                {flash?.success && (
                    <div className="mt-4 rounded-2xl bg-green-50 border border-green-200 text-green-800 px-4 py-2 text-sm">
                        {flash.success}
                    </div>
                )}

                {/* LF-100243 — chegou-se aqui de uma campanha de imobiliário.
                    A frase nomeia a campanha e a contagem é a das leads que
                    estão mesmo na lista, não um número guardado noutro sítio. */}
                {filters?.campaign_id && (
                    <div className="mt-4 flex flex-wrap items-center gap-3 rounded-2xl border border-accent/30 bg-accent/5 px-4 py-3">
                        <span className="text-sm text-primary">
                            A mostrar apenas as leads da campanha <strong>{filters.campaign_name}</strong>
                            {" "}({leads.length}).
                        </span>
                        <button
                            type="button"
                            onClick={() => applyFilter({ campanha: undefined })}
                            className="text-xs font-bold text-accent-ink hover:underline"
                        >
                            Ver todas as leads
                        </button>
                    </div>
                )}

                {/* O microsite do próprio utilizador: a página pública que gera
                    leads diretamente para este cesto. Só aparece a quem tem um
                    (papel da estrutura comercial) — micrositeUrl vem null aos
                    restantes. */}
                {micrositeUrl && (
                    <div className="mt-4 rounded-2xl border border-primary/15 bg-primary-light/40 px-4 py-3 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div className="min-w-0">
                            <p className="text-sm font-semibold text-primary">O teu microsite</p>
                            <p className="text-xs text-neutral-600">
                                Partilha esta página — as leads que a preencherem entram direitas no teu cesto.
                            </p>
                            <a
                                href={micrositeUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="mt-1 inline-block max-w-full truncate text-sm text-accent-ink hover:underline"
                            >
                                {micrositeUrl}
                            </a>
                        </div>
                        <div className="flex items-center gap-2 shrink-0">
                            <a
                                href={micrositeUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="inline-flex items-center rounded-full bg-accent px-4 py-2 text-sm font-semibold text-accent-foreground hover:opacity-90 transition"
                            >
                                Ver página
                            </a>
                            <button
                                type="button"
                                onClick={copyMicrosite}
                                className="inline-flex items-center rounded-full border border-primary/20 px-4 py-2 text-sm font-semibold text-primary hover:bg-primary-light transition"
                            >
                                {micrositeCopied ? "Link copiado!" : "Copiar link"}
                            </button>
                        </div>
                    </div>
                )}

                {/* Origem da Lead — sub-nav */}
                <div className="mt-6">
                    <span className="text-xs font-bold uppercase tracking-wide text-accent-ink">
                        Origem da Lead
                    </span>
                    <div className="mt-2 flex flex-wrap gap-2">
                        {origins.map((o) => (
                            <button
                                key={o.id}
                                onClick={() => applyFilter({ origin: o.id })}
                                className={`inline-flex items-center gap-1.5 rounded-full border px-4 py-1.5 text-sm font-semibold transition ${
                                    activeOrigin === o.id
                                        ? "bg-accent text-accent-foreground border-accent"
                                        : "bg-white text-primary border-primary/20 hover:bg-primary-light"
                                }`}
                            >
                                {o.name}
                                <span
                                    className={`text-xs rounded-full px-1.5 py-0.5 ${
                                        activeOrigin === o.id ? "bg-white/40 text-accent-foreground" : "bg-neutral-50 text-neutral-700"
                                    }`}
                                >
                                    {o.count}
                                </span>
                            </button>
                        ))}
                    </div>
                </div>

                {/* Pool cap hint — visible on the pool-facing origins */}
                {pool && activeOrigin === "centro_lf" && (
                    <div
                        className={`mt-3 rounded-2xl px-4 py-2 text-sm border ${
                            pool.at_max
                                ? "bg-yellow-50 border-yellow-200 text-yellow-800"
                                : "bg-primary-light border-primary/10 text-primary"
                        }`}
                    >
                        {pool.at_max ? (
                            <>Máximo de leads atingido — tens {pool.active_count}/{pool.max_active} leads ativas. Conclui ou liberta uma antes de apanhar outra.</>
                        ) : (
                            <>Podes ter até {pool.max_active} leads ativas — tens {pool.active_count}/{pool.max_active}.</>
                        )}
                    </div>
                )}

                {/* Toolbar */}
                <div className="mt-5 flex flex-col lg:flex-row lg:items-center gap-3 lg:justify-between">
                    <div className="inline-flex rounded-2xl bg-primary-light p-1 w-fit">
                        {["board", "list"].map((v) => (
                            <button
                                key={v}
                                onClick={() => {
                                    setView(v);
                                    applyFilter({ view: v });
                                }}
                                className={`px-4 py-1.5 rounded-full text-sm font-semibold transition ${
                                    view === v ? "bg-accent text-accent-foreground" : "text-primary"
                                }`}
                            >
                                {v === "board" ? "Quadro" : "Lista"}
                            </button>
                        ))}
                    </div>

                    <div className="flex flex-col sm:flex-row sm:flex-wrap gap-2">
                        <SelectInput
                            options={[{ id: "", name: "Todos os interesses" }, ...interests]}
                            value={filters?.interest || ""}
                            onChange={(e) => applyFilter({ interest: e.target.value })}
                            className="min-w-[10rem]"
                        />
                        {/* LF-1402 — filtro pelo estado de marketing (registo de consentimentos). */}
                        <SelectInput
                            options={MARKETING_FILTER_OPTIONS}
                            value={filters?.marketing || ""}
                            onChange={(e) => applyFilter({ marketing: e.target.value || undefined })}
                            aria-label="Filtrar por consentimento de marketing"
                            className="min-w-[10rem]"
                        />
                        {/* LF-100369 E1 — com texto a 200 % o «Procurar» ficava com
                            24 de 200 px à vista: a linha agora parte. */}
                        <form onSubmit={submitSearch} className="flex flex-wrap gap-2">
                            <TextInput
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Procurar nome/contacto"
                                aria-label="Procurar leads por nome ou contacto"
                                className="min-w-0 sm:min-w-[12rem] px-4 py-2"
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
                                className={`flex-shrink-0 w-72 bg-neutral-50 rounded-2xl border-t-4 ${
                                    COLUMN_HEADER[col.status]
                                } p-3`}
                            >
                                <div className="flex items-center justify-between mb-3 px-1">
                                    <span className="font-bold text-sm text-primary uppercase">{col.label}</span>
                                    <span className="text-xs bg-white rounded-full px-2 py-0.5 text-neutral-700">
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
                                            className="bg-white rounded-2xl shadow-sm border border-neutral-50 p-3 cursor-grab active:cursor-grabbing hover:shadow-lg transition"
                                        >
                                            <Link href={route("leads.show", lead.id)} className="block">
                                                <div className="flex items-start justify-between gap-2">
                                                    <div className="min-w-0">
                                                        <div className="flex items-center gap-1.5">
                                                            <StatusDot status={lead.status} />
                                                            <span className="font-semibold text-sm text-neutral-900 truncate">
                                                                {lead.display_name || lead.name}
                                                            </span>
                                                        </div>
                                                        <div className="text-xs text-neutral-600 truncate">
                                                            {lead.phone || lead.email || "—"}
                                                        </div>
                                                    </div>
                                                    {lead.priority_flag && <PriorityFlag />}
                                                </div>
                                                <div className="mt-1.5 flex items-center justify-between">
                                                    <StarRating value={lead.rating} />
                                                    <span className="text-xs text-neutral-600">{lead.reference}</span>
                                                </div>
                                                <div className="mt-2 flex flex-wrap gap-1">
                                                    <span className="text-xs uppercase font-bold bg-primary-light text-primary rounded-full px-2 py-0.5">
                                                        {lead.interest_label}
                                                    </span>
                                                    {lead.is_resgatada && (
                                                        <span className="text-xs uppercase font-bold bg-yellow-100 text-yellow-800 rounded-full px-2 py-0.5">
                                                            Resgatada
                                                        </span>
                                                    )}
                                                    {lead.in_pool ? (
                                                        <span className="text-xs bg-neutral-50 text-neutral-700 rounded-full px-2 py-0.5">
                                                            No centro
                                                        </span>
                                                    ) : (
                                                        lead.assigned_consultant && (
                                                            <span className="text-xs bg-neutral-50 text-neutral-700 rounded-full px-2 py-0.5 truncate max-w-[8rem]">
                                                                {lead.assigned_consultant.name}
                                                            </span>
                                                        )
                                                    )}
                                                </div>
                                            </Link>
                                            {lead.in_pool ? (
                                                <Button variant="primary" size="sm" className="mt-2 w-full"
                                                    onClick={() => apanhar(lead.id)}
                                                    disabled={pool?.at_max}
                                                    title={pool?.at_max ? "Máximo de leads atingido" : "Apanhar esta lead"}
                                                >
                                                    Apanhar
                                                </Button>
                                            ) : (
                                                <select
                                                    value={lead.status}
                                                    onChange={(e) => moveLead(lead.id, e.target.value)}
                                                    className={cn(fieldClass(), "pr-10 mt-2 w-full")}
                                                >
                                                    {statuses.map((s) => (
                                                        <option key={s.id} value={s.id}>
                                                            {s.name}
                                                        </option>
                                                    ))}
                                                </select>
                                            )}
                                        </div>
                                    ))}
                                    {col.leads.length === 0 && (
                                        <div className="text-xs text-neutral-600 text-center py-4">Sem leads</div>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                ) : (
                    /* List view */
                    <div className="mt-6 overflow-x-auto rounded-2xl border border-neutral-50">
                        <table className="min-w-full text-sm">
                            <thead className="bg-primary-light text-primary">
                                <tr>
                                    <th className="text-left px-4 py-3 font-bold">Nome</th>
                                    <th className="text-left px-4 py-3 font-bold">Contacto</th>
                                    <th className="text-left px-4 py-3 font-bold">Interesse</th>
                                    <th className="text-left px-4 py-3 font-bold">Origem</th>
                                    <th className="text-left px-4 py-3 font-bold">Estado</th>
                                    <th className="text-left px-4 py-3 font-bold">Marketing</th>
                                    <th className="text-left px-4 py-3 font-bold">Responsável</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-neutral-50 bg-white">
                                {leads.map((lead) => (
                                    <tr key={lead.id} className="hover:bg-neutral-50">
                                        <td className="px-4 py-3">
                                            <Link href={route("leads.show", lead.id)} className="font-semibold text-primary hover:underline">
                                                {lead.display_name || lead.name}
                                            </Link>
                                        </td>
                                        <td className="px-4 py-3 text-neutral-700">{lead.phone || lead.email || "—"}</td>
                                        <td className="px-4 py-3">{lead.interest_label}</td>
                                        <td className="px-4 py-3 text-neutral-700">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <span>{lead.source_label}</span>
                                                {/* LF-100481 — explains why a lead from another origin sits in the Centro LF tab. */}
                                                {lead.is_resgatada && (
                                                    <span className="text-xs uppercase font-bold bg-yellow-100 text-yellow-800 rounded-full px-2 py-0.5">
                                                        Resgatada
                                                    </span>
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <span className={`text-xs font-semibold rounded-full px-2 py-1 border ${STATUS_COLORS[lead.status]}`}>
                                                {lead.status_label}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-neutral-700">{lead.marketing_state_label || "—"}</td>
                                        <td className="px-4 py-3 text-neutral-700">
                                            {lead.assigned_consultant?.name || "—"}
                                        </td>
                                    </tr>
                                ))}
                                {leads.length === 0 && (
                                    <tr>
                                        <td colSpan={7} className="px-4 py-8 text-center text-neutral-600">
                                            Nenhuma lead encontrada.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                )}

                {/* GDPR deletion log — only for lead admins (#286 validation 17/09, A9) */}
                {can?.delete && (
                    <div className="mt-6 bg-white rounded-2xl border border-neutral-50 p-5">
                        <button
                            type="button"
                            onClick={() => setDeletionLogOpen((open) => !open)}
                            className="w-full flex items-center justify-between text-left font-bold text-primary uppercase text-sm"
                        >
                            Registo de apagamentos ({deletionLog.length})
                            <span className={`transition-transform ${deletionLogOpen ? "rotate-180" : ""}`}>▾</span>
                        </button>

                        {deletionLogOpen && (
                            <>
                                <p className="mt-3 text-sm text-neutral-700">
                                    Prova de que os pedidos de esquecimento foram cumpridos. O email aparece mascarado de
                                    propósito: guardá-lo por inteiro aqui desfazia o apagamento.
                                </p>
                                {deletionLog.length === 0 ? (
                                    <p className="mt-4 text-sm text-neutral-600">Ainda não foi apagada nenhuma lead.</p>
                                ) : (
                                    <ul className="mt-4 space-y-3 max-h-72 overflow-y-auto">
                                        {deletionLog.map((entry) => (
                                            <li key={entry.id} className="border-l-2 border-neutral-100 pl-3 text-sm">
                                                <div className="text-neutral-900">
                                                    Lead #{entry.lead_id} — <span className="font-medium">{entry.lead_email_masked || "—"}</span>
                                                </div>
                                                <div className="text-xs text-neutral-600">
                                                    {entry.created_at ? new Date(entry.created_at).toLocaleString("pt-PT") : ""}
                                                    {entry.deleted_by_name ? ` · ${entry.deleted_by_name}` : ""}
                                                </div>
                                                {entry.reason ? <div className="text-xs text-neutral-600 italic">{entry.reason}</div> : null}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </>
                        )}
                    </div>
                )}
            </div>

            {/* Create modal */}
            <Modal show={showCreate} onClose={closeCreate} maxWidth="xl">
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
                    <div className="flex items-center justify-between gap-4">
                        <label className="flex items-center gap-2 text-sm text-neutral-700">
                            <input
                                type="checkbox"
                                checked={data.priority_flag}
                                onChange={(e) => setData("priority_flag", e.target.checked)}
                                className="rounded-none"
                            />
                            Marcar como prioritária
                        </label>
                        <div className="flex items-center gap-2">
                            <span className="text-sm text-neutral-600">Classificação</span>
                            <StarRating value={data.rating} onChange={(r) => setData("rating", r)} />
                        </div>
                    </div>
                    <TextAreaInput
                        title="Notas"
                        optional
                        value={data.notes}
                        onChange={(e) => setData("notes", e.target.value)}
                    />
                    <InputError message={errors.phone} />

                    <div className="flex justify-end gap-2 pt-2">
                        <SecondaryButton type="button" onClick={closeCreate}>
                            Cancelar
                        </SecondaryButton>
                        <PrimaryButton disabled={processing}>Criar lead</PrimaryButton>
                    </div>
                </form>
            </Modal>
        </AuthenticatedLayout>
    );
}

const DOT_COLORS = {
    novo: "bg-blue-400",
    contactado: "bg-indigo-400",
    qualificado: "bg-yellow-400",
    proposta: "bg-orange-400",
    ganho: "bg-green-500",
    perdido: "bg-red-400",
};

function StatusDot({ status }) {
    return <span className={`inline-block w-2 h-2 rounded-full flex-shrink-0 ${DOT_COLORS[status] || "bg-neutral-200"}`} />;
}

function PriorityFlag() {
    return (
        <span title="Lead prioritária" className="inline-flex flex-shrink-0 text-red-500">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" className="w-4 h-4">
                <path d="M3 2.75A.75.75 0 0 1 3.75 2h9.5a.75.75 0 0 1 .6 1.2L11.5 6l2.35 2.8a.75.75 0 0 1-.6 1.2H4.5v7.25a.75.75 0 0 1-1.5 0V2.75Z" />
            </svg>
        </span>
    );
}

// Star rating: read-only when no onChange is given, interactive otherwise (max 3, per XD).
function StarRating({ value = 0, onChange }) {
    const stars = [1, 2, 3];
    return (
        <span className="inline-flex items-center gap-0.5">
            {stars.map((s) => {
                const filled = s <= value;
                const star = (
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" className={`w-4 h-4 ${filled ? "text-accent-ink" : "text-neutral-600"}`}>
                        <path d="M9.05 2.93c.3-.92 1.6-.92 1.9 0l1.36 4.18a1 1 0 0 0 .95.69h4.4c.97 0 1.37 1.24.59 1.81l-3.56 2.59a1 1 0 0 0-.36 1.12l1.36 4.18c.3.92-.76 1.68-1.54 1.11l-3.56-2.59a1 1 0 0 0-1.18 0l-3.56 2.59c-.78.57-1.84-.19-1.54-1.11l1.36-4.18a1 1 0 0 0-.36-1.12L1.4 9.6c-.78-.57-.38-1.81.59-1.81h4.4a1 1 0 0 0 .95-.69L9.05 2.93Z" />
                    </svg>
                );
                return onChange ? (
                    <button key={s} type="button" onClick={() => onChange(s === value ? 0 : s)} className="leading-none" title={`${s} estrela${s > 1 ? "s" : ""}`}>
                        {star}
                    </button>
                ) : (
                    <span key={s} className="leading-none">{star}</span>
                );
            })}
        </span>
    );
}

export { StatusDot, PriorityFlag, StarRating };
