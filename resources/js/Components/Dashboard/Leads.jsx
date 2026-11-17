import React from "react";
import { router, usePage } from "@inertiajs/react";
import CardSingle from "@/Components/Dashboard/CardSingle";
import SegmentedToggle from "@/Components/Dashboard/SegmentedToggle";
import {
    IoShieldCheckmark,
    IoCard,
    IoLayers,
    IoArrowForward,
} from "react-icons/io5";

// Proposal-funnel sector toggle (the legacy "Funil de Propostas" section).
const SECTORS = [
    { value: "insurances", label: "Seguros", Icon: IoShieldCheckmark },
    { value: "fundings", label: "Crédito", Icon: IoCard },
];

// Leads CRM interest filter — maps to the lead's `interest`. "Todos" clears it.
const INTERESTS = [
    { value: "", label: "Todos", Icon: IoLayers },
    { value: "seguro", label: "Seguro", Icon: IoShieldCheckmark },
    { value: "financiamento", label: "Financiamento", Icon: IoCard },
    { value: "imobiliario", label: "Imobiliário", Icon: IoLayers },
];

const MONTHS = [
    "Janeiro", "Fevereiro", "Março", "Abril", "Maio", "Junho",
    "Julho", "Agosto", "Setembro", "Outubro", "Novembro", "Dezembro",
];

// The ⓘ texts of this tab (LF-1390). Every figure shares the same three
// filters, spelt out once here and repeated on every card so no card has to
// be read against another to be understood.
const SCOPE_NOTE =
    "Conta as leads do Centro de Leads de que és dono ou consultor atribuído, com o interesse escolhido, criadas no período escolhido (mês e ano; por defeito o mês atual).";

const KPI_HINTS = {
    total: `${SCOPE_NOTE} Todos os estados, incluindo ganhas e perdidas.`,
    novas: `${SCOPE_NOTE} Só as que estão no estado «Novo» e ainda sem nenhuma tentativa de contacto registada.`,
    tratamento: `${SCOPE_NOTE} As que estão a ser trabalhadas: estados «Contactado», «Qualificado» ou «Proposta», mais as «Novo» que já tiveram pelo menos uma tentativa de contacto.`,
    convertidas: `${SCOPE_NOTE} Só as que estão no estado «Ganho».`,
};

// One sentence per pipeline stage — the status is the lead's CURRENT state,
// so a lead moves between these cards as it is worked.
const stageHint = (title) =>
    `${SCOPE_NOTE} Só as que estão neste momento no estado «${title}» — é o estado atual, não um histórico: quando a lead avança, muda de cartão.`;

// The legacy proposal funnel counts rows of the propostas table by
// proposal_status. Each card states its own status list, plus the two
// standing caveats (stages overlap; two pairs are the same query) so the
// numbers are not read as a real funnel. Mirrors DashboardController::LEAD_FUNNEL.
const PROPOSAL_FUNNEL_NOTE =
    "Contadas por quem submeteu a proposta, pela data de submissão e no mesmo período do funil de leads. As etapas não são exclusivas: a mesma proposta pode contar em várias e por isso não somam o primeiro cartão.";

// Credit processes carry two states: the administrative status this funnel
// reads (proposal_status, no longer maintained past the first steps) and the
// real workflow stage the Pessoal tab reads. Said in plain words — no field
// names on screen.
const FUNDING_STATUS_NOTE =
    "Atenção: este estado administrativo não acompanha a fase real do processo, que é a que o separador Pessoal usa.";

