import React from "react";
import Chart2 from "@/Components/Chart2";
import WeeklyDoughnutChart from "@/Components/WeeklyDoughnutChart";
import CardBigNumbers from "@/Components/Dashboard/Card";
import { unpadCount } from "@/lib/formatPt";

// The ⓘ texts of this tab, in one place so docs/dashboards/administrativa.md
// and the screen cannot drift apart (LF-1390 method). Each says WHAT is
// counted, WHOSE it is and over WHICH period. Company-wide unless the payload
// says otherwise: LF-1380 — a Diretor de Operações restricted to their own
// structure gets `resultados.scope.who` («da tua estrutura …»).
const YEAR_NOTE = "Ano civil em curso, de janeiro a dezembro; não há seletor de ano.";
const MONTH_NOTE =
    "Mês atual, dividido em quatro blocos de dias: 1–7, 8–14, 15–21 e 22 até ao fim do mês. O anel de cada bloco mostra a sua parte do total do mês.";

export const hintsFor = (who = "de toda a empresa") => ({
    cancelados:
        `Apólices ${who} com data de cancelamento, contadas por mês dessa data. É esse o campo que a Real Vida atualiza todos os meses e que as comissões usam; o estado «Cancelada» sozinho não chega. ${YEAR_NOTE}`,
    recuperados:
        `Apólices ${who} que voltaram a estar ativas depois de canceladas — cada reativação conta uma vez, no mês em que foi registada (a reativação feita na ficha da apólice e a que vem da sincronização de estados da Real Vida). Apólices novas não são «recuperadas» e não entram aqui; um cancelamento que a importação mensal de recibos desfaz por engano próprio também não, porque é corrigido sem passar por uma reativação. ${YEAR_NOTE}`,
    canceladosMes:
        `Apólices ${who} com data de cancelamento no mês atual, por semana dessa data. ${MONTH_NOTE}`,
    recuperadosMes:
        `Reativações de apólices ${who} no mês atual, por semana da reativação. ${MONTH_NOTE}`,
});

export const HINTS = hintsFor();

/**
 * @param {boolean} showEmissions - whether the «Emissões na Real Vida
 *   Seguros» block is drawn. Off for the Coordenadora Administrativa
 *   (LF-1375, decision 5) — the controller does not ship those numbers to
 *   her either, so this is belt and braces.
 */
export default function AnalyseDashboard({ resultados, showEmissions = true }) {
    const canceladosData = resultados?.dash?.cancelados || [];
    const recuperadosData = resultados?.dash?.recuperados || [];
    const labels = resultados?.dash?.labels || [];

    const weeks = resultados?.weeks?.week || [];
    const canceladosDataWeek = resultados?.weeks?.cancelados || [];
    const recuperadosDataWeek = resultados?.weeks?.recuperados || [];
    const bigNumbers = resultados?.bignumbers || [];
    const HINTS = hintsFor(resultados?.scope?.who ?? undefined);

    // A chart of twelve zeros reads like a result ("nothing was recovered
    // this year"). Today it means something else: no reactivation has been
    // RECORDED — the monthly receipt import un-cancels a policy without
    // writing a history row (LF-100262). Say so on the card rather than let
    // the zero speak for itself. The test is on THIS YEAR's series, which is
    // all the tab knows, so the sentence says "este ano" too.
    const noRecoveriesRecorded =
        recuperadosData.length > 0 && recuperadosData.every((value) => Number(value) === 0);
    const EMPTY_NOTE =
        "Este ano ainda não há recuperações registadas. «Recuperadas» são as apólices canceladas que voltaram a estar ativas; só entram aqui quando a reativação fica registada no histórico da apólice.";

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-2xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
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
                        note={noRecoveriesRecorded ? EMPTY_NOTE : null}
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
                        note={noRecoveriesRecorded ? EMPTY_NOTE : null}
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
                    </div>
                    <div className="flex flex-col sm:flex-row items-stretch w-full gap-3 sm:gap-4">
                        {bigNumbers.map((item, index) => (
                            <div key={index} className="flex-1 min-w-0">
                                <CardBigNumbers title={item.label} value={unpadCount(item.value)} />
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
