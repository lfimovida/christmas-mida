import { Head, Link, usePage } from "@inertiajs/react";
import { useEffect, useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { ActionRow, Card, FOCUS_RING, KpiTile, WithAside } from "@/Components/ui/v2";
import { openMida } from "@/Components/Mida/openEvent";
import { formatCountPt, formatNumberPt } from "@/lib/formatPt";
import { cn } from "@/lib/utils";

// LF-1687 (Plataforma 2.0, C1) — a página inicial 2.0 do CEO (Figma «Screen
// 2.0 / Início · CEO», 231-7768; demo LF-1687/demo-inicio-ceo.html).
//
// Só se chega aqui com HOME_V2_CEO_ENABLED e PLATFORM_V2_SHELL_ENABLED ligadas
// (HomepageController): a banda 2.0 já diz «Bom dia, <nome>» e a data, por isso
// a página não repete a saudação (decisão Q3 a, 17/11). Tudo o que está aqui
// vem de `ceoHome` (App\Services\Home\CeoHomeData): um bloco ausente (null) é
// um bloco que este utilizador não pode abrir, e não se desenha.
//
// Blocos, pela ordem do Figma: B2 três indicadores com linha de tendência;
// B3 «Só tu podes decidir» (motor «Precisa de ti», LF-1710); B4/B5 gráficos de
// 6 meses; na coluna lateral B6 o cartão da Mida e B7 o Top 3 do mês anterior.
// Duas colunas a partir de 1024 px; abaixo, uma só, com o cartão da Mida logo
// a seguir aos indicadores (Alinhamento 2.0). Fora da v1: B8 (a Mida a agir
// sozinha, AG7 LF-1716).

// Alvo de toque de 44 px no telemóvel sem mexer no layout: a folga vertical
// cresce para fora da linha (margem negativa) e desaparece a partir de `sm`.
const TAP_LINK = cn(
    "inline-flex items-center rounded-lg -my-3.5 py-3.5 hover:underline sm:my-0 sm:py-0",
    FOCUS_RING,
);

const MIDA_PORTRAIT = "/mida/avatar/mida-fab.png";

/** «51.872 €», «2,87 M€» (pt-PT: ponto nos milhares, como os painéis — lib/formatPt). */
export function money(value) {
    const n = Number(value ?? 0);
    if (!Number.isFinite(n)) return "—";
    if (Math.abs(n) >= 1_000_000) return `${formatNumberPt(n / 1_000_000, { min: 2, max: 2 })} M€`;
    return `${formatNumberPt(n, { min: 0, max: 0 })} €`;
}

/** «08:30» em Lisboa, a hora do cartão da Mida. */
export function lisbonTime(date = new Date()) {
    try {
        return new Intl.DateTimeFormat("pt-PT", { hour: "2-digit", minute: "2-digit", hourCycle: "h23", timeZone: "Europe/Lisbon" }).format(date);
    } catch {
        return `${String(date.getHours()).padStart(2, "0")}:${String(date.getMinutes()).padStart(2, "0")}`;
    }
}

/** As linhas do bloco B3: os grupos do motor, já pela ordem do spec (CeoHomeData::inSpecOrder), achatados. */
export function needsYouRows(needsYou) {
    const groups = Array.isArray(needsYou?.groups) ? needsYou.groups : [];
    return groups.flatMap((g) => (Array.isArray(g.items) ? g.items : []).map((item) => ({ ...item, group: g.key })));
}

export default function CeoHome({ auth, ceoHome }) {
    const data = ceoHome ?? {};
    const { premiums, credit, wallet, needsYou, mida, top, monthName } = data;
    const hasAside = Boolean(mida || top);

    return (
        <AuthenticatedLayout user={auth?.user} news={false}>
            <Head title="Página inicial" />
            <div className="mx-auto w-full max-w-screen-2xl px-4 py-4 sm:px-8 sm:py-6 lg:px-10">
                <h1 className="sr-only">Página inicial</h1>
                <WithAside
                    asideLabel="Mida e ranking"
                    aside={
                        hasAside ? (
                            <>
                                {mida && <MidaCard mida={mida} className="hidden lg:block" />}
                                {top && <TopCard top={top} />}
                            </>
                        ) : null
                    }
                >
                    <Tiles premiums={premiums} credit={credit} wallet={wallet} monthName={monthName} />
                    {mida && <MidaCard mida={mida} className="lg:hidden" />}
                    {needsYou && <DecideCard needsYou={needsYou} />}
                    {(premiums || credit) && (
                        <div className="grid grid-cols-1 gap-3 sm:gap-4 md:grid-cols-2">
                            {premiums && <ChartCard title="Prémios de seguros" data={premiums} monthName={monthName} />}
                            {credit && <ChartCard title="Crédito escriturado" data={credit} monthName={monthName} />}
                        </div>
                    )}
                </WithAside>
            </div>
        </AuthenticatedLayout>
    );
}

// ── B2 · indicadores ───────────────────────────────────────────────────────
function Tiles({ premiums, credit, wallet, monthName }) {
    const tiles = [];
    if (premiums) {
        tiles.push(
            <KpiTile
                key="premiums"
                label={<Link href={premiums.url} className={TAP_LINK}>Prémios de seguros</Link>}
                value={money(premiums.ytd)}
                note={`${money(premiums.month)} em ${monthName}`}
                trend={premiums.months?.map((m) => m.value)}
            />,
        );
    }
    if (credit) {
        tiles.push(
            <KpiTile
                key="credit"
                label={<Link href={credit.url} className={TAP_LINK}>Crédito escriturado</Link>}
                value={money(credit.rolling12)}
                note={`Meta ${money(credit.target)} por consultor · últimos 12 meses`}
                trend={credit.months?.map((m) => m.value)}
            />,
        );
    }
    if (wallet) {
        tiles.push(
            <KpiTile
                key="wallet"
                label={<Link href={wallet.url} className={TAP_LINK}>Carteira</Link>}
                value={`${formatCountPt(wallet.policies)} ${wallet.policies === 1 ? "apólice" : "apólices"}`}
                note={
                    wallet.overdue ? (
                        <Link href={wallet.overdue.url} className={cn(TAP_LINK, "text-fg-secondary")}>
                            {formatCountPt(wallet.overdue.policies)} em atraso de pagamento
                        </Link>
                    ) : undefined
                }
                trend={wallet.trend}
            />,
        );
    }
    if (tiles.length === 0) return null;
    return (
        <section aria-label="Indicadores" className="grid grid-cols-1 gap-3 sm:gap-4 md:grid-cols-3">
            {tiles}
        </section>
    );
}

// ── B3 · «Só tu podes decidir» ─────────────────────────────────────────────
function DecideCard({ needsYou }) {
    const rows = needsYouRows(needsYou);
    return (
        <Card title="Só tu podes decidir" subtitle="Abres, confirmas, segue." aside={rows.length > 0 ? rows.length : undefined}>
            {rows.length > 0 ? (
                <ul className="divide-y divide-line-subtle">
                    {rows.map((row) => (
                        <ActionRow
                            key={`${row.group}:${row.subjectType ?? ""}:${row.subjectId ?? ""}`}
                            title={row.title}
                            description={row.subtitle}
                            actionLabel={row.actionLabel}
                            href={row.url}
                        />
                    ))}
                </ul>
            ) : (
                <EmptyLine icon="✓">Nada à espera de si. Bom trabalho.</EmptyLine>
            )}
        </Card>
    );
}

// ── B4 / B5 · gráficos de 6 meses ──────────────────────────────────────────
function ChartCard({ title, data, monthName }) {
    const months = Array.isArray(data.months) ? data.months : [];
    const values = months.map((m) => Number(m.value) || 0);
    const max = Math.max(0, ...values);
    const current = values.length ? values[values.length - 1] : 0;
    const delta = typeof data.deltaPct === "number" ? data.deltaPct : null;
    const down = delta !== null && delta < 0;
    return (
        <Card
            title={
                <Link href={data.url} className={cn(TAP_LINK, "font-normal text-fg-secondary")}>
                    {title} · por mês
                </Link>
            }
        >
            {max <= 0 ? (
                <EmptyLine icon="–">Ainda sem produção nestes meses.</EmptyLine>
            ) : (
                <>
                    <p className="text-3xl font-semibold leading-9 tracking-tight text-fg-primary">
                        {money(current)}
                        {delta !== null && (
                            <span
                                className={cn("ml-2 whitespace-nowrap text-sm font-medium", down ? "text-fg-negative" : "text-fg-positive")}
                                title={`${monthName} até hoje vs. os mesmos dias de ${data.previousMonthName}`}
                            >
                                <span aria-hidden="true">{down ? "▼" : "▲"} </span>
                                <span className="sr-only">{down ? "desceu" : "subiu"} </span>
                                {Math.abs(delta)}% vs. {data.previousMonthName}
                            </span>
                        )}
                    </p>
                    <div
                        role="img"
                        aria-label={months.map((m) => `${m.label}: ${money(m.value)}`).join(", ")}
                        className="mt-4 flex h-36 items-end gap-2.5"
                    >
                        {months.map((m, i) => {
                            const last = i === months.length - 1;
                            const pct = Math.max(4, Math.round((values[i] / max) * 100));
                            return (
                                <div key={m.key} className="flex h-full min-w-0 flex-1 flex-col items-center justify-end gap-1.5">
                                    <span
                                        title={money(m.value)}
                                        style={{ height: `${pct}%` }}
                                        className={cn("block w-full rounded-t-lg", last ? "bg-chart-bar-active" : "bg-chart-bar")}
                                    />
                                    <span className={cn("text-xs leading-4", last ? "font-semibold text-fg-primary" : "text-fg-tertiary")}>{m.label}</span>
                                </div>
                            );
                        })}
                    </div>
                </>
            )}
        </Card>
    );
}

// ── B6 · a Mida ────────────────────────────────────────────────────────────
// «Ouvir» fala com a mesma permissão de voz do widget da Mida: a prop
// partilhada `midaVoice` (MidaAccess::voiceForUser, MIDA_VOICE_ROLES). Sem ela
// o botão não aparece, mesmo que o navegador saiba falar.
export function canListen(midaVoice, browserCanSpeak) {
    return midaVoice === true && browserCanSpeak === true;
}

function MidaCard({ mida, className }) {
    const midaVoice = usePage().props?.midaVoice === true;
    const [text, setText] = useState("");
    const [browserCanSpeak, setBrowserCanSpeak] = useState(false);
    useEffect(() => {
        setBrowserCanSpeak(typeof window !== "undefined" && "speechSynthesis" in window);
    }, []);
    const canSpeak = canListen(midaVoice, browserCanSpeak);

    const speak = () => {
        if (!canSpeak) return;
        const utterance = new window.SpeechSynthesisUtterance(mida.summary);
        utterance.lang = "pt-PT";
        window.speechSynthesis.cancel();
        window.speechSynthesis.speak(utterance);
    };
    const submit = (e) => {
        e.preventDefault();
        const asked = text.trim();
        if (asked === "") return;
        openMida(asked);
        setText("");
    };

    return (
        <Card
            className={className}
            title={
                <span className="inline-flex items-center gap-2.5">
                    <img src={MIDA_PORTRAIT} alt="" aria-hidden="true" className="h-10 w-10 rounded-full object-cover" />
                    <span>Mida · {lisbonTime()}</span>
                </span>
            }
            aside={
                canSpeak ? (
                    <button
                        type="button"
                        onClick={speak}
                        className={cn(
                            "inline-flex min-h-11 items-center justify-center rounded-full bg-action-secondary px-4 text-sm font-semibold text-fg-primary hover:bg-action-secondary-hover sm:min-h-8",
                            FOCUS_RING,
                        )}
                    >
                        Ouvir
                    </button>
                ) : undefined
            }
        >
            <p className="text-sm leading-6 text-fg-primary">{mida.summary}</p>
            <ul className="mt-3 divide-y divide-line-subtle overflow-hidden rounded-lg border border-line-subtle">
                {(mida.questions ?? []).map((q) => (
                    <li key={q}>
                        <button
                            type="button"
                            onClick={() => openMida(q)}
                            className={cn(
                                "flex min-h-11 w-full items-center justify-between gap-3 bg-surface-raised px-3.5 py-2.5 text-start text-sm text-fg-primary hover:bg-surface-muted",
                                FOCUS_RING,
                            )}
                        >
                            <span>{q}</span>
                            <span aria-hidden="true" className="text-fg-secondary">›</span>
                        </button>
                    </li>
                ))}
            </ul>
            <form onSubmit={submit} className="mt-3 flex items-center gap-2 rounded-full bg-surface-muted py-1 pl-4 pr-1">
                <input
                    type="text"
                    value={text}
                    onChange={(e) => setText(e.target.value)}
                    placeholder="Pede à Mida…"
                    aria-label="Pede à Mida"
                    className="min-h-9 min-w-0 flex-1 border-0 bg-transparent p-0 text-sm text-fg-primary placeholder:text-fg-tertiary focus:ring-0"
                />
                <button
                    type="submit"
                    aria-label="Enviar"
                    className={cn(
                        "inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-action-selected text-fg-inverse hover:bg-action-selected/90 sm:h-9 sm:w-9",
                        FOCUS_RING,
                    )}
                >
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                        <path d="m22 2-7 20-4-9-9-4z" />
                        <path d="M22 2 11 13" />
                    </svg>
                </button>
            </form>
        </Card>
    );
}

// ── B7 · Top 3 do mês anterior ─────────────────────────────────────────────
function TopCard({ top }) {
    const rows = Array.isArray(top.rows) ? top.rows : [];
    return (
        <Card title={`Top 3 · ${top.monthName} · seguros`}>
            {rows.length > 0 ? (
                <ol className="divide-y divide-line-subtle">
                    {rows.map((r, i) => (
                        <li key={`${i}-${r.name}`} className="flex items-center justify-between gap-3 py-2.5 text-sm">
                            <span className="min-w-0 truncate text-fg-primary">{r.name}</span>
                            <span className="shrink-0 font-semibold text-fg-primary">{money(r.value)}</span>
                        </li>
                    ))}
                </ol>
            ) : (
                <p className="py-2 text-sm text-fg-secondary">Sem vendas registadas em {top.monthName}.</p>
            )}
            <Link href={top.url} className={cn(TAP_LINK, "mt-3 text-sm font-medium text-fg-primary")}>
                Ver ranking
            </Link>
        </Card>
    );
}

function EmptyLine({ icon, children }) {
    return (
        <p className="flex items-center gap-2.5 py-2 text-sm text-fg-secondary">
            <span aria-hidden="true" className="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-surface-positive-subtle text-fg-positive">
                {icon}
            </span>
            {children}
        </p>
    );
}
