import React from "react";
import Chart2 from "@/Components/Chart2";
import WeeklyDoughnutChart from "@/Components/WeeklyDoughnutChart";
import CardBigNumbers from "@/Components/Dashboard/Card";
import { IoCaretUpOutline } from "react-icons/io5";
import { Bar } from "react-chartjs-2";
import InfoTip from "@/Components/InfoTip";

/**
 * LF-1376 — o separador «Total» tem três blocos com títulos diferentes
 * («Gastos em Internos», «Gastos em Comissões», «Gastos em Despesas») mas
 * DESENHA O MESMO: os três gráficos recebem o mesmo array (`dash.gastosInternos`)
 * e os seis cartões de número são duas variáveis repetidas três vezes. Não é um
 * bug de dados — é a mesma secção copiada três vezes no ecrã.
 *
 * Aqui só se acrescenta o ⓘ que diz isso, porque retirar dois dos três blocos é
 * uma proposta: com Features::experimental() ligada o separador não faz parte do
 * painel da Financeira. Ver docs/dashboards/financeira.md.
 */
const HINTS = {
    chart:
        "Gasto em comissões da empresa por mês, no ano civil em curso, pelo mês A QUE a comissão diz respeito. Nota: os três gráficos deste separador recebem exatamente o mesmo array — o título muda, os dados não. Só o primeiro está a somar as comissões dos internos no nome; na prática todos somam as comissões de toda a gente, e os salários internos não entram em nenhum.",
    entradas:
        "Soma do prémio total dos recibos de cliente pagos na Real Vida com data de pagamento no mês corrente. É o prémio que o cliente pagou à seguradora, não receita da L&F. O mesmo valor está repetido nos três blocos desta página.",
    gastos:
        "Comissões com ano/mês iguais ao mês corrente mais os salários internos lançados para esse mês. A percentagem compara com o mês anterior. O mesmo valor está repetido nos três blocos desta página.",
};

const BlockTitle = ({ title, hint }) => (
    <p className="font-black text-lg sm:text-xl pb-2 text-primary">
        {title}
        <InfoTip
            label={`Como funciona "${title}"`}
            className="ml-1 align-middle text-gray-400 hover:text-accent transition-colors"
            contentClassName="text-left font-normal"
        >
            {hint}
        </InfoTip>
    </p>
);

/** Cartão de número com ⓘ e marcador para o teste de cobertura. */
const NumberCard = ({ title, cardName, hint, children }) => (
    <div className="p-2 sm:p-4 bg-white rounded-2xl" data-dashboard-card={cardName ?? title}>
        <p className="font-black text-lg sm:text-xl pb-2 text-primary">
            {title}
            <InfoTip
                label={`O que conta em "${cardName ?? title}"`}
                className="ml-1 align-middle text-gray-400 hover:text-accent transition-colors"
                contentClassName="text-left font-normal"
            >
                {hint}
            </InfoTip>
        </p>
        {children}
    </div>
);

