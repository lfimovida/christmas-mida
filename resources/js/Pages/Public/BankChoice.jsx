// BankChoice.jsx — página pública "Simulações e Comparações" (LF-100065).
//
// O cliente chega pelo link do email do relatório, compara os bancos do
// cenário que a GC enviou (vistas Mensal / Anual / Até ao fim do empréstimo,
// as mesmas fórmulas do mapa interno via @/lib/simulationMap), abre a FINE de
// cada banco, seleciona uma coluna e confirma "Avançar com a escolha do banco
// X". A confirmação regista a escolha e o processo avança para "Banco
// Selecionado". Depois de confirmada, a página fica em modo leitura — mudanças
// passam pela Gestora de Crédito.
import React, { useEffect, useMemo, useState } from "react";
import { router, usePage } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";
import { SIM_VIEWS, simBuildView, simScenarioFromBackend } from "@/lib/simulationMap";
import { financingTypeLabel } from "@/lib/financingTypes";

// Nomes de exibição — o mapa guarda os bancos em maiúsculas.
const DISPLAY = {
    BANKINTER: "Bankinter",
    SANTANDER: "Santander",
    NOVOBANCO: "Novobanco",
    MILLENNIUM: "Millennium",
    ABANCA: "Abanca",
    EUROBIC: "EuroBic",
    ATUAL: "Atual",
};
const displayBank = (name) => DISPLAY[String(name || "").toUpperCase()] || name;

// LF-1143 — num telemóvel (< 640 px, o `sm` do Tailwind) a grelha de bancos
// dá lugar a UM banco de cada vez. Lê-se no cliente (matchMedia); no servidor
// e nos testes de renderização estática fica `false`, ou seja, a grelha de
// sempre — `compact` (prop) força um ou outro.
const COMPACT_QUERY = "(max-width: 639px)";
const mediaOf = (win) => (win && typeof win.matchMedia === "function" ? win.matchMedia(COMPACT_QUERY) : null);

// Valor à partida lido do ecrã (não `false` e corrigido depois), para o
// telemóvel não pintar a tabela primeiro.
export function initialCompact(win) {
    return !!mediaOf(win)?.matches;
}

// Segue as mudanças do ecrã; devolve a função que desliga a escuta.
export function subscribeCompact(win, onChange) {
    const mq = mediaOf(win);
    if (!mq) return () => {};
    const update = () => onChange(!!mq.matches);
    update();
    mq.addEventListener?.("change", update);
    return () => mq.removeEventListener?.("change", update);
}

export function useCompactLayout(forced) {
    const win = typeof window === "undefined" ? undefined : window;
    const [narrow, setNarrow] = useState(() => initialCompact(win));
    useEffect(() => subscribeCompact(win, setNarrow), []);
    return forced === null || forced === undefined ? narrow : !!forced;
}

// Separador aberto à partida: o banco escolhido; senão o primeiro que se pode
// escolher (a coluna «Atual» e os bancos sem FINE não são opções); senão o 1.º.
export function compactDefaultIndex(banks, selectedBankName, selectable) {
    const chosen = banks.findIndex((b) => selectedBankName && b === selectedBankName);
    if (chosen >= 0) return chosen;
    const first = banks.findIndex((b) => selectable(b));
    return first >= 0 ? first : 0;
}

// Traz o separador ativo para a parte visível do tablist (a seta para a
// direita num separador meio escondido não fazia scroll). Mexe SÓ no scroll
// horizontal do tablist — scrollIntoView puxava também a página quando a lista
// está abaixo da dobra. Ref de callback: corre quando o separador passa a ser o
// ativo. O tablist é `relative`, logo offsetLeft é medido a partir dele.
export const TAB_SCROLL_MARGIN = 4; // = px-1 do tablist: o anel de foco não é cortado
export function scrollTabIntoView(el) {
    const list = el && el.parentElement;
    if (!list) return;
    const left = el.offsetLeft;
    const right = left + el.offsetWidth;
    if (left - TAB_SCROLL_MARGIN < list.scrollLeft) {
        list.scrollLeft = Math.max(0, left - TAB_SCROLL_MARGIN);
    } else if (right + TAB_SCROLL_MARGIN > list.scrollLeft + list.clientWidth) {
        list.scrollLeft = right + TAB_SCROLL_MARGIN - list.clientWidth;
    }
}

// Navegação por setas entre separadores (WAI-ARIA tabs).
export function nextTabIndex(key, current, count) {
    if (key === "ArrowRight") return (current + 1) % count;
    if (key === "ArrowLeft") return (current - 1 + count) % count;
    if (key === "Home") return 0;
    if (key === "End") return count - 1;
    return null;
}

