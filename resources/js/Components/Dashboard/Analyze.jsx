import React from "react";
import { router } from "@inertiajs/react";
import Chart2 from "@/Components/Chart2";
import WeeklyDoughnutChart from "@/Components/WeeklyDoughnutChart";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardBigNumbers from "@/Components/Dashboard/Card";

// The ⓘ texts of this tab, in one place so docs/dashboards/administrativa.md
// and the screen cannot drift apart (LF-1390 method). Each says WHAT is
// counted, WHOSE it is and over WHICH period. Everything here is company-wide.
const YEAR_NOTE = "Ano civil em curso, de janeiro a dezembro; não há seletor de ano.";
const MONTH_NOTE =
    "Mês atual, dividido em quatro blocos de dias: 1–7, 8–14, 15–21 e 22 até ao fim do mês. O anel de cada bloco mostra a sua parte do total do mês.";

export const HINTS = {
    cancelados:
        `Apólices de toda a empresa com data de cancelamento, contadas por mês dessa data. É esse o campo que a Real Vida atualiza todos os meses e que as comissões usam; o estado «Cancelada» sozinho não chega. ${YEAR_NOTE}`,
    recuperados:
        `Apólices de toda a empresa que voltaram a estar ativas depois de canceladas — cada reativação (feita à mão na apólice ou pela sincronização de estados da Real Vida) conta uma vez, no mês em que aconteceu. Apólices novas não são «recuperadas» e não entram aqui. ${YEAR_NOTE}`,
    canceladosMes:
        `Apólices de toda a empresa com data de cancelamento no mês atual, por semana dessa data. ${MONTH_NOTE}`,
    recuperadosMes:
        `Reativações de apólices de toda a empresa no mês atual, por semana da reativação. ${MONTH_NOTE}`,
};

/**
 * @param {boolean} showEmissions - whether the «Emissões na Real Vida
 *   Seguros» block is drawn. Off for the Coordenadora Administrativa
 *   (LF-1375, decision 5) — the controller does not ship those numbers to
 *   her either, so this is belt and braces.
 */
export default function AnalyseDashboard({ resultados, showEmissions = true }) {
    const urlParams = new URLSearchParams(window.location.search);

    // Map month labels to numbers
    const monthMap = {
        'JAN': 1, 'FEV': 2, 'MAR': 3, 'ABR': 4,
        'MAI': 5, 'JUN': 6, 'JUL': 7, 'AGO': 8,
        'SET': 9, 'OUT': 10, 'NOV': 11, 'DEZ': 12
    };

    const handleMonthSelect = (monthLabel) => {
        const params = new URLSearchParams(window.location.search);
        const monthNumber = monthMap[monthLabel];
        const currentYear = new Date().getFullYear();

        if (monthNumber) {
            params.set('analyse_month', monthNumber);
            params.set('analyse_year', currentYear);
        } else {
            params.delete('analyse_month');
            params.delete('analyse_year');
        }

        router.get(route('dashboard.analyse'), Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };

    const canceladosData = resultados?.dash?.cancelados || [];
    const recuperadosData = resultados?.dash?.recuperados || [];
    const labels = resultados?.dash?.labels || [];

    const weeks = resultados?.weeks?.week || [];
    const canceladosDataWeek = resultados?.weeks?.cancelados || [];
    const recuperadosDataWeek = resultados?.weeks?.recuperados || [];
    const bigNumbers = resultados?.bignumbers || [];

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
            {/* Gráficos de Cancelados e Recuperados */}
            <div className="flex flex-col xl:flex-row justify-center items-stretch gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <Chart2
                        title="Cancelados"
                        hint={HINTS.cancelados}
                        data={canceladosData}
                        labels={labels}
                        labelColors={{ titleColor: "#FF6600", barColor: "#FF6600" }}
                    />
                </div>
                <div className="w-full xl:w-1/2 min-w-0">
                    <Chart2
                        title="Recuperados"
                        hint={HINTS.recuperados}
                        data={recuperadosData}
                        labels={labels}
                        labelColors={{ titleColor: "#009FE3", barColor: "#009FE3" }}
                    />
                </div>
            </div>

            {/* Gráficos Semanais */}
            <div className="flex flex-col xl:flex-row justify-center items-start gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <WeeklyDoughnutChart
                        title="Cancelados do Mês"
                        hint={HINTS.canceladosMes}
                        weeks={weeks}
                        data={canceladosDataWeek}
                        colors={{ titleColor: "#FF6600", primary: "#FF6600", secondary: "#FFCCB3" }}
                    />
                </div>
                <div className="w-full xl:w-1/2 min-w-0">
                    <WeeklyDoughnutChart
                        title="Recuperados do Mês"
                        hint={HINTS.recuperadosMes}
                        weeks={weeks}
                        data={recuperadosDataWeek}
                        colors={{ titleColor: "#009FE3", primary: "#009FE3", secondary: "#C2E7FF" }}
                    />
                </div>
            </div>

            {/* Emissões na Real Vida Seguros e Navegar por Objetivo */}
            {showEmissions && (
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                {/* Emissões na Real Vida Seguros */}
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-primary">Emissões na Real Vida Seguros</span>
                        <MonthSelect onRangeSelect={handleMonthSelect} />
                    </div>
                    <div className="flex flex-col sm:flex-row items-stretch w-full gap-3 sm:gap-4">
                        {bigNumbers.map((item, index) => (
                            <div key={index} className="flex-1 min-w-0">
                                <CardBigNumbers title={item.label} value={item.value} />
                            </div>
                        ))}
                    </div>
                </div>

                {/* Navegar por Objetivo */}
                {/* "Navegar por objetivo" was a commented-out copy here (cards
    pointing at /em-breve). It is now the shared
    <NavigatePerObjective fixed={...} defaults={...} /> — one line
    to bring back if this dashboard ever wants it. */}

            </div>
            )}
        </div>
    );
}
