import React, { useEffect, useRef } from "react";
import CardSingle from "./CardSingle";
import { IoCaretUpOutline } from "react-icons/io5";
import { Bar } from "react-chartjs-2";
import RankingTeam from "./RankingTeam";
import CampanhaSelect from "./CampanhaSelect";
import InfoTip from "@/Components/InfoTip";
import "@/lib/chartPt";
import { formatPercentPt } from "@/lib/formatPt";
import { Link } from "@inertiajs/react";
import { useRouteAccess } from "@/Utils/routeAccess";

/**
 * LF-1376 — o separador «Contratos» da Financeira. Dois dos três blocos não
 * mostram o que o título diz, e o ⓘ de cada um passa a dizer o que mostram.
 * Com Features::experimental() ligada o separador não faz parte do painel dela
 * (ver docs/dashboards/financeira.md); com a flag desligada fica como está,
 * explicado.
 */
const HINTS = {
    assinados:
        "Apólices da empresa inteira no estado «Ativa» cuja data de início cai no mês corrente. Conta pelo estado e não pela data de cancelamento, pelo que uma apólice já cancelada mas ainda marcada «Ativa» (72 das 1 388 na base de dev) continua a contar aqui. A percentagem compara com o mês anterior.",
    chart:
        "Apesar do título, não são gastos «em internos»: é o gasto em comissões de TODA a gente, mês a mês, no ano civil em curso, pelo mês A QUE a comissão diz respeito — sem filtro de pessoa e sem salários. O gráfico do separador «Total» é desenhado igual mas é outra série: só as comissões das pessoas internas, mais os salários internos.",
    ranking:
        "Apesar do título, não são consultores novos: é o ranking das pessoas por NÚMERO de apólices ativas com início no mês corrente, as dez primeiras. Não há nenhuma noção de «contrato de consultor» nestes dados. O seletor de campanha ao lado não filtra nada.",
};

const BlockTitle = ({ title, hint, className = "font-black text-lg sm:text-xl text-primary" }) => (
    <span className={className}>
        {title}
        <InfoTip
            label={`Como funciona "${title}"`}
            className="ml-1 align-middle text-neutral-400 hover:text-accent transition-colors"
            contentClassName="text-left font-normal"
        >
            {hint}
        </InfoTip>
    </span>
);