const PROPOSAL_STAGE_HINTS = {
    insurances: {
        "Preenchimento de Formulário": `Todas as propostas de seguro, em qualquer estado. ${PROPOSAL_FUNNEL_NOTE}`,
        "Aprovados para Apresentação": `Propostas de seguro no estado «Aprovada» — o mesmo número de «Inscreveram-se na L&F». ${PROPOSAL_FUNNEL_NOTE}`,
        "Atenderam a 1º Contacto": `Propostas de seguro em qualquer estado pendente (validação, aceitação, pagamento, elementos, motivos médicos ou genéricos). ${PROPOSAL_FUNNEL_NOTE}`,
        "Receberam 2º Contacto": `Propostas de seguro nos estados «Pendente de Aceitação» ou «Pendente de Validação». ${PROPOSAL_FUNNEL_NOTE}`,
        "Participaram na Apresentação": `Propostas de seguro no estado «Pendente de Aceitação» — um subconjunto de «Receberam 2º Contacto». ${PROPOSAL_FUNNEL_NOTE}`,
        "Inscreveram-se na L&F": `Propostas de seguro no estado «Aprovada» — o mesmo número de «Aprovados para Apresentação». ${PROPOSAL_FUNNEL_NOTE}`,
    },
    fundings: {
        "Preenchimento de Formulário": `Todos os processos de crédito, em qualquer estado. ${PROPOSAL_FUNNEL_NOTE}`,
        "Aprovados para Apresentação": `Processos de crédito com o estado administrativo «Escriturado» — o mesmo número de «Inscreveram-se na L&F». ${FUNDING_STATUS_NOTE} ${PROPOSAL_FUNNEL_NOTE}`,
        "Atenderam a 1º Contacto": `Processos de crédito em qualquer estado administrativo pendente (validação, documentos, aceitação, aprovação, avaliação, assinatura de documentação ou escritura pendente). ${FUNDING_STATUS_NOTE} ${PROPOSAL_FUNNEL_NOTE}`,
        "Receberam 2º Contacto": `Processos de crédito nos estados «Pendente de Aceitação» ou «Pendente de Validação». ${PROPOSAL_FUNNEL_NOTE}`,
        "Participaram na Apresentação": `Processos de crédito no estado «Escritura Pendente». ${PROPOSAL_FUNNEL_NOTE}`,
        "Inscreveram-se na L&F": `Processos de crédito com o estado administrativo «Escriturado» — o mesmo número de «Aprovados para Apresentação». ${FUNDING_STATUS_NOTE} ${PROPOSAL_FUNNEL_NOTE}`,
    },
};

// Per-stage bar colours, matching the Leads CRM report (/leads/relatorio).
const STAGE_COLOR = {
    novo: { bg: "bg-blue-50", text: "text-blue-600" },
    contactado: { bg: "bg-indigo-50", text: "text-indigo-600" },
    qualificado: { bg: "bg-yellow-50", text: "text-yellow-700" },
    proposta: { bg: "bg-orange-50", text: "text-orange-600" },
    ganho: { bg: "bg-green-50", text: "text-green-700" },
    perdido: { bg: "bg-red-50", text: "text-red-600" },
};

// Native <select> with an explicit chevron, matching the ranking page.
const SELECT_CLASS =
    "appearance-none rounded-lg border border-neutral-200 bg-white text-sm pl-3 pr-8 py-1.5 bg-no-repeat focus:outline-none focus:ring-2 focus:ring-accent";
const SELECT_STYLE = {
    backgroundImage:
        "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='m6 8 4 4 4-4'/%3E%3C/svg%3E\")",
    backgroundPosition: "right 0.5rem center",
    backgroundSize: "1rem",
};

