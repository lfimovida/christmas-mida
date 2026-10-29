import { Head, Link } from "@inertiajs/react";
import { Fragment, useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";

// LF-264 (H-B) — histórico das alterações aos valores regulatórios do
// simulador de crédito. Só de leitura, no mesmo molde da página de histórico
// das comissões (Admin/CommissionSettingsHistory).
//
// Guarda-se o CONJUNTO de valores antes e depois, e não só a chave alterada:
// os números que saem para o cliente (IMT, Selo) resultam da tabela inteira,
// por isso o que interessa poder reconstituir é "que valores estavam em vigor
// naquele dia".

const KEY_LABELS = {
    imt_hpp_continente: "Tabela de IMT",
    imt_confirmed: "Confirmação da L&F",
    imt_confirmed_at: "Data da confirmação",
    imt_confirmed_fingerprint: "Impressão digital da confirmação",
    selo: "Imposto do Selo",
    taeg_enabled: "Mostrar a TAEG",
    taeg_charges: "Encargos incluídos na TAEG",
    taeg_exemplo_representativo: "Exemplo representativo",
    show_total_cost_public: "Custo total na página pública",
    simulador_publico_ativo: "Simulador público ativo",
    dpa_composicao: "Composição do DPA por banco",
    "rates.euribor_6m": "Euribor 6 meses",
    "rates.euribor_12m": "Euribor 12 meses",
};

const label = (key) => KEY_LABELS[key] || key;

const asText = (value) => {
    if (value === null || value === undefined || value === "") return "—";
    if (typeof value === "boolean") return value ? "sim" : "não";
    if (typeof value === "object") return JSON.stringify(value, null, 2);
    return String(value);
};

function ChangeDetail({ audit }) {
    const keys = audit.changed_keys || [];

    return (
        <div className="bg-neutral-50 border border-neutral-100 rounded-lg p-4 space-y-4">
            {keys.length === 0 && <p className="text-sm text-neutral-600">Sem detalhe registado.</p>}
            {keys.map((key) => (
                <div key={key}>
                    <p className="text-xs uppercase font-bold text-primary mb-1">{label(key)}</p>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <p className="text-xs uppercase text-neutral-600 mb-1">Antes</p>
                            <pre className="text-red-600 font-mono text-xs whitespace-pre-wrap break-all">
                                {asText(audit.old_values?.[key])}
                            </pre>
                        </div>
                        <div>
                            <p className="text-xs uppercase text-neutral-600 mb-1">Depois</p>
                            <pre className="text-green-700 font-mono text-xs whitespace-pre-wrap break-all">
                                {asText(audit.new_values?.[key])}
                            </pre>
                        </div>
                    </div>
                </div>
            ))}
        </div>
    );
}

export default function CreditSimulatorSettingsHistory({ auth, audits }) {
    const [open, setOpen] = useState(null);
    const rows = audits?.data || [];

    return (
        <>
            <Head title="Simulador de Crédito — Histórico" />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-8">
                    <div className="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
                        <div className="bg-white rounded-2xl shadow-sm p-6 flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 className="text-2xl font-black text-primary">
                                    Histórico — Valores do Simulador de Crédito
                                </h2>
                                <p className="text-sm text-neutral-700 mt-1">
                                    Cada gravação dos valores regulatórios, com quem a fez e o que mudou. Serve para
                                    datar, atribuir e reverter uma tabela errada.
                                </p>
                            </div>
                            <Link
                                href={route("admin.credit-simulator-settings.index")}
                                className="shrink-0 text-sm text-primary font-semibold underline underline-offset-2 hover:opacity-70"
                            >
                                ← Voltar
                            </Link>
                        </div>

                        <div className="bg-white rounded-2xl shadow-sm overflow-hidden">
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead className="text-xs text-neutral-600 uppercase bg-neutral-50 border-b">
                                        <tr>
                                            <th className="text-left px-4 py-3">Data</th>
                                            <th className="text-left px-4 py-3">Utilizador</th>
                                            <th className="text-left px-4 py-3">Alterações</th>
                                            <th className="text-left px-4 py-3">Nota</th>
                                            <th className="text-left px-4 py-3"></th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-neutral-50">
                                        {rows.length === 0 && (
                                            <tr>
                                                <td colSpan={5} className="px-4 py-6 text-center text-neutral-600">
                                                    Nenhuma alteração registada.
                                                </td>
                                            </tr>
                                        )}
                                        {rows.map((audit) => (
                                            <Fragment key={audit.id}>
                                                <tr className="hover:bg-neutral-50">
                                                    <td className="px-4 py-3 whitespace-nowrap text-neutral-700">
                                                        {audit.created_at}
                                                    </td>
                                                    <td className="px-4 py-3 font-medium text-neutral-900">
                                                        {audit.user_name}
                                                    </td>
                                                    <td className="px-4 py-3 text-neutral-800">
                                                        {(audit.changed_keys || []).map(label).join(", ") || "—"}
                                                    </td>
                                                    <td className="px-4 py-3 text-neutral-600 italic">
                                                        {audit.summary || "—"}
                                                    </td>
                                                    <td className="px-4 py-3 text-right">
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setOpen(open === audit.id ? null : audit.id)
                                                            }
                                                            className="text-sm text-primary font-semibold underline underline-offset-2 hover:opacity-70"
                                                        >
                                                            {open === audit.id ? "Fechar" : "Ver valores"}
                                                        </button>
                                                    </td>
                                                </tr>
                                                {open === audit.id && (
                                                    <tr>
                                                        <td colSpan={5} className="px-4 pb-4">
                                                            <ChangeDetail audit={audit} />
                                                        </td>
                                                    </tr>
                                                )}
                                            </Fragment>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        {audits?.links?.length > 3 && (
                            <div className="flex flex-wrap gap-1 justify-center">
                                {audits.links.map((link, i) => (
                                    <Link
                                        key={i}
                                        href={link.url || "#"}
                                        className={`px-3 py-1.5 rounded-full text-sm ${
                                            link.active ? "bg-primary text-white" : "bg-neutral-50"
                                        } ${!link.url ? "opacity-50 cursor-not-allowed pointer-events-none" : ""}`}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
