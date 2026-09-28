import { useEffect, useState } from "react";
import { router } from "@inertiajs/react";
import { FaChevronDown, FaExclamationTriangle, FaExternalLinkAlt, FaPen, FaPlus, FaTrash, FaUserPlus } from "react-icons/fa";
import { handleToast, toastFlash } from "@/Components/toast";
import { useAskDialog } from "@/Components/AskDialog";
import { hasReachedStage } from "@/lib/realEstateProcess";

const toastErrors = (errors, fallback) =>
    handleToast({ message: Object.values(errors || {})[0] || fallback, type: "error" });

const STATUS_STYLE = {
    agendada: "bg-blue-100 text-blue-800",
    a_decorrer: "bg-green-100 text-green-800",
    terminada: "bg-neutral-100 text-neutral-800",
    sem_datas: "bg-amber-100 text-amber-800",
};

const EMPTY = { name: "", channel: "meta", investment: "", starts_at: "", ends_at: "", notes: "" };

/**
 * Campanhas / anúncios pagos — **registo manual** (André, 06/09: «regista
 * agora, integra depois»). Sem integração com a Meta nesta fase.
 *
 * O XD (ecrã 52) mostra «Leads Recebidas 23» dentro do cartão do anúncio.
 * Aqui esse número **não é um campo**: é a contagem das leads que estão mesmo
 * ligadas à campanha no Centro de Leads, e a lista delas está logo por baixo —
 * o número e a lista não podem discordar porque são a mesma coisa.
 *
 * «Analisar Leads» abre o Centro de Leads ([[LF-311]]) filtrado por esta
 * campanha, em vez de haver um segundo sítio onde as leads vivem.
 */