export default function LeadsDashboard({ resultados }) {
    const showLeadCentre = usePage().props?.homepageNavigation?.leadCentre !== false;
    const funnel = resultados?.funnel || [];
    const kpis = resultados?.kpis || {};
    const proposalFunnel = resultados?.proposal_funnel || [];
    const filters = resultados?.filters || {};
    const years = resultados?.years || [];
    const interest = filters.interest || "";
    const proposalSector = filters.proposal_sector || "insurances";
    const month = filters.month ?? null;
    const year = filters.year || new Date().getFullYear();
    const scopeLabel = resultados?.scope_label || "";

    const interestLabel = INTERESTS.find((i) => i.value === interest)?.label || "Todos";
    const proposalSectorLabel = SECTORS.find((s) => s.value === proposalSector)?.label || "";
    const periodLabel = month ? `${MONTHS[month - 1]} ${year}` : `Ano de ${year}`;

    const reload = (patch) => {
        const params = new URLSearchParams(window.location.search);
        Object.entries(patch).forEach(([key, value]) => {
            if (value === "" || value === null) {
                params.delete(key);
            } else {
                params.set(key, value);
            }
        });

        router.get(route("dashboard.leads"), Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ["resultados"],
        });
    };

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-2xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                <div>
                    <h2 className="text-primary font-black text-xl sm:text-2xl">Leads</h2>
                    <p className="text-sm text-neutral-600">
                        {interestLabel} · {periodLabel}
                        {scopeLabel && <> · {scopeLabel}</>}
                    </p>
                </div>

                <div className="flex flex-col sm:flex-row sm:items-center gap-2">
                    {/* Interest filter — same segmented switch as the period one
                        on the other tabs, so the dashboards have one shape for
                        "choose one". */}
                    <SegmentedToggle
                        value={interest}
                        onChange={(value) => reload({ interest: value })}
                        options={INTERESTS.map((i) => ({ value: i.value, label: i.label, Icon: i.Icon }))}
                        keepLabels
                    />

                    <div className="flex items-center gap-2">
                        <select
                            value={month === null ? "" : month}
                            onChange={(e) => reload({ month: e.target.value })}
                            className={SELECT_CLASS}
                            style={SELECT_STYLE}
                        >
                            <option value="">Ano inteiro</option>
                            {MONTHS.map((m, i) => (
                                <option key={i + 1} value={i + 1}>{m}</option>
                            ))}
                        </select>
                        <select
                            value={year}
                            onChange={(e) => reload({ year: e.target.value })}
                            className={SELECT_CLASS}
                            style={SELECT_STYLE}
                        >
                            {years.map((y) => (
                                <option key={y} value={y}>{y}</option>
                            ))}
                        </select>
                    </div>
                </div>
            </div>

            {/* KPIs Principais — the XD's four cards (Consultor - Dashboard
                Nova – 2, LEADS tab), mirroring /leads/relatorio and narrowed to
                this tab's interest + period filters. The four buckets are
                disjoint: Novas + Em Tratamento + Convertidas + Perdidas (no
                card; see the funnel) = Total. Taxa de conversão lives in the
                explainer below to keep the row at exactly four cards. */}
            <div>
                <h3 className="text-primary font-bold text-sm sm:text-base uppercase mb-3">
                    KPIs Principais
                </h3>
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
                    <CardSingle title="Total de Leads" value={String(kpis.total ?? 0)} hint={KPI_HINTS.total} />
                    <CardSingle
                        title="Leads Novas (sem 1º contacto)"
                        value={String(kpis.novas ?? 0)}
                        backgroundColor="bg-blue-50"
                        textColor="text-blue-600"
                        hint={KPI_HINTS.novas}
                    />
                    <CardSingle
                        title="Leads em Tratamento"
                        value={String(kpis.tratamento ?? 0)}
                        backgroundColor="bg-yellow-50"
                        textColor="text-yellow-700"
                        hint={KPI_HINTS.tratamento}
                    />
                    <CardSingle
                        title="Leads Convertidas"
                        value={String(kpis.convertidas ?? 0)}
                        backgroundColor="bg-green-50"
                        textColor="text-green-700"
                        hint={KPI_HINTS.convertidas}
                    />
                </div>
            </div>

            {/* Pipeline funnel by stage. */}
            <div>
                <div className="flex items-center justify-between mb-3">
                    <h3 className="text-primary font-bold text-sm sm:text-base uppercase">
                        Funil de Leads
                    </h3>
                    {/* LF-100271 — só para a audiência do «Centro de Leads» (decisão de 17/09). */}
                    {showLeadCentre && (
                        <a
                            href={route("leads.index")}
                            className="inline-flex items-center gap-1.5 rounded-full bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary/90 transition"
                        >
                            Abrir Centro de Leads
                            <IoArrowForward size={16} />
                        </a>
                    )}
                </div>
                <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 sm:gap-4">
                    {funnel.map((item) => {
                        const color = STAGE_COLOR[item.status] || {
                            bg: "bg-primary-light",
                            text: "text-primary",
                        };
                        return (
                            <CardSingle
                                key={item.status}
                                title={item.title}
                                value={item.value}
                                backgroundColor={color.bg}
                                textColor={color.text}
                                hint={stageHint(item.title)}
                            />
                        );
                    })}
                </div>
            </div>

            {/* How to read the leads figures. */}
            <div className="rounded-2xl bg-primary-light p-4 text-xs sm:text-sm text-neutral-700 space-y-1">
                <p className="font-bold text-primary">Como ler estes números</p>
                <p>
                    Refletem o <strong>Centro de Leads</strong> (CRM), com a mesma
                    visibilidade do quadro e do relatório: {scopeLabel.toLowerCase()}.
                </p>
                <p>
                    Cada etapa conta as leads pelo estado atual no pipeline, filtradas
                    por <strong>{interestLabel.toLowerCase()}</strong> e pela data de
                    criação ({periodLabel.toLowerCase()}).
                </p>
                <p>
                    Nos KPIs, <strong>Leads Novas</strong> são as leads no estado Novo
                    ainda sem 1ª tentativa de contacto; <strong>Leads em Tratamento</strong>{" "}
                    são as que estão a ser trabalhadas — Contactado, Qualificado ou
                    Proposta, mais as Novas que já tiveram uma tentativa de contacto;{" "}
                    <strong>Leads Convertidas</strong> são as Ganhas. Novas + Em
                    Tratamento + Convertidas + Perdidas (no funil) = Total de Leads.
                </p>
                <p>
                    A <strong>Taxa de conversão</strong> — Convertidas ÷ Total — é de{" "}
                    <strong>{kpis.conversion_rate ?? 0}%</strong>. Para a lista completa
                    e o detalhe de cada lead, abre o Centro de Leads.
                </p>
            </div>

            {/* Legacy proposal funnel — preserved under a clear name. This is a
                sales/recruiting funnel over the propostas table, NOT the Leads
                CRM. Kept so the previous "Leads" tab view is not lost. */}
            <div className="border-t border-neutral-50 pt-6 space-y-4">
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <div>
                        <h3 className="text-primary font-bold text-sm sm:text-base uppercase">
                            Funil de Propostas
                        </h3>
                        <p className="text-xs text-neutral-600">
                            {proposalSectorLabel} · {periodLabel.toLowerCase()}
                        </p>
                    </div>
                    <SegmentedToggle
                        value={proposalSector}
                        onChange={(value) => reload({ proposal_sector: value })}
                        options={SECTORS.map((s) => ({ value: s.value, label: s.label, Icon: s.Icon }))}
                    />
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                    {proposalFunnel.map((item, index) => (
                        <CardSingle
                            key={index}
                            title={item.title}
                            value={item.value}
                            backgroundColor="bg-neutral-50"
                            textColor="text-neutral-800"
                            hint={PROPOSAL_STAGE_HINTS[proposalSector]?.[item.title] ?? PROPOSAL_FUNNEL_NOTE}
                        />
                    ))}
                </div>

                <div className="rounded-2xl bg-neutral-50 p-4 text-xs sm:text-sm text-neutral-700 space-y-1">
                    <p className="font-bold text-neutral-800">Como ler estes números</p>
                    <p>
                        Este é o antigo funil de <strong>propostas</strong> de{" "}
                        {proposalSectorLabel.toLowerCase()}, contadas pelo estado em que
                        se encontram (data de submissão, {periodLabel.toLowerCase()}).
                    </p>
                    <p>
                        As etapas <strong>não são exclusivas entre si</strong> — a mesma
                        proposta pode ser contada em mais do que uma — e por isso não
                        somam o total do primeiro cartão.
                    </p>
                </div>
            </div>
        </div>
    );
}
