import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link } from "@inertiajs/react";
import { useState } from "react";

// LF-1654 — as datas chegam em ISO (Y-m-d); mostradas como dd/mm/aaaa.
export const formatIsoDate = (iso) => {
    if (!iso) return "—";
    const [y, m, d] = String(iso).split("-");
    return d && m && y ? `${d}/${m}/${y}` : iso;
};

export const daysLeftLabel = (days) => {
    if (days === null || days === undefined) return "—";
    if (days === 0) return "Expirou hoje";
    if (days < 0) return Math.abs(days) === 1 ? "Expirou há 1 dia" : `Expirou há ${Math.abs(days)} dias`;
    return days === 1 ? "1 dia" : `${days} dias`;
};

const headerCell = "px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider";

function RenewalTable({ title, description, rows, emptyText, showExpiry = true, badgeClass }) {
    return (
        <div className="bg-white rounded-lg shadow-sm overflow-hidden mb-6">
            <div className="px-6 py-4 border-b border-neutral-100">
                <h3 className="text-lg font-semibold text-neutral-900">
                    {title}{" "}
                    <span className={`ml-1 inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ${badgeClass}`}>
                        {rows.length}
                    </span>
                </h3>
                <p className="text-neutral-600 text-sm">{description}</p>
            </div>
            {rows.length > 0 ? (
                <div className="overflow-x-auto">
                    <table className="min-w-full divide-y divide-neutral-100">
                        <thead className="bg-neutral-50">
                            <tr>
                                <th className={headerCell}>Nome</th>
                                <th className={headerCell}>Cargo</th>
                                <th className={headerCell}>Data do Curso</th>
                                {showExpiry && <th className={headerCell}>Expira em</th>}
                                {showExpiry && <th className={headerCell}>Dias</th>}
                                <th className={headerCell}></th>
                            </tr>
                        </thead>
                        <tbody className="bg-white divide-y divide-neutral-100">
                            {rows.map((row) => (
                                <tr key={row.id} className="hover:bg-neutral-50">
                                    <td className="px-6 py-4 whitespace-nowrap text-sm font-medium text-neutral-900">{row.name}</td>
                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-neutral-600">{row.role || "—"}</td>
                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-neutral-600">{formatIsoDate(row.course_on)}</td>
                                    {showExpiry && (
                                        <td className="px-6 py-4 whitespace-nowrap text-sm text-neutral-600">{formatIsoDate(row.expires_on)}</td>
                                    )}
                                    {showExpiry && (
                                        <td className="px-6 py-4 whitespace-nowrap text-sm text-neutral-900">{daysLeftLabel(row.days_left)}</td>
                                    )}
                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-right">
                                        {/* A data do curso edita-se na ficha da pessoa (LF-1411): quem gere a equipa e a Diretora Financeira (LF-1654). */}
                                        <Link href={route("staff.edit", row.id)} className="text-primary font-medium hover:underline">
                                            Abrir ficha
                                        </Link>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : (
                <p className="px-6 py-6 text-sm text-neutral-600">{emptyText}</p>
            )}
        </div>
    );
}

export default function PdeadsEligible({ auth, consultants, renewals }) {
    const items = consultants.data ?? [];
    const [renewalStatus, setRenewalStatus] = useState("all");
    const [renewalSearch, setRenewalSearch] = useState("");
    const normalizeSearch = (value) =>
        String(value ?? "")
            .normalize("NFD")
            .replace(/[\u0300-\u036f]/g, "")
            .toLocaleLowerCase("pt-PT");
    const search = normalizeSearch(renewalSearch.trim());
    const matchesSearch = (row) => normalizeSearch(row.name).includes(search);
    const expired = (renewals?.expired ?? []).filter(matchesSearch);
    const expiring = (renewals?.expiring ?? []).filter(matchesSearch);
    const undated = (renewals?.undated ?? []).filter(matchesSearch);
    const validityMonths = renewals?.validity_months ?? 12;
    const warningDays = renewals?.warning_days ?? 60;

    return (
        <>
            <Head title="Consultores Elegíveis para PDEADS" />
            <AuthenticatedLayout
                user={auth.user}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Consultores Elegíveis para PDEADS
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-6xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-6">
                            <h1 className="text-3xl font-bold text-primary mb-1">
                                Consultores Elegíveis para PDEADS
                            </h1>
                            <p className="text-neutral-600 text-sm">
                                Consultores que atingiram 5 ou mais apólices ativas e estão elegíveis para o curso PDEADS.
                            </p>
                        </div>

                        <div className="bg-white rounded-lg shadow-sm overflow-hidden">
                            {items.length > 0 ? (
                                <>
                                    <div className="overflow-x-auto">
                                    <table className="min-w-full divide-y divide-neutral-100">
                                        <thead className="bg-neutral-50">
                                            <tr>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                    Nome
                                                </th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                    Email
                                                </th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                    Data de Elegibilidade
                                                </th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                    Apólices Ativas
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-neutral-100">
                                            {items.map((consultant) => (
                                                <tr key={consultant.id} className="hover:bg-neutral-50">
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm font-medium text-neutral-900">
                                                        {consultant.name}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-neutral-600">
                                                        {consultant.email}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-neutral-600">
                                                        {consultant.pdeads_eligible_at}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm">
                                                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">
                                                            {consultant.active_policies_count} apólices
                                                        </span>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                    </div>

                                    {consultants.links && consultants.links.length > 3 && (
                                        <div className="px-6 py-4 border-t border-neutral-50 flex justify-center flex-wrap gap-1">
                                            {consultants.links.map((link, index) => (
                                                <Link
                                                    key={index}
                                                    href={link.url || "#"}
                                                    className={`px-3 py-1.5 rounded-full text-sm ${
                                                        link.active
                                                            ? "bg-primary text-white"
                                                            : "bg-neutral-50 text-neutral-800 hover:bg-neutral-100"
                                                    } ${!link.url && "opacity-50 cursor-not-allowed pointer-events-none"}`}
                                                    dangerouslySetInnerHTML={{ __html: link.label }}
                                                />
                                            ))}
                                        </div>
                                    )}
                                </>
                            ) : (
                                <div className="p-16 text-center">
                                    <h3 className="text-lg font-medium text-neutral-900 mb-1">
                                        Sem consultores elegíveis
                                    </h3>
                                    <p className="text-neutral-600">
                                        Nenhum consultor atingiu ainda 5 apólices ativas.
                                    </p>
                                </div>
                            )}
                        </div>

                        {/* LF-1654 — Renovação PDEADS */}
                        <div id="renovacao" className="mt-12 mb-6">
                            <h2 className="text-2xl font-bold text-primary mb-1">Renovação PDEADS</h2>
                            <p className="text-neutral-600 text-sm">
                                O curso é válido durante {validityMonths} meses a contar da data do curso. Contam as pessoas ativas marcadas com «já fez o curso» na ficha. A Diretora Financeira é avisada quando alguém entra nos últimos {warningDays} dias e quando o curso expira. A nova data do curso é registada na ficha da pessoa, pela Diretora Financeira ou por quem gere a equipa; «Abrir ficha» leva lá.
                            </p>
                        </div>
                        <div className="mb-6 flex flex-col gap-4 sm:flex-row">
                            <div>
                                <label
                                    htmlFor="renewal-status"
                                    className="mb-1 block text-sm font-medium text-neutral-900"
                                >
                                    Estado do curso
                                </label>
                                <select
                                    id="renewal-status"
                                    value={renewalStatus}
                                    onChange={(event) => setRenewalStatus(event.target.value)}
                                    className="rounded-md border-neutral-300"
                                >
                                    <option value="all">Todos</option>
                                    <option value="expired">Curso expirado</option>
                                    <option value="expiring">
                                        Expira nos próximos {warningDays} dias
                                    </option>
                                    <option value="undated">Feito sem data</option>
                                </select>
                            </div>

                            <div className="sm:flex-1">
                                <label
                                    htmlFor="renewal-search"
                                    className="mb-1 block text-sm font-medium text-neutral-900"
                                >
                                    Pesquisar por nome
                                </label>
                                <input
                                    id="renewal-search"
                                    type="search"
                                    value={renewalSearch}
                                    onChange={(event) => setRenewalSearch(event.target.value)}
                                    placeholder="Nome da pessoa"
                                    className="w-full rounded-md border-neutral-300"
                                />
                            </div>
                        </div>
                        {(renewalStatus === "all" || renewalStatus === "expired") && (
                            <RenewalTable
                                title="Curso expirado"
                                description="Já passaram os meses de validade: precisam de voltar a fazer o curso."
                                rows={expired}
                                emptyText={search ? "Nenhuma pessoa corresponde à pesquisa." : "Ninguém com o curso expirado."}
                                badgeClass="bg-red-100 text-red-800"
                            />
                        )}
                        {(renewalStatus === "all" || renewalStatus === "expiring") && (
                            <RenewalTable
                                title={`Expira nos próximos ${warningDays} dias`}
                                description="Ainda válido, mas a renovação está próxima."
                                rows={expiring}
                                emptyText={search ? "Nenhuma pessoa corresponde à pesquisa." : "Ninguém a expirar nesta janela."}
                                badgeClass="bg-amber-100 text-amber-800"
                            />
                        )}
                        {(renewalStatus === "all" || renewalStatus === "undated") && (
                            <RenewalTable
                                title="Feito sem data"
                                description="Marcados com «já fez o curso» mas sem data do curso: a validade é desconhecida. A data é registada na ficha da pessoa («Abrir ficha»)."
                                rows={undated}
                                emptyText={search ? "Nenhuma pessoa corresponde à pesquisa." : "Todas as pessoas com o curso feito têm data registada."}
                                showExpiry={false}
                                badgeClass="bg-neutral-100 text-neutral-800"
                            />
                        )}
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
