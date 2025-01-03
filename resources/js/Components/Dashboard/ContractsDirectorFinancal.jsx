import React from "react";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardObjective from "@/Components/Dashboard/CardObjective";
import CardSingle from "./CardSingle";
import { IoCaretUpOutline } from "react-icons/io5";
import { Bar } from "react-chartjs-2";
import RankingTeam from "./RankingTeam";
import CampanhaSelect from "./CampanhaSelect";

export default function ContractsDirectorFinancal({ resultados }) {

    const labelColors = { titleColor: "#FF6600", barColor: "#FF6600" }

    const labels = ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
    const data = [20, 22, 21, 21, 22, 23, 24, 22, 10, 8, 8, 5]

    return (
        <>
            <section className="flex">
                <div className={'w-80 justify-between flex flex-col text-center pr-4'}>
                    <div className={'bg-white p-6'}>
                        <p className="text-lf-blue text-lg font-bold"><b>Contratos Assinados Neste Mês</b></p>
                        <p className="text-lf-orange pt-2 pb-2 font-bold text-5xl"><b>24</b></p>
                        <p className="text-green-600 text-xs flex justify-center"><IoCaretUpOutline /> 30% vs mês passado</p>
                    </div>
                </div>
                <div className={'w-full bg-white p-6'}>
                    <div className="p-2">
                        <p className="font-black text-xl pb-8 text-lf-blue">Total de Gastos em Internos</p>
                        <Bar
                            data={{
                                labels: labels,
                                datasets: [
                                    {
                                        data,
                                        backgroundColor: labelColors.barColor,
                                        borderColor: labelColors.barColor,
                                        // borderWidth: 1,
                                        borderRadius: 50, // Arredonda os cantos das colunas
                                        barPercentage: 0.4, // Ajusta a largura das colunas
                                        categoryPercentage: 0.9, // Espaçamento entre as barras
                                    },
                                ],
                            }}
                            options={{
                                plugins: {
                                    legend: { display: false },
                                },
                                scales: {
                                    x: {
                                        ticks: {
                                            display: true, // Show only the labels (values)
                                        },
                                        border: {
                                            display: false, // Completely remove the X-axis line
                                        },
                                        grid: {
                                            drawOnChartArea: false, // Remove the vertical grid lines on the chart area
                                            drawBorder: false, // Remove the line at the x-axis border
                                            lineWidth: 0, // Completely remove x-axis line
                                        },
                                    },
                                    y: {
                                        beginAtZero: true,
                                        ticks: {
                                            display: true, // Show only the labels (values)
                                        },
                                        border: {
                                            display: false, // Completely remove the X-axis line
                                        },
                                        grid: {
                                            drawOnChartArea: false, // Remove the vertical grid lines on the chart area
                                            drawBorder: false, // Remove the line at the x-axis border
                                            lineWidth: 0, // Completely remove x-axis line
                                        },
                                    },
                                },
                            }}
                        />
                    </div>
                </div>
            </section>
            <section className="flex pt-6  pr-2">
                <div className={'w-1/2'}>
                    <div className="bg-white p-4">
                        <div className="flex justify-between">
                            <span className="text-lf-blue font-black text-xl">
                                Novos Consultores com Contrato
                            </span>
                            <CampanhaSelect />
                        </div>
                        <div className="h-56 mt-4 pr-2 overflow-y-scroll" style={{ scrollbarColor: 'rgb(0 164 223) #FFF', scrollbarWidth: 'thin' }}>
                            <RankingTeam itens={[
                                { name: 'Person 1', email: 'mail1@mail.com', percent: '46%' },
                                { name: 'Person 2', email: 'mail2@mail.com', percent: '26%' },
                                { name: 'Person 3', email: 'mail3@mail.com', percent: '36%' },
                                { name: 'Person 4', email: 'mail4@mail.com', percent: '16%' },
                                { name: 'Person 5', email: 'mail5@mail.com', percent: '6%' },
                                { name: 'Person 6', email: 'mail5@mail.com', percent: '26%' },
                            ]} />
                        </div>
                    </div>
                </div>
                <div className={'w-1/2 pl-2'}>
                    <div className="bg-white p-4">
                        <div className="text-lf-blue mb-6 font-black text-xl">
                            Navegar por objetivo
                        </div>
                        <div className="relative flex items-center bg-lf-light-blue rounded-3xl h-36 pl-5 space-x-4">
                            <span className="text-sm text-lf-blue">{`<< Mais`}</span>
                            <div className="flex space-x-2">
                                <CardObjective title="Canlendário" route={route("homepage")} />
                                <CardObjective title="Documentos" route={route("homepage")} />
                                <CardObjective title="Carteiras" route={route("homepage")} />
                                <CardObjective title="Efetuar Pagamentos" route={route("homepage")} />
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </>
    );
}