export default function ContractsDirectorFinancal({ resultados }) {

    const canOpenLibrary = useRouteAccess("consultantContracts");
    const labelColors = { titleColor: "#FF6600", barColor: "#FF6600" }

    const labels = resultados?.dash?.labels || ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
    const data = resultados?.dash?.gastosInternos || resultados?.dash?.recuperados || [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]
    
    // Get contract statistics
    const contratosAssinados = resultados?.contracts?.assinados ?? 0
    const variacaoContratos = resultados?.contracts?.variacao ?? 0
    const rankingData = resultados?.contracts?.ranking || []

    const chartRef = useRef(null);
    const chartContainerRef = useRef(null);

    useEffect(() => {
        const getChartInstance = () => {
            if (chartRef.current) {
                // react-chartjs-2 v5 exposes the chart instance directly
                // Try different ways to access the chart instance
                if (chartRef.current.getChartInstance) {
                    return chartRef.current.getChartInstance();
                }
                if (chartRef.current.chartInstance) {
                    return chartRef.current.chartInstance;
                }
                return chartRef.current;
            }
            return null;
        };

        const handleResize = () => {
            const chart = getChartInstance();
            if (chart) {
                // Try resize first, then update as fallback
                if (typeof chart.resize === 'function') {
                    chart.resize();
                } else if (typeof chart.update === 'function') {
                    chart.update('none'); // 'none' mode for better performance
                }
            }
        };

        // Use ResizeObserver for container resize
        const resizeObserver = new ResizeObserver(() => {
            const chart = getChartInstance();
            if (chart) {
                // Small delay to ensure DOM is updated
                setTimeout(() => {
                    if (typeof chart.resize === 'function') {
                        chart.resize();
                    } else if (typeof chart.update === 'function') {
                        chart.update('none');
                    }
                }, 100);
            }
        });

        // Observe window resize
        window.addEventListener('resize', handleResize);

        // Observe container resize
        if (chartContainerRef.current) {
            resizeObserver.observe(chartContainerRef.current);
        }

        return () => {
            window.removeEventListener('resize', handleResize);
            if (chartContainerRef.current) {
                resizeObserver.unobserve(chartContainerRef.current);
            }
        };
    }, []);

    return (
        <>
            {/* LF-1653 — o caminho para a Consulta de Contratos a partir deste
                separador (os blocos abaixo não abrem nada). Mesma guarda que a
                rota: routeAccess.consultantContracts. */}
            {canOpenLibrary && (
                <div className="flex justify-end pb-4">
                    <Link
                        href={route("consultant-contracts.index")}
                        className="inline-flex items-center rounded-full bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90"
                    >
                        Consulta de Contratos
                    </Link>
                </div>
            )}
            <section className="flex flex-col xl:flex-row gap-4 sm:gap-6">
                <div className={'w-full xl:w-80 justify-between flex flex-col text-center xl:pr-4'}>
                    <div className={'bg-white p-4 sm:p-6 '} data-dashboard-card="Contratos Assinados Neste Mês">
                        <p className="text-primary text-base sm:text-lg font-bold">
                            <b>Contratos Assinados Neste Mês</b>
                            <InfoTip
                                label={'O que conta em "Contratos Assinados Neste Mês"'}
                                className="ml-1 align-middle text-neutral-400 hover:text-accent transition-colors"
                                contentClassName="text-left font-normal"
                            >
                                {HINTS.assinados}
                            </InfoTip>
                        </p>
                        <p className="text-accent-ink pt-2 pb-2 font-bold text-3xl sm:text-4xl md:text-5xl break-words"><b>{contratosAssinados}</b></p>
                        {variacaoContratos !== 0 && (
                            <p className={`${variacaoContratos > 0 ? 'text-green-600' : 'text-red-600'} text-xs flex justify-center items-center gap-1`}>
                                <IoCaretUpOutline className="inline" /> {formatPercentPt(Math.abs(variacaoContratos))} vs mês passado
                            </p>
                        )}
                    </div>
                </div>
                <div className={'w-full xl:flex-1 bg-white p-4 sm:p-6 min-w-0 overflow-hidden'}>
                    <div className="p-2 sm:p-4 w-full min-w-0">
                        <div className="pb-4 sm:pb-8">
                            <BlockTitle title="Total de Gastos em Internos" hint={HINTS.chart} />
                        </div>
                        <div ref={chartContainerRef} className="w-full min-w-0 overflow-hidden">
                            <Bar
                                ref={chartRef}
                                data={{
                                    labels: labels,
                                    datasets: [
                                        {
                                            data,
                                            backgroundColor: labelColors.barColor,
                                            borderColor: labelColors.barColor,
                                            borderRadius: 50,
                                            barPercentage: 0.4,
                                            categoryPercentage: 0.9,
                                        },
                                    ],
                                }}
                                options={{
                                    responsive: true,
                                    maintainAspectRatio: true,
                                    plugins: {
                                        legend: { display: false },
                                    },
                                    scales: {
                                        x: {
                                            ticks: {
                                                display: true,
                                                maxRotation: 45,
                                                minRotation: 45,
                                            },
                                            border: {
                                                display: false,
                                            },
                                            grid: {
                                                drawOnChartArea: false,
                                                drawBorder: false,
                                                lineWidth: 0,
                                            },
                                        },
                                        y: {
                                            beginAtZero: true,
                                            ticks: {
                                                display: true,
                                            },
                                            border: {
                                                display: false,
                                            },
                                            grid: {
                                                drawOnChartArea: false,
                                                drawBorder: false,
                                                lineWidth: 0,
                                            },
                                        },
                                    },
                                }}
                            />
                        </div>
                    </div>
                </div>
            </section>
            <section className="flex flex-col xl:flex-row gap-4 sm:gap-6 pt-4 sm:pt-6">
                <div className={'w-full xl:w-1/2'}>
                    <div className="bg-white p-4 sm:p-6 rounded-2xl">
                        <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                            <BlockTitle
                                title="Novos Consultores com Contrato"
                                hint={HINTS.ranking}
                                className="text-primary font-black text-lg sm:text-xl"
                            />
                            <CampanhaSelect />
                        </div>
                        <div className="h-56 sm:h-64 mt-4 pr-2 overflow-y-scroll" style={{ scrollbarColor: 'rgb(0 164 223) #FFF', scrollbarWidth: 'thin' }}>
                            <RankingTeam itens={rankingData.length > 0 ? rankingData : []} />
                        </div>
                    </div>
                </div>
                <div className={'w-full xl:w-1/2 xl:pl-2'}>
                    {/* "Navegar por objetivo" was a commented-out copy here (cards
    pointing at /em-breve). It is now the shared
    <NavigatePerObjective fixed={...} defaults={...} /> — one line
    to bring back if this dashboard ever wants it. */}

                </div>
            </section>
        </>
    );
}
