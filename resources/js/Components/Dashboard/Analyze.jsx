import React from "react";
import Chart2 from "@/Components/Chart2";
import WeeklyDoughnutChart from "@/Components/WeeklyDoughnutChart";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardObjective from "@/Components/Dashboard/CardObjective";
import CardBigNumbers from "@/Components/Dashboard/Card";

export default function AnalyseDashboard({ resultados }) {
    const canceladosData = resultados?.dash?.cancelados || [];
    const recuperadosData = resultados?.dash?.recuperados || [];
    const labels = resultados?.dash?.labels || [];

    const weeks = resultados?.weeks?.week || [];
    const canceladosDataWeek = resultados?.weeks?.cancelados || [];
    const recuperadosDataWeek = resultados?.weeks?.recuperados || [];
    const bigNumbers = resultados?.bignumbers || [];

    return (
        <div className="py-4 px-10 pt-10 mb-4 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-8">
            {/* Gráficos de Cancelados e Recuperados */}
            <div className="flex justify-around items-center">
                <Chart2
                    title="Cancelados"
                    data={canceladosData}
                    labels={labels}
                    labelColors={{ titleColor: "#FF6600", barColor: "#FF6600" }}
                />
                <Chart2
                    title="Recuperados"
                    data={recuperadosData}
                    labels={labels}
                    labelColors={{ titleColor: "#009FE3", barColor: "#009FE3" }}
                />
            </div>

            {/* Gráficos Semanais */}
            <div className="flex justify-around items-center">
                <WeeklyDoughnutChart
                    title="Cancelados do Mês"
                    weeks={weeks}
                    data={canceladosDataWeek}
                    colors={{ titleColor: "#FF6600", primary: "#FF6600", secondary: "#FFCCB3" }}
                />
                <WeeklyDoughnutChart
                    title="Recuperados do Mês"
                    weeks={weeks}
                    data={recuperadosDataWeek}
                    colors={{ titleColor: "#009FE3", primary: "#009FE3", secondary: "#C2E7FF" }}
                />
            </div>

            {/* Emissões na Real Vida Seguros */}
            <div className="flex justify-between space-x-8">
                <div className="w-1/2">
                    <div className="flex justify-between items-center mb-4">
                        <span className="font-black text-xl text-lf-blue">Emissões na Real Vida Seguros</span>
                        <MonthSelect />
                    </div>
                    <div className="relative flex items-center w-full h-36 space-x-4">
                        {bigNumbers.map((item, index) => (
                            <CardBigNumbers key={index} title={item.label} value={item.value} />
                        ))}
                    </div>
                </div>

                {/* Navegar por Objetivo */}
                <div className="w-1/2">
                    <div className="flex justify-between items-center mb-4">
                        <span className="font-black text-xl text-lf-blue">Navegar por objetivo</span>
                    </div>
                    <div className="relative flex items-center bg-lf-light-blue rounded-3xl h-36 pl-5 space-x-4">
                        <span className="text-sm text-lf-blue">{`<< Mais`}</span>
                        <div className="flex space-x-2">
                            <CardObjective textColor="text-lf-orange" title="Propostas" route={route("homepage")} />
                            <CardObjective textColor="text-lf-orange" title="Apoio ao Cliente" route={route("homepage")} />
                            <CardObjective textColor="text-lf-orange" title="Produção" route={route("homepage")} />
                        </div>
                        <div className="absolute right-0 translate-x-12">
                            <CardObjective backgroundColor="bg-lf-blue" title="Pagamentos em Atraso" route={route("homepage")} />
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
