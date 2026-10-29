import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import Pagination from "@/Components/Pagination";
import { Button } from "@/Components/ui/button";
import { fieldClass } from "@/lib/fieldStyles";
import { formatarCurrency } from "@/lib/format-currency";
import { cn } from "@/lib/utils";

// LF-1404 — histórico das simulações internas (seguros e crédito) do próprio
// e, para quem tem estrutura (DE/DDJ/CN…), da equipa. Só o resumo: os dados
// do cliente ficam no detalhe, que só o autor abre.

const INSURANCE_TYPES = {
    vp: "Vida Pleno",
    vh: "Vida Habitação",
    health: "Saúde",
    "personal-accidents": "Acidentes Pessoais",
};

const formatDate = (value) => {
    if (!value) return "—";
    try {
        return new Date(value).toLocaleString("pt-PT", {
            day: "2-digit",
            month: "2-digit",
            year: "numeric",
            hour: "2-digit",
            minute: "2-digit",
        });
    } catch {
        return value;
    }
};

const typeName = (row) =>
    row.kind === "credit" ? `Crédito · ${row.type}` : `Seguro · ${INSURANCE_TYPES[row.type] || row.type}`;

const resumo = (row) => {
    if (row.kind === "credit") {
        const parts = [];
        if (row.amount !== null) parts.push(`Montante ${formatarCurrency(row.amount)}`);
        if (row.term_years) parts.push(`${row.term_years} ${row.term_years === 1 ? "ano" : "anos"}`);
        return parts.join(" · ") || "—";
    }
    const parts = [];
    if (row.amount !== null) parts.push(`Prémio ${formatarCurrency(row.amount)}`);
    // LF-100572 — `simulations.capital` is stored as text («150000»). Only a
    // plain number is formatted: «150.000» would read as 150 €, so anything
    // else is shown as typed.
    if (row.capital) {
        const capital = String(row.capital);
        parts.push(`Capital ${/^\d+$/.test(capital) ? formatarCurrency(Number(capital)) : capital}`);
    }
    return parts.join(" · ") || "—";
};

