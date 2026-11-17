import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import SecondaryButton from "@/Components/SecondaryButton";
import SelectInput from "@/Components/SelectInput";
import TextInput from "@/Components/TextInput";

// LF-1402 — separador «Consentimentos» do Centro de Leads. As cores seguem o
// estado de Lead::marketingState(): só «confirmado» autoriza um envio.
const STATE_BADGE = {
    confirmed: "bg-green-100 text-green-800",
    pending: "bg-yellow-100 text-yellow-800",
    withdrawn: "bg-red-100 text-red-800",
    declined: "bg-neutral-50 text-neutral-800",
};

function formatDate(value) {
    return value ? new Date(value).toLocaleString("pt-PT", { dateStyle: "short", timeStyle: "short" }) : "—";
}

export default function Consents({ auth, consents, filters, states = [], can = {} }) {
    const items = consents?.data ?? [];
    // Sem o registo inteiro, uma linha por lead: só o estado agregado e a data
    // em que ficou assim — nunca as origens ou datas de outros formulários.
    const whole = Boolean(can?.seeAllConsents);
    const columnCount = whole ? 9 : 6;
    const [search, setSearch] = useState(filters?.search ?? "");

    const applyFilter = (patch) => {
        router.get(
            route("leads.consents"),
            { search: filters?.search || undefined, state: filters?.state || undefined, ...patch },
            { preserveState: true, preserveScroll: true, replace: true }
        );
    };

    const submitSearch = (e) => {
        e.preventDefault();
        applyFilter({ search: search || undefined });
    };

    return (
        <AuthenticatedLayout user={auth.user} news={false}>
            <Head title="Consentimentos de marketing" />
            <div className="pt-4 sm:pt-6 lg:pt-10 pb-10 px-4 sm:px-6 lg:px-12 xl:px-20">
                <div className="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
                    <div className="flex flex-col gap-y-1">
                        <Link href={route("leads.index")} className="text-xs font-bold text-accent-ink hover:underline">
                            ← Centro de Leads
                        </Link>
                        <h1 className="uppercase font-black text-2xl sm:text-3xl lg:text-4xl text-primary">
                            Consentimentos
                        </h1>
                        <span className="text-xs text-neutral-600">
                            {can?.seeAllConsents
                                ? "Todos os consentimentos de marketing, incluindo os de quem ainda não é lead."
                                : "O estado do consentimento de marketing das leads que pode ver."}
                        </span>
                    </div>
                    {can?.export && (
                        <a
                            href={route("leads.consents.export", {
                                ...(filters?.search ? { search: filters.search } : {}),
                                ...(filters?.state ? { state: filters.state } : {}),
                            })}
                            className="inline-flex items-center rounded-full border border-primary/20 px-4 py-2 text-sm font-semibold text-primary hover:bg-primary-light transition w-fit"
                        >
                            Exportar CSV
                        </a>
                    )}
                </div>

                <p className="mt-4 text-sm text-neutral-700">
                    Só um consentimento confirmado pelo próprio (através da ligação enviada por email) e não retirado
                    autoriza o envio de comunicações de marketing.
                </p>

                <div className="mt-5 flex flex-col sm:flex-row sm:flex-wrap gap-2">
                    <SelectInput
                        options={[{ id: "", name: "Todos os estados" }, ...states]}
                        value={filters?.state || ""}
                        onChange={(e) => applyFilter({ state: e.target.value || undefined })}
                        aria-label="Filtrar consentimentos por estado"
                        className="min-w-[12rem]"
                    />
                    <form onSubmit={submitSearch} className="flex flex-wrap gap-2">
                        <TextInput
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder={whole ? "Procurar nome ou email" : "Procurar lead por nome ou email"}
                            aria-label="Procurar consentimentos por nome ou email"
                            className="min-w-0 sm:min-w-[12rem] px-4 py-2"
                        />
                        <SecondaryButton type="submit">Procurar</SecondaryButton>
                    </form>
                </div>

                <div className="mt-6 overflow-x-auto rounded-2xl border border-neutral-50">
                    <table className="min-w-full text-sm">
                        <thead className="bg-primary-light text-primary">
                            <tr>
                                <th className="text-left px-4 py-3 font-bold">Nome</th>
                                <th className="text-left px-4 py-3 font-bold">Email</th>
                                <th className="text-left px-4 py-3 font-bold">Canal</th>
                                {whole && <th className="text-left px-4 py-3 font-bold">Origem</th>}
                                <th className="text-left px-4 py-3 font-bold">Estado</th>
                                {whole ? (
                                    <>
                                        <th className="text-left px-4 py-3 font-bold">Consentido em</th>
                                        <th className="text-left px-4 py-3 font-bold">Confirmado em</th>
                                        <th className="text-left px-4 py-3 font-bold">Retirado em</th>
                                    </>
                                ) : (
                                    <th className="text-left px-4 py-3 font-bold">Desde</th>
                                )}
                                <th className="text-left px-4 py-3 font-bold">Lead</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-neutral-50 bg-white">
                            {items.map((c) => (
                                <tr key={c.id} className="hover:bg-neutral-50">
                                    <td className="px-4 py-3 text-neutral-900">{c.name || "—"}</td>
                                    <td className="px-4 py-3 text-neutral-700">{c.email}</td>
                                    <td className="px-4 py-3 text-neutral-700">{c.channel}</td>
                                    {whole && <td className="px-4 py-3 text-neutral-700">{c.source_label}</td>}
                                    <td className="px-4 py-3">
                                        <span className={`text-xs font-semibold rounded-full px-2 py-1 ${STATE_BADGE[c.state] || STATE_BADGE.declined}`}>
                                            {c.state_label}
                                        </span>
                                        {c.state_hint && <div className="text-xs text-neutral-500 mt-1">{c.state_hint}</div>}
                                    </td>
                                    {whole ? (
                                        <>
                                            <td className="px-4 py-3 text-neutral-700 whitespace-nowrap">{formatDate(c.consented_at)}</td>
                                            <td className="px-4 py-3 text-neutral-700 whitespace-nowrap">{formatDate(c.confirmed_at)}</td>
                                            <td className="px-4 py-3 text-neutral-700 whitespace-nowrap">{formatDate(c.withdrawn_at)}</td>
                                        </>
                                    ) : (
                                        <td className="px-4 py-3 text-neutral-700 whitespace-nowrap">{formatDate(c.state_since)}</td>
                                    )}
                                    <td className="px-4 py-3 whitespace-nowrap">
                                        {c.lead_id ? (
                                            <Link href={route("leads.show", c.lead_id)} className="font-semibold text-primary hover:underline">
                                                {c.lead_reference}
                                            </Link>
                                        ) : (
                                            <span className="text-neutral-600">Ainda não é lead</span>
                                        )}
                                    </td>
                                </tr>
                            ))}
                            {items.length === 0 && (
                                <tr>
                                    <td colSpan={columnCount} className="px-4 py-8 text-center text-neutral-600">
                                        Nenhum consentimento encontrado.
                                    </td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                </div>

                {consents?.links && consents.links.length > 3 && (
                    <div className="flex flex-wrap gap-1 justify-center mt-6">
                        {consents.links.map((link, i) => (
                            <Link
                                key={i}
                                href={link.url || "#"}
                                preserveState
                                className={`px-3 py-1 rounded-full text-sm ${
                                    link.active
                                        ? "bg-primary text-white"
                                        : link.url
                                        ? "bg-white text-neutral-800 hover:bg-neutral-50"
                                        : "bg-white text-neutral-600 cursor-not-allowed"
                                }`}
                                dangerouslySetInnerHTML={{ __html: link.label }}
                            />
                        ))}
                    </div>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
