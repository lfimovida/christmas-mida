import React, { useEffect, useRef } from "react";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardObjective from "@/Components/Dashboard/CardObjective";
import CardSingle from "./CardSingle";
import { IoCaretUpOutline } from "react-icons/io5";
import { Bar } from "react-chartjs-2";
import RankingTeam from "./RankingTeam";
import CampanhaSelect from "./CampanhaSelect";

export default function ContractsDirectorFinancal({ resultados }) {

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
            <section className="flex flex-col xl:flex-row gap-4 sm:gap-6">
                <div className={'w-full xl:w-80 justify-between flex flex-col text-center xl:pr-4'}>
                    <div className={'bg-white p-4 sm:p-6 '}>
                        <p className="text-lf-blue text-base sm:text-lg font-bold"><b>Contratos Assinados Neste Mês</b></p>
                        <p className="text-lf-orange pt-2 pb-2 font-bold text-3xl sm:text-4xl md:text-5xl break-words"><b>{contratosAssinados}</b></p>
                        {variacaoContratos !== 0 && (
                            <p className={`${variacaoContratos > 0 ? 'text-green-600' : 'text-red-600'} text-xs flex justify-center items-center gap-1`}>
                                <IoCaretUpOutline className="inline" /> {Math.abs(variacaoContratos)}% vs mês passado
                            </p>
                        )}
                    </div>
                </div>
                <div className={'w-full xl:flex-1 bg-white p-4 sm:p-6 min-w-0 overflow-hidden'}>
                    <div className="p-2 sm:p-4 w-full min-w-0">
                        <p className="font-black text-lg sm:text-xl pb-4 sm:pb-8 text-lf-blue">Total de Gastos em Internos</p>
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
                            <span className="text-lf-blue font-black text-lg sm:text-xl">
                                Novos Consultores com Contrato
                            </span>
                            <CampanhaSelect />
                        </div>
                        <div className="h-56 sm:h-64 mt-4 pr-2 overflow-y-scroll" style={{ scrollbarColor: 'rgb(0 164 223) #FFF', scrollbarWidth: 'thin' }}>
                            <RankingTeam itens={rankingData.length > 0 ? rankingData : []} />
                        </div>
                    </div>
                </div>
                <div className={'w-full xl:w-1/2 xl:pl-2'}>
                    <div className="bg-white p-4 sm:p-6 rounded-2xl">
                        <div className="text-lf-blue mb-4 sm:mb-6 font-black text-lg sm:text-xl">
                            Navegar por objetivo
                        </div>
                        <div className="bg-lf-light-blue rounded-3xl p-3 sm:p-5">
                            {/* Mobile: Grid layout */}
                            <div className="grid grid-cols-2 sm:hidden gap-2">
                                <CardObjective title="Calendário" route={route("calendar")} />
                                <CardObjective title="Documentos" route={route("documents")} />
                                <CardObjective title="Carteiras" route={`${route("coming-soon")}?feature=${encodeURIComponent("Carteiras")}`} />
                                <CardObjective title="Efetuar Pagamentos" route={route("payments.internal")} />
                            </div>

                            {/* Desktop: Horizontal scroll layout */}
                            <div className="hidden sm:flex items-center min-h-[7rem]">
                                <span className="text-xs sm:text-sm text-lf-blue whitespace-nowrap flex-shrink-0 mr-4 cursor-pointer hover:text-lf-orange">{`<< Mais`}</span>
                                <div className="flex space-x-2 overflow-x-auto flex-1">
                                    <CardObjective title="Calendário" route={route("calendar")} />
                                    <CardObjective title="Documentos" route={route("documents")} />
                                    <CardObjective title="Carteiras" route={`${route("coming-soon")}?feature=${encodeURIComponent("Carteiras")}`} />
                                    <CardObjective title="Efetuar Pagamentos" route={route("payments.internal")} />
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </>
    );
}