// Tecla num separador: muda o ativo e passa-lhe o foco (o foco já traz o
// separador à vista; o ref faz o mesmo quando a mudança vem de um clique).
export function handleTabKey(e, current, count, select, focusTab) {
    const n = nextTabIndex(e.key, current, count);
    if (n === null) return false;
    e.preventDefault();
    select(n);
    focusTab(n);
    return true;
}

// A fila de separadores (um por banco). Sem hooks: recebe tudo por props.
export function CompactTabs({ banks, active, selectedBankName, highlighted, onSelect, focusTab }) {
    const tabId = (n) => `bc-tab-${n}`;
    const focus = focusTab || ((n) => {
        if (typeof document !== "undefined") document.getElementById(tabId(n))?.focus();
    });
    return (
        <div
            role="tablist"
            aria-label="Bancos"
            onKeyDown={(e) => handleTabKey(e, active, banks.length, onSelect, focus)}
            className="relative flex gap-2 overflow-x-auto pt-1 px-1 pb-2"
        >
            {banks.map((b, bi) => (
                <button
                    key={bi}
                    id={tabId(bi)}
                    ref={bi === active ? scrollTabIntoView : undefined}
                    type="button"
                    role="tab"
                    aria-selected={bi === active}
                    aria-controls="bc-panel"
                    tabIndex={bi === active ? 0 : -1}
                    onClick={() => onSelect(bi)}
                    className={`shrink-0 min-h-[44px] rounded-full px-4 text-sm font-black ${
                        b === selectedBankName
                            ? "bg-green-600 text-white"
                            : bi === active
                                ? "bg-black text-white"
                                : highlighted === b
                                    ? "bg-[#E2A90C] text-black"
                                    : "bg-neutral-100 text-neutral-700"
                    } ${bi === active ? "ring-2 ring-black ring-offset-2" : ""}`}
                >
                    {displayBank(b)}
                </button>
            ))}
        </div>
    );
}

// O cartão de UM banco (telemóvel). Sem hooks: recebe tudo por props.
export function CompactBankCard({ bank, index, rows, fineHref, isPseudo, locked, canPick, picked, highlighted, selectedBankName, onPick, panelId, tabId }) {
    return (
        <div
            id={panelId}
            role="tabpanel"
            aria-labelledby={tabId}
            className={`rounded-2xl p-4 ${highlighted === bank ? (selectedBankName ? "bg-green-100" : "bg-[#E2A90C]/25") : "bg-neutral-50"}`}
        >
            <p className="text-base font-black text-black mb-2">{displayBank(bank)}</p>
            <dl>
                {rows.map((row, i) => {
                    const val = row.values[index];
                    return (
                        <div key={`${row.kind}${i}`} className="flex items-baseline justify-between gap-3 py-1.5 border-b border-neutral-200 last:border-0">
                            <dt className={`text-sm ${row.highlight ? "font-black text-black" : "text-neutral-700"}`}>{row.label}</dt>
                            <dd className={`text-sm text-right ${row.highlight ? "font-black text-black" : "text-neutral-800"}`}>
                                {val || (row.kind === "t" ? "— (total incompleto)" : "—")}
                            </dd>
                        </div>
                    );
                })}
            </dl>
            <div className="mt-4 flex flex-col gap-2">
                {fineHref ? (
                    <a
                        href={fineHref}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="min-h-[44px] inline-flex items-center justify-center rounded-full border-2 border-[#7A5B00] text-[#7A5B00] text-sm font-black"
                    >
                        Ver FINE
                    </a>
                ) : !isPseudo ? (
                    <span className="text-xs text-neutral-500 text-center">Sem FINE</span>
                ) : null}
                {!locked && canPick && (
                    <button
                        type="button"
                        onClick={() => onPick(bank)}
                        aria-label={`Selecionar ${displayBank(bank)}`}
                        aria-pressed={picked === bank}
                        className={`min-h-[44px] rounded-full text-sm font-black ${picked === bank ? "bg-[#E2A90C] text-black" : "bg-black text-white"}`}
                    >
                        {picked === bank ? "Escolhido" : "Escolher"}
                    </button>
                )}
            </div>
        </div>
    );
}

