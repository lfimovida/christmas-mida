import React from "react";
import { router } from "@inertiajs/react";
import CardSingle from "@/Components/Dashboard/CardSingle";

const SECTORS = [
    { value: "insurances", label: "Seguros" },
    { value: "fundings", label: "Crédito" },
];

const MONTHS = [
    "Janeiro", "Fevereiro", "Março", "Abril", "Maio", "Junho",
    "Julho", "Agosto", "Setembro", "Outubro", "Novembro", "Dezembro",
];

// Native <select> with an explicit chevron, matching the ranking page.
const SELECT_CLASS =
    "appearance-none rounded-lg border border-gray-300 bg-white text-sm pl-3 pr-8 py-1.5 bg-no-repeat focus:outline-none focus:ring-2 focus:ring-accent";
const SELECT_STYLE = {
    backgroundImage:
        "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='m6 8 4 4 4-4'/%3E%3C/svg%3E\")",
    backgroundPosition: "right 0.5rem center",
    backgroundSize: "1rem",
};

export default function LeadsDashboard({ resultados }) {
    const funnel = resultados?.funnel || [];
    const filters = resultados?.filters || {};
    const years = resultados?.years || [];
    const sector = filters.sector || "insurances";
    const month = filters.month ?? null;
    const year = filters.year || new Date().getFullYear();
    const scopeLabel = resultados?.scope_label || "";

    const sectorLabel = SECTORS.find((s) => s.value === sector)?.label || "";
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
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                <div>
                    <h2 className="text-primary font-black text-xl sm:text-2xl">Leads</h2>
                    <p className="text-sm text-gray-500">
                        {sectorLabel} · {periodLabel}
                        {scopeLabel && <> · {scopeLabel}</>}
                    </p>
                </div>

                <div className="flex flex-col sm:flex-row sm:items-center gap-2">
                    {/* Product / service filter */}
                    <div className="inline-flex rounded-lg bg-secondary p-1 self-start">
                        {SECTORS.map((s) => (
                            <button
                                key={s.value}
                                onClick={() => reload({ sector: s.value })}
                                className={`px-4 py-1.5 rounded-md text-sm font-medium transition-colors ${
                                    sector === s.value
                                        ? "bg-white text-primary shadow-sm"
                                        : "text-gray-600 hover:text-primary"
                                }`}
                            >
                                {s.label}
                            </button>
                        ))}
                    </div>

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

            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                {funnel.map((item, index) => (
                    <CardSingle
                        key={index}
                        title={item.title}
                        value={item.value}
                        backgroundColor="bg-primary-light"
                        textColor="text-primary"
                    />
                ))}
            </div>

            {/* States plainly what these numbers are, so the funnel is not read
                as a set of exclusive steps that add up. */}
            <div className="rounded-2xl bg-primary-light p-4 text-xs sm:text-sm text-gray-600 space-y-1">
                <p className="font-bold text-primary">Como ler estes números</p>
                <p>
                    Cada etapa conta as propostas de <strong>{sectorLabel.toLowerCase()}</strong> pelo
                    estado em que se encontram neste momento, filtradas pela data de submissão
                    ({periodLabel.toLowerCase()}).
                </p>
                <p>
                    As etapas <strong>não são exclusivas entre si</strong> — a mesma proposta pode ser
                    contada em mais do que uma — e por isso não somam o total do primeiro cartão.
                </p>
                <p>
                    O percurso apresentado é o de <strong>angariação e adesão à L&amp;F</strong>,
                    terminando em "Inscreveram-se na L&amp;F".
                </p>
            </div>

            {/* "Percentagem de Adesão" (Portugal maps) — hidden on purpose: the
                controller never sent resultados.maps, so the maps always showed
                the component's default state rather than real data. Bring back
                once per-district adhesion data exists:

                import Maps from "./Maps";
                <Maps params={resultados?.maps?.produto || {}} />
            */}
        </div>
    );
}
