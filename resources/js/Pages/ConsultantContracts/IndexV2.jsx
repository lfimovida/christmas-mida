import React, { useEffect, useRef, useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, router, usePage } from "@inertiajs/react";
import { Search } from "lucide-react";
import Pagination from "@/Components/Pagination";
import { Card, FOCUS_RING, KpiTile, StatusPill, WithAside } from "@/Components/ui/v2";
import { paginate, readPageParam, withPageParam } from "@/lib/clientPagination";
import { syncUrlAfterInertiaNavigation } from "@/lib/inertiaUrl";
import { formatMoneyPt } from "@/lib/formatPt";
import { cn } from "@/lib/utils";
import {
    STATUS_CHIP,
    firstThings,
    initials,
    kpiTiles,
    listQuery,
    productionText,
    roleSingular,
    statusPill,
} from "@/Components/ConsultantContracts/v2/contractsModel";

// LF-1701 (Plataforma 2.0, D9, página 1) — «Contratos dos consultores» 2.0
// (Figma Ecrãs 4 231-8036; demo LF-1701/demo-rede.html). O controlador só
// manda para aqui com NETWORK_V2_ENABLED; a rota, o middleware, a lista e os
// filtros (nome, estado, cargo) são os de /painel/consulta-contratos.
//
// ≥ 1024 px: 4 indicadores numa linha, tabela (principal) + coluna lateral.
// < 1024 px: a coluna lateral passa para baixo; < 768 px a tabela vira cartões.
// Sem «Enviar para assinatura» (decisão 1 do card: não há assinatura digital).

const PAGE_SIZE = 25;
const money = (v) => formatMoneyPt(Number(v) || 0);

const CHIP =
    "inline-flex min-h-11 items-center justify-center rounded-full border px-4 text-sm font-medium transition-colors duration-150 motion-reduce:transition-none";
const CHIP_ON = "border-transparent bg-action-primary text-fg-on-accent";
const CHIP_OFF = "border-line-subtle bg-surface-raised text-fg-primary hover:bg-surface-muted";
const PRIMARY_ACTION =
    "inline-flex min-h-11 items-center justify-center rounded-full bg-action-primary px-4 text-sm font-semibold text-fg-on-accent transition-colors duration-150 motion-reduce:transition-none hover:bg-action-primary-hover";
const SECONDARY_ACTION =
    "inline-flex min-h-11 items-center justify-center rounded-full bg-action-secondary px-4 text-sm font-semibold text-fg-primary transition-colors duration-150 motion-reduce:transition-none hover:bg-action-secondary-hover";