export default function BankChoice({
    token,
    processNumber,
    clientName = null,
    financingType = null,
    // M1 — a página lê o mapa AO VIVO e o mapa muda a cada gravação da GC.
    // `sentAt` é a data em que o relatório foi ENVIADO; `figuresAsOf` a data a
    // que os números desta página dizem respeito. Eram a mesma etiqueta ("Data
    // de Análise", com a data de envio), o que afirmava que estes números eram
    // os do PDF que o cliente tem no email — e podiam já não ser.
    sentAt = null,
    figuresAsOf = null,
    figuresChangedSinceSent = false,
    // LF-100112: todos os cenários preenchidos chegam ao cliente. `scenarios` é
    // a lista; `defaultScenarioIndex` a aba mostrada primeiro (a que a GC
    // enviou). Os props antigos `scenario`/`scenarioLabel`/`finesByBank`
    // mantêm-se como recuo, para a página continuar a funcionar caso o backend
    // ainda não envie a lista (composição com outros PRs).
    scenarios = null,
    defaultScenarioIndex = 0,
    scenario = null,
    scenarioLabel = null,
    finesByBank = {},
    selectedBankName = null,
    selectedAt = null,
    isClosed = false,
    // LF-100127: o processo foi concluído — o servidor não manda nada do
    // processo (nem nome, nem mapa, nem FINEs) e a página diz só isso.
    linkUnavailable = false,
    // A simulação que este link identifica já não existe (o separador foi
    // apagado, ou aquele índice passou a ser outro cenário). Nunca se mostra
    // outra no lugar dela — ver BankChoiceController::show (M2).
    scenarioUnavailable = false,
    pseudoBank = "ATUAL",
    // Vista aberta de início (a mesma ideia do defaultScenarioIndex: qual dos
    // separadores abre primeiro). Por omissão a dos custos de escritura, como
    // sempre; explícita para que a página possa ser renderizada e verificada em
    // qualquer das vistas.
    defaultView = "primeiroMes",
    // LF-1143: força a vista de um banco de cada vez (true) ou a grelha (false);
    // `null` = decide o ecrã (< 640 px).
    compact = null,
}) {
    const isCompact = useCompactLayout(compact);
    const [mobileBankIdx, setMobileBankIdx] = useState(null);
    const { errors } = usePage().props;
    const [view, setView] = useState(defaultView);
    const [picked, setPicked] = useState(null); // bank_name da coluna selecionada
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [busy, setBusy] = useState(false);

    // A lista de cenários a mostrar. Recuo para os props antigos (um só cenário)
    // quando `scenarios` não vem, para nunca ficar em branco.
    const scenarioList = useMemo(() => {
        if (Array.isArray(scenarios) && scenarios.length > 0) return scenarios;
        if (scenario) return [{ ...scenario, finesByBank, label: scenarioLabel }];
        return [];
    }, [scenarios, scenario, finesByBank, scenarioLabel]);

    // O cliente pode alternar entre os cenários preenchidos. A escolha em curso
    // (`picked`) é reposta ao mudar de cenário — um banco escolhido num cenário
    // não deve seguir para outro.
    const [activeScenarioIdx, setActiveScenarioIdx] = useState(() =>
        Math.min(Math.max(defaultScenarioIndex || 0, 0), Math.max(scenarioList.length - 1, 0))
    );
    const selectScenario = (idx) => {
        setActiveScenarioIdx(idx);
        setPicked(null);
    };

    const activeScenario = scenarioList[activeScenarioIdx] || scenarioList[0] || null;
    const activeFines = activeScenario?.finesByBank || {};
    // LF-1090: só há "cenário" a nomear quando existe mais do que um preenchido.
    const activeLabel = scenarioList.length > 1 ? (activeScenario?.label ?? null) : null;
    // Um banco tem FINE quando o nome da coluna é uma chave de activeFines
    // (LF-100234: usado tanto na nota de "total incompleto" como no portão de
    // seleção, para nunca poderem divergir sobre qual banco tem FINE).
    // LF-100380: pela COLUNA (nome sem espaços à volta, em maiúsculas — a
    // mesma comparação de SimulationMapService::selectableBanksInScenario), não
    // pelo banco: «CGD» e «CGD – Aquisição + obras» são duas ofertas, cada uma
    // com a sua FINE, e a canónica deixava uma coluna sem FINE usar a da outra.
    const colKey = (name) => String(name ?? "").trim().toUpperCase();
    const bankHasFine = (bankName) =>
        Object.keys(activeFines || {}).some((k) => colKey(k) === colKey(bankName));
    // LF-1467: o «Ver FINE» só existe numa coluna com números, mas um banco que
    // JÁ enviou a FINE e cuja coluna está vazia não é «ainda não enviou a FINE»
    // na nota do total incompleto: aí conta qualquer FINE do banco nesta aba.
    const bankSentFine = (bankName) => Array.isArray(activeScenario?.banksWithFine)
        ? activeScenario.banksWithFine.some((k) => colKey(k) === colKey(bankName))
        : bankHasFine(bankName);

    // Estado do editor a partir do payload do backend (mesma conversão do mapa
    // interno) e tabela totalmente calculada para a vista ativa.
    const scenarioState = useMemo(
        () => (activeScenario ? simScenarioFromBackend(activeScenario, activeScenario.loan_amount || "") : null),
        [activeScenario]
    );
    // A nota do "total incompleto" diz "ainda não enviou a FINE" aos bancos
    // sem FINE associada, em vez de pedir à GC que complete campos que não
    // tem (08/09).
    const table = useMemo(
        () => (scenarioState
            ? simBuildView(scenarioState, view, { hasFine: bankSentFine })
            : null),
        [scenarioState, view, activeFines]
    );

    const banks = table?.banks || [];
    const locked = !!selectedBankName || isClosed;
    // A coluna realçada: a escolha registada, ou a seleção em curso.
    const highlighted = selectedBankName || picked;

    // Uma coluna de banco só é uma OPÇÃO quando tem valores próprios de
    // comparação. As colunas herdadas do processo (valor de aquisição / do
    // empréstimo), a proveniência do seguro e o próprio nome não contam — uma
    // coluna sem números não é uma proposta a escolher. Espelha
    // SimulationMapService::bankColumnHasValue() (o servidor recusa a escolha na
    // mesma base; aqui é só para não a deixar clicável).
    const INHERITED_BANK_KEYS = ["bank_name", "seguro_vida_fonte", "impostos_escritura_fonte", "valor_aquisicao", "loan_amount"];
    const bankHasValue = (bankName) => {
        const col = (activeScenario?.banks || []).find(b => b.bank_name === bankName);
        if (!col) return false;
        return Object.entries(col).some(([key, value]) =>
            !INHERITED_BANK_KEYS.includes(key) && value != null && String(value).trim() !== "");
    };

    // "ATUAL" é a coluna da situação atual do cliente, nunca uma opção a
    // escolher. A comparação é insensível a maiúsculas: o backend recusa a
    // escolha por comparação em maiúsculas, por isso uma coluna gravada como
    // "Atual" ficaria clicável aqui e rejeitada do outro lado.
    const isPseudoBank = (bank) =>
        String(bank || "").trim().toUpperCase() === String(pseudoBank || "").trim().toUpperCase();
    // Um banco sem FINE não é uma opção a escolher (LF-100234) — a nota de
    // "total incompleto" já avisa disso, mas até aqui continuava clicável. O
    // servidor recusa a escolha pela mesma ausência em
    // SimulationMapService::finesForScenario().
    const selectable = (bank) => !locked && !isPseudoBank(bank) && bankHasValue(bank) && bankHasFine(bank);

    const confirmChoice = () => {
        setConfirmOpen(false);
        setBusy(true);
        router.post(route("public.bank-choice.choose", { token }), {
            bank_name: picked,
            // A aba em que o cliente estava — o servidor guarda qual foi.
            scenario_index: activeScenario?.index ?? null,
        }, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    };

    // As linhas em falta na coluna que o cliente está a escolher, na vista atual.
    // A escolha não fica bloqueada — o cliente pode querer esse banco de qualquer
    // forma — mas nunca se confirma uma escolha sem dizer que a comparação que a
    // sustenta está incompleta.
    const pickedMissing = (table?.incomplete || []).find(e => e.bank === picked)?.missing || [];

    const colCls = (bank) =>
        highlighted === bank
            ? selectedBankName
                ? "bg-green-100"
                : "bg-accent/25"
            : "";

    // Um só rodapé partilhado (variante credit) para as duas formas da página.
    const footer = <GuestFooter variant="credit" />;

    if (linkUnavailable) {
        return (
            <div className="min-h-screen bg-neutral-100 flex flex-col font-sans">
                <SeoHead title="Simulações e comparações" noindex />
                <div className="flex-1 w-full px-4 py-8 sm:py-12">
                    <div className="mx-auto w-full max-w-xl rounded-2xl bg-white shadow-[0_12px_40px_rgba(0,0,0,0.08)] px-5 sm:px-10 py-8 sm:py-10">
                        <div className="mb-5">
                            <ApplicationLogo className="h-10" />
                        </div>
                        <h1 className="text-black font-black text-lg sm:text-2xl">Este link já não está disponível</h1>
                        <p className="mt-4 text-sm text-neutral-700">
                            O processo a que este link diz respeito já foi concluído, pelo que as simulações e as
                            FINE deixaram de estar acessíveis por esta via. Para qualquer esclarecimento, contacte a
                            sua Gestora de Crédito.
                        </p>
                    </div>
                </div>
                {footer}
            </div>
        );
    }

    return (
        <div className="min-h-screen bg-neutral-100 flex flex-col font-sans">
            <SeoHead title="Simulações e comparações" noindex />

            <div className="flex-1 w-full px-4 py-8 sm:py-12">
                <div className="mx-auto w-full max-w-6xl rounded-2xl bg-white shadow-[0_12px_40px_rgba(0,0,0,0.08)] px-5 sm:px-10 py-8 sm:py-10">
                    {/* Cabeçalho: título à esquerda, dados do processo à direita (XD). */}
                    <div className="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-6">
                        <div>
                            <div className="mb-5">
                                <ApplicationLogo className="h-10" />
                            </div>
                            <div className="inline-block bg-accent px-5 py-2 rounded-r-full -ml-5 sm:-ml-10 pl-5 sm:pl-10">
                                <h1 className="text-accent-foreground font-black text-xl sm:text-2xl">Simulações e Comparações</h1>
                            </div>
                            <h2 className="text-black font-black text-lg sm:text-2xl mt-4 max-w-md">
                                Escolhe o banco onde preferes fazer o teu empréstimo:
                            </h2>
                        </div>
                        <div className="flex flex-col items-start lg:items-end gap-2">
                            {financingType && (
                                <span className="bg-accent text-black text-sm font-bold rounded-full px-4 py-2">{financingTypeLabel(financingType)}</span>
                            )}
                            <span className="bg-accent text-black text-sm font-bold rounded-full px-4 py-2">
                                Número do Processo: <strong>{processNumber}</strong>
                            </span>
                            {clientName && (
                                <span className="bg-accent text-black text-sm font-bold rounded-full px-4 py-2">
                                    Nome Completo: <strong>{clientName}</strong>
                                </span>
                            )}
                            {sentAt && (
                                <span className="bg-accent text-black text-sm font-bold rounded-full px-4 py-2">
                                    Relatório enviado a: <strong>{sentAt}</strong>
                                </span>
                            )}
                            {figuresAsOf && (
                                <span className="bg-accent text-black text-sm font-bold rounded-full px-4 py-2">
                                    Valores atualizados a: <strong>{figuresAsOf}</strong>
                                </span>
                            )}
                        </div>
                    </div>

                    {/* Estado: escolha registada / processo concluído. */}
                    {selectedBankName && (
                        <div className="mt-6 flex items-center gap-2 bg-green-50 border border-green-200 rounded-2xl px-4 py-3">
                            <span className="w-2.5 h-2.5 rounded-full bg-green-500 shrink-0" />
                            <p className="text-sm text-green-800">
                                A tua escolha — <strong>{displayBank(selectedBankName)}</strong> — foi registada
                                {selectedAt ? <> em <strong>{selectedAt}</strong></> : null}. A nossa equipa vai avançar com o processo.
                                Para alterares a escolha, contacta a tua Gestora de Crédito.
                            </p>
                        </div>
                    )}
                    {!selectedBankName && isClosed && (
                        <div className="mt-6 bg-neutral-50 border border-neutral-100 rounded-2xl px-4 py-3">
                            <p className="text-sm text-neutral-700">Este processo já foi concluído — a escolha já não está disponível.</p>
                        </div>
                    )}
                    {/* M1 — o mapa foi editado depois do email. Esta página
                        mostra sempre os valores atuais (é contra eles que a
                        escolha é validada), e é isso que se diz, em vez de os
                        apresentar debaixo da data de envio como se fossem os
                        do PDF anexo. */}
                    {figuresChangedSinceSent && (
                        <div className="mt-6 bg-amber-50 border border-amber-300 rounded-2xl px-4 py-3">
                            <p className="text-sm text-amber-900">
                                As simulações foram atualizadas pela tua Gestora de Crédito depois de te enviarmos o
                                relatório{sentAt ? <> de <strong>{sentAt}</strong></> : null}. Esta página mostra sempre
                                os valores mais recentes{figuresAsOf ? <> (a <strong>{figuresAsOf}</strong>)</> : null},
                                por isso podem ser diferentes dos do PDF que recebeste por email — são estes que valem.
                            </p>
                        </div>
                    )}
                    {errors?.bank_name && (
                        <div className="mt-6 bg-red-50 border border-red-200 rounded-2xl px-4 py-3">
                            <p className="text-sm text-red-700">{errors.bank_name}</p>
                        </div>
                    )}

                    {scenarioUnavailable ? (
                        <div className="mt-8 bg-amber-50 border border-amber-300 rounded-2xl px-4 py-6 text-center">
                            <p className="text-sm text-amber-900">
                                Esta simulação já não está disponível — contacta-nos, por favor. A tua Gestora de
                                Crédito volta a enviar-te a comparação atualizada.
                            </p>
                        </div>
                    ) : !activeScenario || banks.length === 0 ? (
                        <div className="mt-8 bg-neutral-50 rounded-2xl px-4 py-6 text-center">
                            <p className="text-sm text-neutral-700">
                                As simulações ainda não estão disponíveis. A tua Gestora de Crédito entrará em contacto em breve.
                            </p>
                        </div>
                    ) : (
                        <>
                            {/* Seletor de cenário — só quando há mais do que um cenário
                                preenchido (LF-1090 / LF-100112). Num processo de cenário
                                único não aparece: o cliente vê a comparação diretamente. */}
                            {scenarioList.length > 1 && (
                                <div className="mt-8">
                                    <p className="text-xs font-bold uppercase tracking-wide text-neutral-600 mb-2">Cenários</p>
                                    <div className="flex flex-wrap gap-2">
                                        {scenarioList.map((sc, idx) => (
                                            <button
                                                key={idx}
                                                type="button"
                                                onClick={() => selectScenario(idx)}
                                                className={`px-4 py-2 rounded-full text-sm font-bold transition-colors ${
                                                    idx === activeScenarioIdx ? "bg-accent text-black" : "bg-neutral-50 text-neutral-700 hover:bg-neutral-100"
                                                }`}
                                            >
                                                {sc.label || `Cenário ${idx + 1}`}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            )}

                            {/* Vistas */}
                            <div className={`flex flex-wrap gap-2 ${scenarioList.length > 1 ? "mt-4" : "mt-8"}`}>
                                {SIM_VIEWS.map((v) => (
                                    <button
                                        key={v.key}
                                        type="button"
                                        onClick={() => setView(v.key)}
                                        className={`px-4 py-2 rounded-full text-sm font-bold transition-colors ${
                                            view === v.key ? "bg-black text-white" : "bg-neutral-50 text-neutral-700 hover:bg-neutral-100"
                                        }`}
                                    >
                                        {v.label}
                                    </button>
                                ))}
                            </div>

                            {(table?.title || activeLabel) && (
                                <div className="mt-4 flex flex-wrap items-center gap-2">
                                    {table?.title && (
                                        <p className="text-sm font-bold text-neutral-800">{table.title}</p>
                                    )}
                                    {/* O cenário só é nomeado quando existe mais do que um
                                        preenchido — num processo de cenário único não há
                                        "cenários" a mostrar (LF-1090). */}
                                    {activeLabel && (
                                        <span className="text-xs font-bold text-accent-ink bg-accent/20 rounded-full px-3 py-1">
                                            {activeLabel}
                                        </span>
                                    )}
                                </div>
                            )}

                            {/* Tabela comparativa — clicar numa coluna seleciona o banco. */}
                            {/* Largura mínima como no mapa interno: com muitos bancos a
                                tabela ganha scroll horizontal em vez de espremer as
                                colunas até partir (LF-1092). */}
                            {isCompact && banks.length > 0 && (() => {
                                // LF-1143: um banco de cada vez. Separadores com os
                                // bancos e, por baixo, o cartão do banco ativo.
                                const mi = Math.min(
                                    mobileBankIdx ?? compactDefaultIndex(banks, selectedBankName, selectable),
                                    banks.length - 1
                                );
                                const bank = banks[mi];
                                const rowsOf = [
                                    ...table.expenseRows.map((r) => ({ ...r, kind: "e" })),
                                    ...table.totalRows.map((r) => ({ ...r, kind: "t" })),
                                    ...table.rateRows.map((r) => ({ ...r, kind: "r" })),
                                ];
                                const tabId = (n) => `bc-tab-${n}`;
                                return (
                                    <div className="mt-3" data-testid="bank-choice-compact">
                                        <CompactTabs
                                            banks={banks}
                                            active={mi}
                                            selectedBankName={selectedBankName}
                                            highlighted={highlighted}
                                            onSelect={setMobileBankIdx}
                                        />
                                        <CompactBankCard
                                            bank={bank}
                                            index={mi}
                                            rows={rowsOf}
                                            fineHref={activeFines?.[bank] ? route("public.bank-choice.fine", { token, fineId: activeFines[bank] }) : null}
                                            isPseudo={isPseudoBank(bank)}
                                            locked={locked}
                                            canPick={selectable(bank)}
                                            picked={picked}
                                            highlighted={highlighted}
                                            selectedBankName={selectedBankName}
                                            onPick={setPicked}
                                            panelId="bc-panel"
                                            tabId={`bc-tab-${mi}`}
                                        />
                                    </div>
                                );
                            })()}
                            {!isCompact && (
                            <div className="mt-3 overflow-x-auto">
                                <table className="w-full border-separate min-w-[640px]" style={{ borderSpacing: "6px 6px" }}>
                                    <thead>
                                        <tr>
                                            <th className="text-left text-sm font-black text-black px-2 py-2 min-w-[150px]">Bancos</th>
                                            {banks.map((bank, bi) => (
                                                <th key={bi} className="min-w-[110px]">
                                                    <button
                                                        type="button"
                                                        disabled={!selectable(bank)}
                                                        onClick={() => setPicked(bank)}
                                                        className={`w-full rounded-lg px-3 py-2 text-sm font-black transition-colors ${
                                                            highlighted === bank
                                                                ? selectedBankName
                                                                    ? "bg-green-600 text-accent-foreground"
                                                                    : "bg-accent text-black"
                                                                : isPseudoBank(bank)
                                                                    ? "bg-neutral-100 text-neutral-600"
                                                                    : "bg-neutral-50 text-neutral-900 hover:bg-accent/40"
                                                        } ${selectable(bank) ? "cursor-pointer" : "cursor-default"}`}
                                                    >
                                                        {displayBank(bank)}
                                                    </button>
                                                </th>
                                            ))}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {table.expenseRows.map((row, i) => (
                                            <tr key={`e${i}`}>
                                                <td className="text-sm text-neutral-800 px-2 py-1.5">{row.label}</td>
                                                {row.values.map((val, j) => (
                                                    <td key={j} className={`text-center text-sm text-neutral-900 rounded-lg px-2 py-1.5 bg-neutral-50 ${colCls(banks[j])}`}>
                                                        {val || "—"}
                                                    </td>
                                                ))}
                                            </tr>
                                        ))}
                                        {table.totalRows.map((row, i) => (
                                            <tr key={`t${i}`}>
                                                <td className={`text-sm px-2 py-1.5 ${row.highlight ? "font-black text-black" : "text-neutral-800"}`}>{row.label}</td>
                                                {row.values.map((val, j) => (
                                                    <td
                                                        key={j}
                                                        className={`text-center text-sm rounded-lg px-2 py-2 ${
                                                            row.highlight
                                                                ? `font-black ${highlighted === banks[j] ? (selectedBankName ? "bg-green-600 text-white" : "bg-accent text-black") : "bg-accent/70 text-black"}`
                                                                : `text-neutral-900 bg-neutral-50 ${colCls(banks[j])}`
                                                        }`}
                                                    >
                                                        {/* Um total só aparece quando TODAS as parcelas de que
                                                            depende estão preenchidas. Sem isso mostra-se "—" e
                                                            diz-se o que falta: um "0,00€" aqui fazia um banco
                                                            parecer mais barato do que outro por causa de uma
                                                            célula por preencher. */}
                                                        {val || (
                                                            <span className="inline-flex flex-col items-center leading-tight">
                                                                <span>—</span>
                                                                <span className="text-xs font-normal">
                                                                    total incompleto
                                                                </span>
                                                            </span>
                                                        )}
                                                    </td>
                                                ))}
                                            </tr>
                                        ))}
                                        {table.rateRows.map((row, i) => (
                                            <tr key={`r${i}`}>
                                                <td className="text-sm text-neutral-800 px-2 py-1.5">{row.label}</td>
                                                {row.values.map((val, j) => (
                                                    <td key={j} className={`text-center text-sm text-neutral-900 rounded-lg px-2 py-1.5 bg-neutral-50 ${colCls(banks[j])}`}>
                                                        {val || "—"}
                                                    </td>
                                                ))}
                                            </tr>
                                        ))}
                                        {/* FINE oficial por banco. A linha aparece SEMPRE: um
                                            banco sem FINE associada mostra o estado por
                                            extenso, em vez de desaparecer (ou de partir o
                                            alinhamento da tabela) — LF-1092 / anotação #30. */}
                                        <tr>
                                            <td className="text-sm text-neutral-800 px-2 py-1.5">FINE do banco</td>
                                            {banks.map((bank, bi) => (
                                                <td key={bi} className={`text-center rounded-lg px-2 py-1.5 bg-neutral-50 ${colCls(bank)}`}>
                                                    {activeFines?.[bank] ? (
                                                        <a
                                                            href={route("public.bank-choice.fine", { token, fineId: activeFines[bank] })}
                                                            target="_blank"
                                                            rel="noopener noreferrer"
                                                            className="text-sm font-bold text-accent-ink underline"
                                                        >
                                                            Ver FINE
                                                        </a>
                                                    ) : isPseudoBank(bank) ? (
                                                        <span className="text-sm text-neutral-600">—</span>
                                                    ) : (
                                                        <span className="text-xs text-neutral-600">Sem FINE</span>
                                                    )}
                                                </td>
                                            ))}
                                        </tr>
                                        {/* Seleciona a tua opção */}
                                        {!locked && (
                                            <tr>
                                                <td className="text-sm font-black text-black px-2 py-2">Seleciona a tua opção</td>
                                                {banks.map((bank, bi) => (
                                                    <td key={bi} className="text-center px-2 py-2">
                                                        {selectable(bank) ? (
                                                            <button
                                                                type="button"
                                                                onClick={() => setPicked(bank)}
                                                                aria-label={`Selecionar ${displayBank(bank)}`}
                                                                className="inline-flex items-center justify-center w-10 h-8 rounded-full bg-black"
                                                            >
                                                                <span className={`w-4 h-4 rounded-lg ${picked === bank ? "bg-accent" : "bg-white"}`} />
                                                            </button>
                                                        ) : (
                                                            <span className="text-sm text-neutral-600">—</span>
                                                        )}
                                                    </td>
                                                ))}
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>
                            )}

                            {/* Ressalva da vista "Até fim do empréstimo": o total é
                                calculado mantendo a mensalidade do período inicial
                                até ao fim do prazo (#190 review H-2). */}
                            {/* Colunas cujo total foi suprimido por lhe faltar uma
                                parcela — dito por extenso, com o nome da linha em
                                falta. Sem este aviso o cliente comparava um total
                                completo com um total a que faltava, por exemplo, o
                                Seguro de Vida (que fica em branco de propósito
                                quando a cotação automática falha). */}
                            {table.incompleteNote && (
                                <p className="text-xs text-amber-900 bg-amber-50 border border-amber-300 rounded-lg px-3 py-2 mt-3">
                                    {table.incompleteNote}
                                </p>
                            )}

                            {table.caveat && (
                                <p className="text-xs text-neutral-700 bg-neutral-50 border border-neutral-100 rounded-lg px-3 py-2 mt-3">
                                    {table.caveat}
                                </p>
                            )}

                            {/* Confirmar */}
                            {!locked && (
                                <div className="flex justify-end mt-4">
                                    <Button variant="primary" size="lg"
                                        type="button"
                                        disabled={!picked || busy}
                                        onClick={() => setConfirmOpen(true)}
                                    >
                                        {/* Sem toUpperCase: o nome tem de sair como o design o escreve
                                            (Bankinter, Santander) — igual à coluna e ao diálogo. */}
                                        Avançar com a escolha do banco {picked ? displayBank(picked) : "…"}
                                    </Button>
                                </div>
                            )}
                        </>
                    )}

                    {/* Disclaimer (XD) */}
                    <p className="text-xs text-neutral-600 mt-8">
                        O nosso mapa de simulações serve apenas para fins ilustrativos e não substitui a informação oficial presente na FINE.
                    </p>
                </div>
            </div>

            {footer}

            {/* Dialog de confirmação — nunca window.confirm. Modal partilhado
                (LF-100369 B4): Esc e clique fora = Cancelar, nunca a meio do pedido. */}
            <Modal
                show={confirmOpen}
                onClose={() => setConfirmOpen(false)}
                closeable={!busy}
                maxWidth="md"
                labelledBy="bank-choice-confirm-title"
                describedBy="bank-choice-confirm-desc"
                panelClassName="mb-0 p-6"
            >
                        <h3 id="bank-choice-confirm-title" className="text-lg font-black text-neutral-900 mb-3">Confirmar a escolha?</h3>
                        <p id="bank-choice-confirm-desc" className="text-sm text-neutral-600 mb-4">
                            Vais avançar com o teu empréstimo no banco <strong>{displayBank(picked)}</strong>
                            {activeLabel ? <> no cenário <strong>{activeLabel}</strong></> : null}. A escolha fica
                            registada e a nossa equipa é avisada — para a alterares depois, terás de contactar a tua Gestora de Crédito.
                        </p>
                        {pickedMissing.length > 0 && (
                            <p className="text-sm text-neutral-800 bg-warning-light border border-warning/30 rounded-2xl px-3 py-2 mb-4">
                                Atenção: a comparação desta coluna está incompleta — falta{" "}
                                <strong>{pickedMissing.join(", ")}</strong>. O custo total ainda não pode ser
                                comparado com o dos outros bancos. Se preferires, fala primeiro com a tua
                                Gestora de Crédito.
                            </p>
                        )}
                        <div className="flex flex-col-reverse sm:flex-row justify-end gap-2">
                            <Button variant="secondary" size="lg"
                                type="button"
                                onClick={() => setConfirmOpen(false)}
                            >
                                Cancelar
                            </Button>
                            <Button
                                type="button"
                                variant="primary"
                                size="lg"
                                onClick={confirmChoice}
                                disabled={busy}
                            >
                                Confirmar escolha
                            </Button>
                        </div>
            </Modal>
        </div>
    );
}
