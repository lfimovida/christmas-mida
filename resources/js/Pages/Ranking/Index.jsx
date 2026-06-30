import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router, usePage } from "@inertiajs/react";
import { useState } from "react";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/Components/ui/tabs";
import RankingList from "@/Components/Ranking/RankingList";

const SECTORS = [
    { value: "insurances", label: "Seguros", unit: "API" },
    { value: "fundings", label: "Crédito", unit: "€" },
];

const MONTHS = [
    "Janeiro", "Fevereiro", "Março", "Abril", "Maio", "Junho",
    "Julho", "Agosto", "Setembro", "Outubro", "Novembro", "Dezembro",
];

const TABS = [
    { value: "ddj", label: "DDJ", hint: "Diretores de Distrito Júnior" },
    { value: "de", label: "DE", hint: "Diretores de Equipa" },
    { value: "consultores", label: "Consultores", hint: "Consultores" },
];

// Native <select> with an explicit chevron: appearance-none + an inline SVG
// arrow pinned to the right. pr-8 reserves room so the arrow never overlaps
// short values like "2026" (regardless of any global form styling).
const SELECT_CLASS =
    "appearance-none rounded-lg border border-gray-300 bg-white text-sm pl-3 pr-8 py-1.5 bg-no-repeat focus:outline-none focus:ring-2 focus:ring-accent";
const SELECT_STYLE = {
    backgroundImage:
        "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='m6 8 4 4 4-4'/%3E%3C/svg%3E\")",
    backgroundPosition: "right 0.5rem center",
    backgroundSize: "1rem",
};

export default function RankingIndex({ rankings = {}, filters = {}, years = [] }) {
    const { auth } = usePage().props;
    const [activeTab, setActiveTab] = useState("consultores");
    const [loading, setLoading] = useState(false);

    const sector = filters.sector ?? "insurances";
    const year = filters.year ?? new Date().getFullYear();
    const month = filters.month ?? "";

    const unit = SECTORS.find((s) => s.value === sector)?.unit ?? "€";

    const reload = (next) => {
        router.get(
            route("ranking.index"),
            { sector, year, month: month === null ? "" : month, ...next },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ["rankings", "filters"],
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            }
        );
    };

    const periodLabel = month ? `${MONTHS[Number(month) - 1]} ${year}` : `Ano de ${year}`;

    return (
        <AuthenticatedLayout user={auth?.user}>
            <Head title="Ranking Nacional" />

            <div className="max-w-5xl mx-auto px-3 sm:px-6 py-6">
                {/* Header */}
                <div className="mb-6">
                    <h1 className="text-2xl sm:text-3xl font-black text-primary">Ranking Nacional</h1>
                    <p className="text-sm text-gray-500 mt-1">
                        Produção {sector === "fundings" ? "de crédito" : "de seguros"} · {periodLabel}
                    </p>
                </div>

                {/* Filters: sector + period */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-5">
                    {/* Sector toggle */}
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

                    {/* Period selectors */}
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

                {/* Tabs */}
                <Tabs value={activeTab} onValueChange={setActiveTab}>
                    <TabsList className="w-full sm:w-auto grid grid-cols-3 sm:inline-flex">
                        {TABS.map((t) => (
                            <TabsTrigger key={t.value} value={t.value} title={t.hint}>
                                {t.label}
                            </TabsTrigger>
                        ))}
                    </TabsList>

                    {TABS.map((t) => (
                        <TabsContent key={t.value} value={t.value} className="mt-4">
                            <div className={loading ? "opacity-50 transition-opacity pointer-events-none" : "transition-opacity"}>
                                <RankingList
                                    key={`${sector}-${year}-${month}`}
                                    items={rankings[t.value] || []}
                                    unit={unit}
                                />
                            </div>
                        </TabsContent>
                    ))}
                </Tabs>
            </div>
        </AuthenticatedLayout>
    );
}