export default function TotalDashboard({ resultados }) {

    const labelColors = { titleColor: "#FF6600", barColor: "#FF6600" }

    const labels = resultados?.dash?.labels || ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
    const data = resultados?.dash?.gastosInternos || resultados?.dash?.recuperados || [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]
    
    // Get financial metrics from resultados
    const entradasMes = resultados?.financial?.entradasMes ?? 0
    const gastosMes = resultados?.financial?.gastosMes ?? 0
    const variacaoEntradas = resultados?.financial?.variacaoEntradas ?? 0
    const variacaoGastos = resultados?.financial?.variacaoGastos ?? 0

    return (
        <section className="space-y-6 sm:space-y-8 md:space-y-10">
            <div className="bg-white rounded-3xl rounded-tr-none p-4 sm:p-6 md:p-8 lg:p-10">
                <div className="flex flex-col xl:flex-row gap-6 sm:gap-8">
                    <div className="w-full xl:w-3/4 min-w-0">
                        <div className="p-2 sm:p-4">
                            <BlockTitle title="Total de Gastos em Internos" hint={HINTS.chart} />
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
                    <div className="w-full xl:w-1/4 xl:pt-14 text-center flex flex-col gap-4 sm:gap-6">
                        <NumberCard title="Entradas Neste Mês" hint={HINTS.entradas}>
                            <p className="font-black text-2xl sm:text-3xl md:text-4xl pb-2 text-accent break-words">{entradasMes.toLocaleString("de-DE")}€</p>
                            {variacaoEntradas !== 0 && (
                                <p className={`${variacaoEntradas > 0 ? 'text-green-600' : 'text-red-600'} pb-2 text-xs flex justify-center items-center gap-1`}>
                                    <IoCaretUpOutline className="inline" /> {Math.abs(variacaoEntradas)}% vs mês passado
                                </p>
                            )}
                        </NumberCard>
                        <NumberCard title="Gastos Neste Mês" hint={HINTS.gastos}>
                            <p className="font-black text-2xl sm:text-3xl md:text-4xl pb-2 text-accent break-words">{gastosMes.toLocaleString("de-DE")}€</p>
                            {variacaoGastos !== 0 && (
                                <p className={`${variacaoGastos > 0 ? 'text-green-600' : 'text-red-600'} pb-2 text-xs flex justify-center items-center gap-1`}>
                                    <IoCaretUpOutline className="inline" /> {Math.abs(variacaoGastos)}% vs mês passado
                                </p>
                            )}
                        </NumberCard>
                    </div>
                </div>
            </div>
            <div className="bg-white rounded-3xl p-4 sm:p-6 md:p-8 lg:p-10">
                <div className="flex flex-col xl:flex-row gap-6 sm:gap-8">
                    <div className="w-full xl:w-3/4 min-w-0">
                        <div className="p-2 sm:p-4">
                            <BlockTitle title="Total de Gastos em Comissões" hint={HINTS.chart} />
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
                    <div className="w-full xl:w-1/4 xl:pt-14 text-center flex flex-col gap-4 sm:gap-6">
                        <NumberCard title="Entradas Neste Mês" hint={HINTS.entradas}>
                            <p className="font-black text-2xl sm:text-3xl md:text-4xl pb-2 text-accent break-words">{entradasMes.toLocaleString("de-DE")}€</p>
                            {variacaoEntradas !== 0 && (
                                <p className={`${variacaoEntradas > 0 ? 'text-green-600' : 'text-red-600'} pb-2 text-xs flex justify-center items-center gap-1`}>
                                    <IoCaretUpOutline className="inline" /> {Math.abs(variacaoEntradas)}% vs mês passado
                                </p>
                            )}
                        </NumberCard>
                        <NumberCard title="Gastos Neste Mês" hint={HINTS.gastos}>
                            <p className="font-black text-2xl sm:text-3xl md:text-4xl pb-2 text-accent break-words">{gastosMes.toLocaleString("de-DE")}€</p>
                            {variacaoGastos !== 0 && (
                                <p className={`${variacaoGastos > 0 ? 'text-green-600' : 'text-red-600'} pb-2 text-xs flex justify-center items-center gap-1`}>
                                    <IoCaretUpOutline className="inline" /> {Math.abs(variacaoGastos)}% vs mês passado
                                </p>
                            )}
                        </NumberCard>
                    </div>
                </div>
            </div>
            <div className="bg-white rounded-3xl p-4 sm:p-6 md:p-8 lg:p-10">
                <div className="flex flex-col xl:flex-row gap-6 sm:gap-8">
                    <div className="w-full xl:w-3/4 min-w-0">
                        <div className="p-2 sm:p-4">
                            <BlockTitle title="Total de Gastos em Despesas" hint={HINTS.chart} />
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
                    <div className="w-full xl:w-1/4 xl:pt-14 text-center flex flex-col gap-4 sm:gap-6">
                        <NumberCard title="Entradas Neste Mês" hint={HINTS.entradas}>
                            <p className="font-black text-2xl sm:text-3xl md:text-4xl pb-2 text-accent break-words">{entradasMes.toLocaleString("de-DE")}€</p>
                            {variacaoEntradas !== 0 && (
                                <p className={`${variacaoEntradas > 0 ? 'text-green-600' : 'text-red-600'} pb-2 text-xs flex justify-center items-center gap-1`}>
                                    <IoCaretUpOutline className="inline" /> {Math.abs(variacaoEntradas)}% vs mês passado
                                </p>
                            )}
                        </NumberCard>
                        <NumberCard title="Gastos Neste Mês" hint={HINTS.gastos}>
                            <p className="font-black text-2xl sm:text-3xl md:text-4xl pb-2 text-accent break-words">{gastosMes.toLocaleString("de-DE")}€</p>
                            {variacaoGastos !== 0 && (
                                <p className={`${variacaoGastos > 0 ? 'text-green-600' : 'text-red-600'} pb-2 text-xs flex justify-center items-center gap-1`}>
                                    <IoCaretUpOutline className="inline" /> {Math.abs(variacaoGastos)}% vs mês passado
                                </p>
                            )}
                        </NumberCard>
                    </div>
                </div>
            </div>
        </section>
    );
}