export default function ConsultantContractsIndexV2({ consultants = [], counts = {}, tiles = {}, filters = {}, statuses = [], roles = [] }) {
    const {
        props: { auth },
        url,
    } = usePage();
    const [nome, setNome] = useState(filters.nome || "");
    const firstRender = useRef(true);
    const [page, setPage] = useState(() => (typeof window === "undefined" ? 1 : readPageParam(window.location.search)));
    const listTopRef = useRef(null);

    const visit = (changes) => {
        setPage(1);
        router.get(route("consultant-contracts.index"), listQuery({ ...filters, nome }, changes), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        const handle = setTimeout(() => visit({ nome }), 350);
        return () => clearTimeout(handle);
    }, [nome]);

    const pageData = paginate(consultants, page, PAGE_SIZE);
    useEffect(() => syncUrlAfterInertiaNavigation(url, router, (href) => withPageParam(href, pageData.page)), [url, pageData.page]);

    const handlePageChange = (next) => {
        setPage(next);
        const top = listTopRef.current;
        if (top?.scrollIntoView) {
            const reduce = window.matchMedia?.("(prefers-reduced-motion: reduce)")?.matches;
            top.scrollIntoView({ behavior: reduce ? "auto" : "smooth", block: "start" });
        }
    };

    const estado = filters.estado || null;
    const cargo = filters.cargo || null;
    const foco = filters.foco || null;
    const chips = [{ value: null, label: "Todos", count: counts.total }, ...statuses.map((s) => ({ value: s, label: STATUS_CHIP[s] || s, count: counts[s] }))];
    const todo = firstThings(tiles);

    return (
        <AuthenticatedLayout user={auth?.user}>
            <Head title="Contratos dos consultores" />
            <div className="mx-auto w-full max-w-screen-2xl px-4 py-4 sm:px-8 sm:py-6 lg:px-10" data-testid="contratos-v2">
                <header className="mb-4 sm:mb-6">
                    <h1 className="text-2xl font-semibold leading-tight text-fg-primary sm:text-3xl">Contratos dos consultores</h1>
                </header>

                <section aria-label="Indicadores" className="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-4 xl:grid-cols-4">
                    {kpiTiles(tiles).map((t) => (
                        <KpiTile key={t.key} data-kpi={t.key} label={t.label} value={t.value} note={t.note} />
                    ))}
                </section>

                <WithAside
                    className="mt-3 sm:mt-4"
                    asideLabel="O que fazer primeiro"
                    aside={
                        <>
                            <Card title="O que fazer primeiro" data-testid="contratos-v2-primeiro">
                                {todo.length === 0 ? (
                                    <p className="text-sm text-fg-secondary">Nada por tratar: ninguém com produção este mês está sem contrato.</p>
                                ) : (
                                    <ul className="divide-y divide-line-subtle">
                                        {todo.map((item) => (
                                            <li key={item.key} className="flex items-center justify-between gap-3 py-3 first:pt-0 last:pb-0">
                                                <div className="min-w-0">
                                                    <p className="text-sm font-semibold text-fg-primary">{item.title}</p>
                                                    <p className="text-xs text-fg-secondary">{item.text}</p>
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() => visit({ estado: null, cargo: null, foco: null, ...item.query })}
                                                    className={cn(item.primary ? PRIMARY_ACTION : SECONDARY_ACTION, "shrink-0", FOCUS_RING)}
                                                    aria-label={`Ver: ${item.title}`}
                                                >
                                                    Ver
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </Card>
                            <Card title="Contratos com a L&F">
                                <p className="text-sm leading-6 text-fg-secondary">
                                    São os contratos de mediação entre a L&F e cada consultor, diretor de equipa e diretor distrital júnior. O
                                    ficheiro é carregado na ficha de cada pessoa; ao carregá-lo, o contrato fica finalizado.
                                </p>
                            </Card>
                        </>
                    }
                >
                    <Card
                        title="Contratos"
                        subtitle={`${consultants.length} de ${tiles.library_total ?? counts.total ?? consultants.length} pessoas`}
                        data-testid="contratos-v2-lista"
                    >
                        <div className="mb-3 flex flex-col gap-2 lg:flex-row lg:items-center">
                            <label className="relative block lg:w-72">
                                <span className="sr-only">Procurar pelo nome</span>
                                <Search size={18} aria-hidden="true" className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-fg-secondary" />
                                <input
                                    type="search"
                                    value={nome}
                                    onChange={(e) => setNome(e.target.value)}
                                    placeholder="Procurar por nome"
                                    className={cn(
                                        "min-h-11 w-full rounded-full border border-line-subtle bg-surface-raised pl-10 pr-4 text-sm text-fg-primary placeholder:text-fg-secondary",
                                        FOCUS_RING,
                                    )}
                                />
                            </label>
                            {roles.length > 0 && (
                                <label className="block">
                                    <span className="sr-only">Cargo</span>
                                    <select
                                        value={cargo || ""}
                                        onChange={(e) => visit({ cargo: e.target.value || null })}
                                        className={cn("min-h-11 w-full rounded-full border border-line-subtle bg-surface-raised px-4 text-sm text-fg-primary lg:w-auto", FOCUS_RING)}
                                    >
                                        <option value="">Todos os cargos</option>
                                        {roles.map((r) => (
                                            <option key={r.value} value={r.value}>
                                                {r.label}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                            )}
                        </div>
                        <div className="mb-3 flex flex-wrap gap-2" role="group" aria-label="Estado do contrato">
                            {chips.map((chip) => {
                                const active = !foco && (chip.value || null) === estado;
                                return (
                                    <button
                                        key={chip.label}
                                        type="button"
                                        aria-pressed={active}
                                        onClick={() => visit({ estado: chip.value })}
                                        className={cn(CHIP, active ? CHIP_ON : CHIP_OFF, FOCUS_RING)}
                                    >
                                        {chip.label}
                                        {typeof chip.count === "number" && <span className="ml-1.5 text-xs opacity-80">{chip.count}</span>}
                                    </button>
                                );
                            })}
                        </div>
                        {foco && (
                            <p role="status" className="mb-3 flex flex-wrap items-center gap-3 rounded-2xl bg-surface-caution-subtle px-4 py-3 text-sm text-fg-caution">
                                <span>A ver quem tem produção este mês e não tem o contrato finalizado.</span>
                                <button type="button" onClick={() => visit({ foco: null })} className={cn("font-semibold underline", FOCUS_RING)}>
                                    Ver todos
                                </button>
                            </p>
                        )}

                        <div ref={listTopRef} className="scroll-mt-4" />
                        {consultants.length === 0 ? (
                            <p className="py-10 text-center text-sm text-fg-secondary">Ninguém encontrado com estes filtros.</p>
                        ) : (
                            <>
                                <ContractsTable rows={pageData.items} />
                                <ContractsCards rows={pageData.items} />
                                <Pagination className="mt-4" page={pageData.page} pageCount={pageData.pageCount} range={pageData} onPageChange={handlePageChange} />
                            </>
                        )}
                    </Card>
                </WithAside>
            </div>
        </AuthenticatedLayout>
    );
}

function Avatar({ name }) {
    return (
        <span aria-hidden="true" className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-surface-muted text-xs font-semibold text-fg-primary">
            {initials(name)}
        </span>
    );
}

function Production({ row }) {
    const p = productionText(row, money);
    return (
        <span className={cn("tabular-nums", p.empty && "text-fg-secondary")}>
            {p.empty ? <span aria-label="Sem produção este mês">—</span> : p.main}
            {p.sub && <span className="block text-xs text-fg-secondary">{p.sub}</span>}
        </span>
    );
}

export function ContractsTable({ rows }) {
    return (
        <table className="hidden w-full text-sm md:table" data-testid="contratos-v2-tabela">
            <thead>
                <tr className="border-b border-line-subtle text-left text-xs text-fg-secondary">
                    <th scope="col" className="py-2 pr-3 font-medium">Pessoa</th>
                    <th scope="col" className="py-2 pr-3 font-medium">Cargo</th>
                    <th scope="col" className="py-2 pr-3 font-medium">Código</th>
                    <th scope="col" className="py-2 pr-3 text-right font-medium">Produção este mês</th>
                    <th scope="col" className="py-2 font-medium">Contrato</th>
                </tr>
            </thead>
            <tbody>
                {rows.map((c) => {
                    const pill = statusPill(c.status);
                    return (
                        <tr key={c.id} className="border-b border-line-subtle last:border-0 hover:bg-surface-muted">
                            <td className="py-2.5 pr-3">
                                <Link href={route("consultant-contracts.show", c.id)} className={cn("flex items-center gap-3 rounded-lg", FOCUS_RING)}>
                                    <Avatar name={c.name} />
                                    <span className="min-w-0 truncate font-semibold text-fg-primary">{c.name}</span>
                                </Link>
                            </td>
                            <td className="py-2.5 pr-3 text-fg-primary">{roleSingular(c)}</td>
                            <td className="py-2.5 pr-3 tabular-nums text-fg-secondary">{c.agent_code || "—"}</td>
                            <td className="py-2.5 pr-3 text-right">
                                <Production row={c} />
                            </td>
                            <td className="py-2.5">
                                <StatusPill tone={pill.tone} dot>
                                    {pill.label}
                                </StatusPill>
                            </td>
                        </tr>
                    );
                })}
            </tbody>
        </table>
    );
}

export function ContractsCards({ rows }) {
    return (
        <ul className="flex flex-col divide-y divide-line-subtle md:hidden" data-testid="contratos-v2-cartoes">
            {rows.map((c) => {
                const pill = statusPill(c.status);
                return (
                    <li key={c.id}>
                        <Link href={route("consultant-contracts.show", c.id)} className={cn("block rounded-2xl py-3", FOCUS_RING)}>
                            <span className="flex items-center gap-3">
                                <Avatar name={c.name} />
                                <span className="min-w-0 truncate font-semibold text-fg-primary">{c.name}</span>
                            </span>
                            <dl className="mt-2 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
                                <dt className="text-fg-secondary">Cargo</dt>
                                <dd className="text-right text-fg-primary">{roleSingular(c)}</dd>
                                <dt className="text-fg-secondary">Código</dt>
                                <dd className="text-right tabular-nums text-fg-primary">{c.agent_code || "—"}</dd>
                                <dt className="text-fg-secondary">Produção</dt>
                                <dd className="text-right">
                                    <Production row={c} />
                                </dd>
                                <dt className="text-fg-secondary">Contrato</dt>
                                <dd className="text-right">
                                    <StatusPill tone={pill.tone} dot>
                                        {pill.label}
                                    </StatusPill>
                                </dd>
                            </dl>
                        </Link>
                    </li>
                );
            })}
        </ul>
    );
}