export default function CampaignsCard({ process, constants = {}, canManage }) {
    const [ask, askDialog] = useAskDialog();
    const campaigns = process.campaigns || [];
    const channels = constants.campaignChannels || ["meta", "google", "portal", "imprensa", "flyers", "outro"];
    const channelLabels = constants.campaignChannelLabels || {};
    // A razão é a DAS CAMPANHAS, vinda do servidor já escrita (ver
    // gateLockedReason). Antes lia-se `marketing.locked_reason` — a frase do
    // cartão de etapa — e colava-se-lhe uma segunda a seguir: o utilizador
    // lia uma metade sobre avançar no funil e outra sobre campanhas, sem nada
    // no ecrã a ligá-las. A regra continua a ser a mesma; a prosa é nossa.
    const lockedReason = process.campaigns_locked_reason;
    const locked = !!lockedReason;
    const canWrite = canManage && !locked;

    // Começa recolhido até o processo chegar a «Anúncio do Imóvel» — a etapa a
    // que este bloco pertence — e abre-se sozinho quando lá chegar. É o padrão
    // que os cartões de documentos e de marketing já seguem; sem isto, estes
    // três seriam os únicos sempre abertos num processo em «Novo».
    // Recolhido, não escondido: o título fica, por isso o caminho todo é
    // visível, e um clique abre-o mais cedo a quem quiser adiantar-se.
    //
    // O nome da etapa vem do servidor (`constants.advertisingStage`), como o
    // resto do vocabulário deste módulo: uma cópia escrita à mão aqui era mais
    // uma lista a poder divergir da do modelo.
    const reached = hasReachedStage(process.stage, constants.advertisingStage, constants.stages || []);
    const [collapsed, setCollapsed] = useState(!reached);
    // As acções desta página não a remontam, por isso o estado inicial acima
    // não é recalculado quando o processo avança. Isto abre o bloco no momento
    // em que a etapa é atingida. Só abre, nunca fecha: não desfaz o que o
    // consultor escolheu à mão.
    useEffect(() => { if (reached) setCollapsed(false); }, [reached]);
    const [form, setForm] = useState(null); // null | {id?, ...EMPTY}
    const [leadFor, setLeadFor] = useState(null); // campaign id
    const [lead, setLead] = useState({ name: "", email: "", phone: "", notes: "" });
    const [busy, setBusy] = useState(false);

    const startCreate = () => setForm({ ...EMPTY });
    const startEdit = (c) =>
        setForm({
            id: c.id,
            name: c.name || "",
            channel: c.channel || "meta",
            investment: c.investment ?? "",
            starts_at: c.starts_at || "",
            ends_at: c.ends_at || "",
            notes: c.notes || "",
        });

    const save = () => {
        if (!form) return;
        setBusy(true);
        const payload = {
            name: form.name,
            channel: form.channel,
            investment: form.investment === "" ? null : form.investment,
            starts_at: form.starts_at || null,
            ends_at: form.ends_at || null,
            notes: form.notes || null,
        };
        const opts = {
            preserveScroll: true,
            onSuccess: (page) => {
                toastFlash(page, form.id ? "Campanha actualizada." : "Campanha registada.");
                setForm(null);
            },
            onError: (e) => toastErrors(e, "Não foi possível guardar a campanha."),
            onFinish: () => setBusy(false),
        };
        if (form.id) {
            router.patch(route("real-estate.process.update-campaign", { id: process.id, campaignId: form.id }), payload, opts);
        } else {
            router.post(route("real-estate.process.store-campaign", { id: process.id }), payload, opts);
        }
    };

    const remove = async (c) => {
        // A concordância acompanha a contagem: «As 1 leads» aparecia aqui e no
        // flash do servidor, nos dois sítios onde a frase é composta.
        const extra =
            c.leads_count === 0
                ? null
                : c.leads_count === 1
                  ? "A lead desta campanha fica no Centro de Leads — não é apagada."
                  : `As ${c.leads_count} leads desta campanha ficam no Centro de Leads — não são apagadas.`;
        if (!(await ask({ title: `Remover a campanha «${c.name}»?`, message: extra, confirmLabel: "Remover campanha", tone: "danger" }))) return;
        router.delete(route("real-estate.process.delete-campaign", { id: process.id, campaignId: c.id }), {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Campanha removida."),
            onError: (e) => toastErrors(e, "Não foi possível remover a campanha."),
        });
    };

    const saveLead = (campaignId) => {
        setBusy(true);
        router.post(route("real-estate.process.store-campaign-lead", { id: process.id, campaignId }), lead, {
            preserveScroll: true,
            onSuccess: (page) => {
                toastFlash(page, "Lead registada no Centro de Leads.");
                setLeadFor(null);
                setLead({ name: "", email: "", phone: "", notes: "" });
            },
            onError: (e) => toastErrors(e, "Não foi possível registar a lead."),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            {askDialog}
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">
                    Campanhas <span className="text-neutral-600 font-normal text-base">({campaigns.length})</span>
                </h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            {!collapsed && (
                <div className="space-y-4">
                    <p className="text-xs text-neutral-600">
                        Registo manual dos anúncios pagos — nome, canal, investimento e datas. Nada aqui contacta a
                        Meta nem nenhum outro serviço: a integração automática é trabalho de outra fase.
                    </p>

                    {locked && (
                        <p className="text-sm text-amber-800 bg-amber-50 border-l-8 border-accent rounded-2xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <span>{lockedReason}</span>
                        </p>
                    )}

                    {canWrite && !form && (
                        <button
                            type="button"
                            onClick={startCreate}
                            className="w-full sm:w-auto text-xs font-bold text-accent-foreground px-4 py-2 rounded-full bg-accent hover:bg-accent-hover inline-flex items-center justify-center gap-2"
                        >
                            <FaPlus className="w-3 h-3" />
                            Registar campanha
                        </button>
                    )}

                    {/* ------------------------------------------- formulário */}
                    {form && (
                        <div className="rounded-2xl border border-accent/40 bg-accent/5 p-4 space-y-3">
                            <p className="font-bold text-sm text-primary">{form.id ? "Editar campanha" : "Nova campanha"}</p>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <label className="block">
                                    <span className="text-xs font-bold text-neutral-700">Nome</span>
                                    <input
                                        value={form.name}
                                        onChange={(e) => setForm({ ...form, name: e.target.value })}
                                        className="mt-1 w-full rounded-full bg-white border-none text-sm focus:ring-2 focus:ring-accent"
                                        placeholder="Ex.: Anúncio Meta — Moradia Sintra"
                                    />
                                </label>
                                <label className="block">
                                    <span className="text-xs font-bold text-neutral-700">Canal</span>
                                    <select
                                        value={form.channel}
                                        onChange={(e) => setForm({ ...form, channel: e.target.value })}
                                        className="mt-1 w-full rounded-full bg-white border-none text-sm focus:ring-2 focus:ring-accent"
                                    >
                                        {channels.map((c) => (
                                            <option key={c} value={c}>{channelLabels[c] || c}</option>
                                        ))}
                                    </select>
                                </label>
                                <label className="block">
                                    <span className="text-xs font-bold text-neutral-700">Investimento (€)</span>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        value={form.investment ?? ""}
                                        onChange={(e) => setForm({ ...form, investment: e.target.value })}
                                        className="mt-1 w-full rounded-full bg-white border-none text-sm focus:ring-2 focus:ring-accent"
                                    />
                                </label>
                                <div className="grid grid-cols-2 gap-3">
                                    <label className="block">
                                        <span className="text-xs font-bold text-neutral-700">Início</span>
                                        <input
                                            type="date"
                                            value={form.starts_at || ""}
                                            onChange={(e) => setForm({ ...form, starts_at: e.target.value })}
                                            min={process.campaigns_min_date || undefined}
                                            className="mt-1 w-full rounded-full bg-white border-none text-sm focus:ring-2 focus:ring-accent"
                                        />
                                    </label>
                                    <label className="block">
                                        <span className="text-xs font-bold text-neutral-700">Fim</span>
                                        <input
                                            type="date"
                                            value={form.ends_at || ""}
                                            onChange={(e) => setForm({ ...form, ends_at: e.target.value })}
                                            min={form.starts_at || process.campaigns_min_date || undefined}
                                            className="mt-1 w-full rounded-full bg-white border-none text-sm focus:ring-2 focus:ring-accent"
                                        />
                                    </label>
                                </div>
                            </div>
                            <label className="block">
                                <span className="text-xs font-bold text-neutral-700">Notas</span>
                                <textarea
                                    rows={3}
                                    value={form.notes || ""}
                                    onChange={(e) => setForm({ ...form, notes: e.target.value })}
                                    className="mt-1 w-full rounded-2xl bg-white border-none text-sm resize-y focus:ring-2 focus:ring-accent"
                                />
                            </label>
                            <div className="flex flex-col sm:flex-row gap-2 sm:justify-end">
                                <button type="button" onClick={() => setForm(null)} className="bg-black text-white px-6 py-2 rounded-full text-sm font-bold">Anular</button>
                                <button type="button" onClick={save} disabled={busy} className="bg-accent text-accent-foreground px-6 py-2 rounded-full text-sm font-bold hover:bg-accent-hover disabled:opacity-50">
                                    {busy ? "A guardar…" : "Guardar"}
                                </button>
                            </div>
                        </div>
                    )}

                    {/* ----------------------------------------------- listagem */}
                    {campaigns.length === 0 ? (
                        <p className="text-sm text-neutral-600">Ainda não há campanhas registadas neste processo.</p>
                    ) : (
                        <ul className="space-y-3">
                            {campaigns.map((c) => (
                                <li key={c.id} className="rounded-2xl border border-neutral-50 p-4">
                                    <div className="flex flex-wrap items-start justify-between gap-3">
                                        <div className="min-w-0">
                                            <p className="font-bold text-black break-words">{c.name}</p>
                                            <p className="text-xs text-neutral-600 mt-0.5">{c.channel_label}</p>
                                        </div>
                                        <div className="flex items-center gap-2 flex-shrink-0">
                                            <span className={`text-xs font-bold uppercase tracking-wide px-2.5 py-1 rounded-full ${STATUS_STYLE[c.status] || "bg-neutral-50 text-neutral-800"}`}>
                                                {c.status_label}
                                            </span>
                                            {canWrite && (
                                                <>
                                                    <button type="button" onClick={() => startEdit(c)} className="text-neutral-600 hover:text-accent-ink p-1" title="Editar campanha" aria-label={`Editar a campanha ${c.name}`}>
                                                        <FaPen className="w-3.5 h-3.5" />
                                                    </button>
                                                    <button type="button" onClick={() => remove(c)} className="text-neutral-600 hover:text-red-600 p-1" title="Remover campanha" aria-label={`Remover a campanha ${c.name}`}>
                                                        <FaTrash className="w-3.5 h-3.5" />
                                                    </button>
                                                </>
                                            )}
                                        </div>
                                    </div>

                                    <dl className="mt-3 grid grid-cols-2 sm:grid-cols-4 gap-x-3 gap-y-2 text-sm">
                                        <div>
                                            <dt className="text-xs uppercase tracking-wide text-neutral-600">Investimento</dt>
                                            <dd className="font-bold text-black">{c.investment_formatted || "—"}</dd>
                                        </div>
                                        <div>
                                            <dt className="text-xs uppercase tracking-wide text-neutral-600">Início</dt>
                                            <dd className="text-neutral-800">{c.starts_at_formatted || "—"}</dd>
                                        </div>
                                        <div>
                                            <dt className="text-xs uppercase tracking-wide text-neutral-600">Fim</dt>
                                            <dd className="text-neutral-800">{c.ends_at_formatted || "—"}</dd>
                                        </div>
                                        <div>
                                            <dt className="text-xs uppercase tracking-wide text-neutral-600">Leads</dt>
                                            <dd className="font-bold text-black">{c.leads_count}</dd>
                                        </div>
                                    </dl>

                                    {c.notes && <p className="mt-3 text-sm text-neutral-700 whitespace-pre-line break-words">{c.notes}</p>}

                                    {/* Leads: a lista é a fonte da contagem acima. */}
                                    <div className="mt-3 pt-3 border-t border-neutral-50">
                                        {c.leads_count === 0 ? (
                                            <p className="text-sm text-neutral-600">Ainda não há leads registadas nesta campanha.</p>
                                        ) : (
                                            <ul className="space-y-1.5">
                                                {c.leads.map((l) => (
                                                    <li key={l.id} className="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
                                                        <span className="font-bold text-black break-words">{l.name}</span>
                                                        <span className="text-xs font-bold uppercase tracking-wide px-2 py-0.5 rounded-full bg-neutral-50 text-neutral-800">{l.status_label}</span>
                                                        <span className="text-xs text-neutral-600">{l.created_at_formatted}</span>
                                                    </li>
                                                ))}
                                            </ul>
                                        )}

                                        <div className="mt-3 flex flex-col sm:flex-row sm:flex-wrap gap-2">
                                            <a
                                                href={c.leads_url}
                                                // New tab (Ricardo, 25/09): the consultant keeps the
                                                // process open while looking at the leads.
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="text-xs font-bold text-primary border border-primary px-4 py-2 rounded-full hover:bg-primary hover:text-white inline-flex items-center justify-center gap-2"
                                            >
                                                <FaExternalLinkAlt className="w-3 h-3" />
                                                Analisar leads no Centro de Leads
                                            </a>
                                            {canWrite && leadFor !== c.id && (
                                                <button
                                                    type="button"
                                                    onClick={() => setLeadFor(c.id)}
                                                    className="text-xs font-bold text-accent-foreground px-4 py-2 rounded-full bg-accent hover:bg-accent-hover inline-flex items-center justify-center gap-2"
                                                >
                                                    <FaUserPlus className="w-3 h-3" />
                                                    Registar lead desta campanha
                                                </button>
                                            )}
                                        </div>

                                        {leadFor === c.id && (
                                            <div className="mt-3 rounded-2xl bg-neutral-50 p-4 space-y-3">
                                                <p className="text-xs text-neutral-700">
                                                    A lead é criada no <strong>Centro de Leads</strong>, atribuída ao
                                                    consultor responsável por este processo. Não fica guardada aqui.
                                                </p>
                                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                                    <input value={lead.name} onChange={(e) => setLead({ ...lead, name: e.target.value })} placeholder="Nome" className="w-full rounded-full bg-white border-none text-sm focus:ring-2 focus:ring-accent" />
                                                    <input value={lead.email} onChange={(e) => setLead({ ...lead, email: e.target.value })} placeholder="Email" className="w-full rounded-full bg-white border-none text-sm focus:ring-2 focus:ring-accent" />
                                                    <input type="tel" inputMode="tel" value={lead.phone} onChange={(e) => setLead({ ...lead, phone: e.target.value })} placeholder="Telefone (9 dígitos)" className="w-full rounded-full bg-white border-none text-sm focus:ring-2 focus:ring-accent" />
                                                </div>
                                                <textarea rows={2} value={lead.notes} onChange={(e) => setLead({ ...lead, notes: e.target.value })} placeholder="Notas (opcional)" className="w-full rounded-2xl bg-white border-none text-sm resize-y focus:ring-2 focus:ring-accent" />
                                                <div className="flex flex-col sm:flex-row gap-2 sm:justify-end">
                                                    <button type="button" onClick={() => setLeadFor(null)} className="bg-black text-white px-6 py-2 rounded-full text-sm font-bold">Anular</button>
                                                    <button type="button" onClick={() => saveLead(c.id)} disabled={busy} className="bg-accent text-accent-foreground px-6 py-2 rounded-full text-sm font-bold hover:bg-accent-hover disabled:opacity-50">
                                                        {busy ? "A registar…" : "Registar lead"}
                                                    </button>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}