export default function SimulationsHistory({ auth, simulations, summary = [], members = [], filters = {}, canSeeInsurance = true, network = false }) {
    const [form, setForm] = useState({
        membro: filters.membro ?? "",
        tipo: filters.tipo ?? "all",
        de: filters.de ?? "",
        ate: filters.ate ?? "",
    });
    const hasTeam = members.length > 0;
    const rows = simulations?.data ?? [];

    // Filtrar parte do formulário; mudar de página parte dos filtros que o
    // servidor aplicou (um campo mexido e não submetido não entra).
    const apply = (overrides = {}, base = form) => {
        const params = { ...base, ...overrides };
        Object.keys(params).forEach((k) => {
            if (params[k] === "" || params[k] === null) delete params[k];
        });
        router.get(route("simulations.history"), params, { preserveState: true, preserveScroll: true });
    };

    const submit = (e) => {
        e.preventDefault();
        apply();
    };

    const totals = summary.reduce(
        (acc, s) => ({ insurance: acc.insurance + s.insurance, credit: acc.credit + s.credit, total: acc.total + s.total }),
        { insurance: 0, credit: 0, total: 0 },
    );

    return (
        <>
            <Head title="Histórico de simulações" />
            <AuthenticatedLayout
                user={auth.user}
                header={<h2 className="font-semibold text-xl text-neutral-900 leading-tight">Histórico de simulações</h2>}
            >
                <div className="py-12">
                    <div className="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
                        <div className="bg-white shadow-sm sm:rounded-lg p-6 text-neutral-900">
                            <h1 className="text-3xl font-bold text-primary mb-2">Histórico de simulações</h1>
                            <p className="text-sm text-neutral-700 mb-6">
                                {network
                                    ? "As simulações feitas na rede nos simuladores internos. Estas simulações não entram no Centro de Leads."
                                    : hasTeam
                                      ? "As simulações feitas por si e pela sua equipa nos simuladores internos. Estas simulações não entram no Centro de Leads."
                                      : "As simulações que fez nos simuladores internos. Estas simulações não entram no Centro de Leads."}
                            </p>

                            {/* LF-100572 — five columns from 768 px cut «Seguros e crédito» to «Seguros». */}
                            <form onSubmit={submit} className="grid gap-4 md:grid-cols-2 xl:grid-cols-5 items-end" aria-label="Filtros">
                                {hasTeam && (
                                    <label className="block text-sm font-medium text-neutral-800">
                                        Membro
                                        <select
                                            className={cn(fieldClass(), "mt-1 pr-10")}
                                            value={form.membro}
                                            onChange={(e) => setForm({ ...form, membro: e.target.value })}
                                        >
                                            <option value="">{network ? "Toda a rede" : "Toda a equipa"}</option>
                                            {members.map((m) => (
                                                <option key={m.id} value={m.id}>
                                                    {m.id === auth.user.id ? `${m.name} (eu)` : m.name}
                                                </option>
                                            ))}
                                        </select>
                                    </label>
                                )}
                                {canSeeInsurance && (
                                    <label className="block text-sm font-medium text-neutral-800">
                                        Tipo
                                        <select
                                            className={cn(fieldClass(), "mt-1 pr-10")}
                                            value={form.tipo}
                                            onChange={(e) => setForm({ ...form, tipo: e.target.value })}
                                        >
                                            <option value="all">Seguros e crédito</option>
                                            <option value="insurance">Seguros</option>
                                            <option value="credit">Crédito</option>
                                        </select>
                                    </label>
                                )}
                                <label className="block text-sm font-medium text-neutral-800">
                                    De
                                    <input
                                        type="date"
                                        className={cn(fieldClass(), "mt-1")}
                                        value={form.de}
                                        onChange={(e) => setForm({ ...form, de: e.target.value })}
                                    />
                                </label>
                                <label className="block text-sm font-medium text-neutral-800">
                                    Até
                                    <input
                                        type="date"
                                        className={cn(fieldClass(), "mt-1")}
                                        value={form.ate}
                                        onChange={(e) => setForm({ ...form, ate: e.target.value })}
                                    />
                                </label>
                                <Button type="submit">Filtrar</Button>
                            </form>
                        </div>

                        {hasTeam && (
                            <div className="bg-white shadow-sm sm:rounded-lg p-6 text-neutral-900">
                                <h2 className={cn("text-xl font-bold text-primary", network ? "mb-1" : "mb-4")}>Contagens por pessoa no período</h2>
                                {network && (
                                    <p className="text-sm text-neutral-700 mb-4">Só aparecem as pessoas com simulações no período.</p>
                                )}
                                <div className="overflow-x-auto">
                                    <table className="min-w-full text-sm">
                                        <thead>
                                            <tr className="border-b border-neutral-100 text-left text-neutral-700">
                                                <th scope="col" className="py-2 pr-4 font-semibold">Pessoa</th>
                                                {canSeeInsurance && <th scope="col" className="py-2 pr-4 font-semibold text-right">Seguros</th>}
                                                <th scope="col" className="py-2 pr-4 font-semibold text-right">Crédito</th>
                                                <th scope="col" className="py-2 font-semibold text-right">Total</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {summary.length === 0 && (
                                                <tr>
                                                    <td colSpan={canSeeInsurance ? 4 : 3} className="py-4 text-center text-neutral-700">
                                                        Ninguém fez simulações no período escolhido.
                                                    </td>
                                                </tr>
                                            )}
                                            {summary.map((s) => (
                                                <tr key={s.user_id} className="border-b border-neutral-100">
                                                    <td className="py-2 pr-4">
                                                        <button
                                                            type="button"
                                                            className="text-primary hover:underline text-left"
                                                            onClick={() => {
                                                                // LF-100572 — the select follows the list, so
                                                                // the next «Filtrar» keeps this person.
                                                                const next = { ...form, membro: String(s.user_id) };
                                                                setForm(next);
                                                                apply({}, next);
                                                            }}
                                                        >
                                                            {s.name}
                                                        </button>
                                                    </td>
                                                    {canSeeInsurance && <td className="py-2 pr-4 text-right tabular-nums">{s.insurance}</td>}
                                                    <td className="py-2 pr-4 text-right tabular-nums">{s.credit}</td>
                                                    <td className="py-2 text-right tabular-nums font-semibold">{s.total}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                        {summary.length > 1 && (
                                            <tfoot>
                                                <tr className="font-semibold">
                                                    <td className="py-2 pr-4">Total</td>
                                                    {canSeeInsurance && <td className="py-2 pr-4 text-right tabular-nums">{totals.insurance}</td>}
                                                    <td className="py-2 pr-4 text-right tabular-nums">{totals.credit}</td>
                                                    <td className="py-2 text-right tabular-nums">{totals.total}</td>
                                                </tr>
                                            </tfoot>
                                        )}
                                    </table>
                                </div>
                            </div>
                        )}

                        <div className="bg-white shadow-sm sm:rounded-lg p-6 text-neutral-900">
                            <h2 className="text-xl font-bold text-primary mb-4">
                                Simulações {simulations?.total ? `(${simulations.total})` : ""}
                            </h2>
                            {rows.length === 0 ? (
                                <p className="text-neutral-700 py-6 text-center">Não existem simulações no período escolhido.</p>
                            ) : (
                                <ul className="space-y-3">
                                    {rows.map((row) => (
                                        <li
                                            key={row.key}
                                            className="border-2 border-neutral-100 rounded-lg p-4 flex flex-col md:flex-row md:items-center md:justify-between gap-3"
                                        >
                                            <div>
                                                <p className="font-bold text-primary">{typeName(row)}</p>
                                                <p className="text-sm text-neutral-700">
                                                    {formatDate(row.created_at)}
                                                    {hasTeam && row.user_name ? ` · ${row.user_name}` : ""}
                                                </p>
                                                <p className="text-sm text-neutral-700">{resumo(row)}</p>
                                            </div>
                                            {row.can_open && (
                                                <Link
                                                    href={route("simulation.view", row.id)}
                                                    className="text-sm font-bold text-primary hover:underline whitespace-nowrap"
                                                >
                                                    Ver detalhes
                                                </Link>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <Pagination
                                className="mt-6"
                                page={simulations?.current_page ?? 1}
                                pageCount={simulations?.last_page ?? 1}
                                onPageChange={(page) => apply({ page }, filters)}
                            />
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
