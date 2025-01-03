import { FaLeftRight, FaRightFromBracket, FaRightLong } from "react-icons/fa6";
import AllDashboard from "./AllDashboard";
import MonthSelect from "./MonthSelect";
import {
    BiBox,
    BiChevronRight,
    BiChevronsRight,
    BiSolidBox,
} from "react-icons/bi";
import { Bar, Doughnut } from "react-chartjs-2";
import { FaArrowLeft, FaArrowRight, FaBox } from "react-icons/fa";
import { IoMdListBox } from "react-icons/io";
import WeeklyDoughnutChart from "../WeeklyDoughnutChart";
import Chart2 from "../Chart2";
import IconLFFormatura from "../IconLF/IconLFFormatura";
import IconLFFormacao from "../IconLF/IconLFFormacao";
import IconLFCalendario from "../IconLF/IconLFCalendario";
import NavigatePerObjective from "./NavigatePerObjective";
import Calendar from "../CalendarBox";

export default function MarketingDashboard({ role, reference, resultados }) {
    return (
        <>
            <section className="relative">
                <div className="absolute z-10 top-0 right-0 -translate-y-12">
                    <MonthSelect />
                </div>
                <div className="relative mt-8 grid grid-cols-2">
                    <div className="pr-4">
                        <div className="bg-white p-4 grid grid-cols-3">
                            <div className="pr-4">
                                <div className="bg-lf-light-blue rounded-xl p-4 relative">
                                    <div className="fill-lf-orange absolute right-1 top-8">
                                        <IconLFFormatura
                                            width={50}
                                            height={50}
                                        />
                                    </div>
                                    <p className="text-xs text-lf-blue">
                                        Número de Formandos
                                    </p>
                                    <p className="text-3xl font-bold text-lf-blue">
                                        <b>105</b>
                                    </p>
                                    <p className="text-xs flex text-lf-orange">
                                        Ver mais{" "}
                                        <BiChevronsRight className="text-md" />
                                    </p>
                                </div>
                            </div>
                            <div className="pr-4">
                                <div className="bg-lf-light-blue rounded-xl p-4 relative">
                                    <div className="fill-lf-orange absolute right-1 top-8">
                                        <IconLFFormacao
                                            width={50}
                                            height={50}
                                        />
                                    </div>
                                    <p className="text-xs text-lf-blue">
                                        Número de Formandos
                                    </p>
                                    <p className="text-3xl font-bold text-lf-blue">
                                        <b>02</b>
                                    </p>
                                    <p className="text-xs flex text-lf-orange">
                                        Ver mais{" "}
                                        <BiChevronsRight className="text-md" />
                                    </p>
                                </div>
                            </div>
                            <div>
                                <div className="bg-lf-light-blue rounded-xl p-4 relative">
                                    <div className="fill-lf-orange absolute right-1 top-8">
                                        <IconLFCalendario
                                            width={50}
                                            height={50}
                                        />
                                    </div>
                                    <p className="text-xs text-lf-blue">
                                        Número de Formandos
                                    </p>
                                    <p className="text-3xl font-bold text-lf-blue">
                                        <b>02</b>
                                    </p>
                                    <p className="text-xs flex text-lf-orange">
                                        Ver mais{" "}
                                        <BiChevronsRight className="text-md" />
                                    </p>
                                </div>
                            </div>
                        </div>
                        <div className="pt-8 grid grid-cols-2">
                            <div className="pr-2">
                                <div className="p-4 bg-white">
                                    <p className="font-bold uppercase pb-2 text-lf-blue">
                                        <b>Última Formação de Consultores</b>
                                    </p>
                                    <div className="grid grid-cols-2">
                                        <div>
                                            <p className="text-xs">
                                                Número de presenças
                                                <br />
                                                <b>30</b>
                                            </p>
                                            <p className="text-xs">
                                                Número de faltas
                                                <br />
                                                <b>15</b>
                                            </p>
                                        </div>
                                        <div className="pl-4">
                                            <Doughnut
                                                data={{
                                                    datasets: [
                                                        {
                                                            data: [30, 15],
                                                            backgroundColor: [
                                                                "#00a4df",
                                                                "#ccedf9",
                                                            ],
                                                            borderWidth: 3,
                                                        },
                                                    ],
                                                }}
                                                options={{
                                                    cutout: "80%",
                                                    plugins: {
                                                        tooltip: {
                                                            enabled: false,
                                                        },
                                                        legend: {
                                                            display: false,
                                                        },
                                                    },
                                                }}
                                            />
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div className="pl-2">
                                <div className="p-4 bg-white">
                                    <p className="font-bold uppercase pb-2 text-lf-orange">
                                        <b>Última Formação de Diretores</b>
                                    </p>
                                    <div className="grid grid-cols-2">
                                        <div>
                                            <p className="text-xs">
                                                Número de presenças
                                                <br />
                                                <b>30</b>
                                            </p>
                                            <p className="text-xs">
                                                Número de faltas
                                                <br />
                                                <b>10</b>
                                            </p>
                                        </div>
                                        <div className="pl-4">
                                            <Doughnut
                                                data={{
                                                    datasets: [
                                                        {
                                                            data: [30, 10],
                                                            backgroundColor: [
                                                                "#fe690a",
                                                                "#fde5d5",
                                                            ],
                                                            borderWidth: 3,
                                                        },
                                                    ],
                                                }}
                                                options={{
                                                    cutout: "80%",
                                                    plugins: {
                                                        tooltip: {
                                                            enabled: false,
                                                        },
                                                        legend: {
                                                            display: false,
                                                        },
                                                    },
                                                }}
                                            />
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div className="pt-8">
                            <div className="bg-white p-4 relative">
                                <div className="absolute right-0 text-xs top-4 flex">
                                    <span className="text-orange-300 flex pr-2">
                                        <BiSolidBox className="text-xs" />{" "}
                                        Objetivo
                                    </span>
                                    <span className="flex text-lf-orange  pr-2">
                                        <BiSolidBox className="text-xs" />{" "}
                                        Produção
                                    </span>
                                </div>
                                <p className="font-bold uppercase pb-2 text-lf-orange">
                                    <b>Objetivo da Academia</b>
                                </p>
                                <Bar
                                    data={{
                                        labels: [
                                            "JAN",
                                            "FEV",
                                            "MAR",
                                            "ABR",
                                            "jUN",
                                            "JUL",
                                            "AGO",
                                            "SET",
                                            "OUT",
                                            "NOV",
                                            "DEZ",
                                        ],
                                        datasets: [
                                            {
                                                label: "Objetivo",
                                                data: [
                                                    30, 30, 30, 30, 30, 30, 30,
                                                    30, 30, 30, 30,
                                                ],
                                                borderRadius: 50, // Arredonda os cantos das colunas
                                                backgroundColor:
                                                    "rgba(254, 105, 10, 0.4)",
                                                barThickness: 10, // Mesmo tamanho que a outra barra
                                            },
                                            {
                                                label: "Resultado",
                                                data: [
                                                    18, 20, 24, 15, 20, 24, 15,
                                                    12, 20, 24, 15,
                                                ],
                                                borderRadius: 50, // Arredonda os cantos das colunas
                                                backgroundColor:
                                                    "rgb(254 105 10)",
                                                barThickness: 10, // Mesmo tamanho que a outra barra
                                            },
                                        ],
                                    }}
                                    options={{
                                        responsive: true,
                                        plugins: {
                                            legend: { display: false },
                                        },
                                        scales: {
                                            x: {
                                                stacked: true,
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
                        <div className="pt-8">
                            <div className="bg-white p-4 relative">
                                <p className="font-bold uppercase pb-2 text-lf-blue text-center">
                                    <b>PERFORMANCE DA ÚLTIMA TURMA</b>
                                </p>
                                <div className="grid grid-cols-2">
                                    <div>
                                        <div className="p-4 relative">
                                            <Doughnut
                                                data={{
                                                    datasets: [
                                                        {
                                                            data: [30, 10],
                                                            backgroundColor: [
                                                                "#00a4df",
                                                                "#ccedf9",
                                                            ],
                                                            borderWidth: 10,
                                                        },
                                                    ],
                                                }}
                                                options={{
                                                    cutout: "80%",
                                                    plugins: {
                                                        tooltip: {
                                                            enabled: false,
                                                        },
                                                        legend: {
                                                            display: false,
                                                        },
                                                    },
                                                }}
                                            />
                                            <div className="absolute top-0 left-0 w-full text-center pt-20 font-bold text-lf-orange text-3xl">
                                                <b>85%</b>
                                            </div>
                                            <div className="absolute top-0 left-0 w-full text-center pt-32 text-xs">
                                                Boa pontuação
                                            </div>
                                        </div>
                                    </div>
                                    <div className="pt-12 p-4 grid grid-cols-2 text-xs">
                                        <div>
                                            <p>Percentagem de Presenças</p>
                                            <p className="text-lg text-lf-blue">
                                                85%
                                            </p>
                                            <br />
                                            <p>Classificação Média</p>
                                            <p className="text-lg text-lf-blue">
                                                85%
                                            </p>
                                        </div>
                                        <div>
                                            <p>Percentagem de Presenças</p>
                                            <p className="text-lg text-lf-blue">
                                                85%
                                            </p>
                                            <br />
                                            <p>Classificação Média</p>
                                            <p className="text-lg text-lf-blue">
                                                85%
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div className="pl-4">
                        <div className="bg-white p-4 mb-8 relative">
                            <Calendar />
                        </div>
                        <div className="bg-white p-4 mb-8 relative">
                            <div className="absolute right-4 top-4 flex text-xs">
                                ver mais{" "}
                                <FaArrowRight className="ml-1 pt-1 w-2" />
                            </div>
                            <p>
                                <b>Este Mês</b>
                            </p>
                            {[
                                {
                                    dia: "14",
                                    title: "Formação de Consultores",
                                    schedule:
                                        "13 a 17 de setembro de 2024 - 18h/22h",
                                },
                                {
                                    dia: "02",
                                    title: "Formação de Diretories",
                                    schedule:
                                        "2 a 7 de setembro de 2024 - 18h/22h",
                                },
                            ].map((item, index) => (
                                <div className="flex mt-4">
                                    <div className="mr-4 w-14 h-14 text-center bg-lf-blue rounded-full p-4 font-bold text-white">
                                        {item.dia}
                                    </div>
                                    <div>
                                        <p>
                                            <b>{item.title}</b>
                                            <br />
                                            <small className="text-lf-blue font-bold">
                                                {item.schedule}
                                            </small>
                                        </p>
                                    </div>
                                </div>
                            ))}
                        </div>
                        <div className="bg-white p-4 mb-8">
                            <NavigatePerObjective />
                        </div>
                    </div>
                </div>
            </section>
        </>
    );
}
