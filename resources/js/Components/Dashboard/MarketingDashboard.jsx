import MonthSelect from "./MonthSelect";
import {
    BiChevronRight,
    BiChevronsRight,
    BiSolidBox,
} from "react-icons/bi";
import { Bar, Doughnut } from "react-chartjs-2";
import { FaArrowRight } from "react-icons/fa";
import WeeklyDoughnutChart from "../WeeklyDoughnutChart";
import Chart2 from "../Chart2";
import IconLFFormatura from "../IconLF/IconLFFormatura";
import IconLFFormacao from "../IconLF/IconLFFormacao";
import IconLFCalendario from "../IconLF/IconLFCalendario";
import NavigatePerObjective from "./NavigatePerObjective";
import LeadsDashboard from "./Leads";
import Calendar from "../CalendarBox";
import { router } from "@inertiajs/react";
import "@/lib/chartPt";

export default function MarketingDashboard({ role, reference, resultados }) {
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
            params.set('marketing_month', monthNumber);
            params.set('marketing_year', currentYear);
        } else {
            params.delete('marketing_month');
            params.delete('marketing_year');
        }
        
        router.get(route('dashboard'), Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };

    // LF-1797 — o cartão «Leads» da página inicial do Marketing abre
    // /painel/leads, mas este painel ignorava `reference` e voltava a desenhar
    // a página do Marketing. Com reference 'leads' desenha o painel de Leads
    // (o mesmo dos outros papéis; o Marketing vê as leads de toda a empresa,
    // Lead::COMPANY_WIDE_ROLES).
    if (reference === "leads") {
        return <LeadsDashboard resultados={resultados} />;
    }

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20">
            <section className="relative">
                <div className="absolute z-10 top-0 right-0 -translate-y-8 sm:-translate-y-12">
                    <MonthSelect onRangeSelect={handleMonthSelect} />
                </div>
                <div className="relative mt-8 sm:mt-12 flex flex-col xl:grid xl:grid-cols-2 gap-4 sm:gap-6">
                    <div className="xl:pr-4 min-w-0">
                        <div className="bg-white p-3 sm:p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                            <div>
                                <div className="bg-primary-light rounded-2xl p-3 sm:p-4 relative min-h-[120px] sm:min-h-[140px]">
                                    <div className="fill-accent absolute right-1 top-6 sm:top-8">
                                        <IconLFFormatura
                                            width={50}
                                            height={50}
                                        />
                                    </div>
                                    <p className="text-xs text-primary">
                                        Número de Formandos
                                    </p>
                                    <p className="text-2xl sm:text-3xl font-bold text-primary break-words">
                                        <b>{resultados?.marketing?.numeroFormandos || 105}</b>
                                    </p>
                                    <a href={`${route("coming-soon")}?feature=${encodeURIComponent("Número de Formandos")}`} className="text-xs flex text-accent-ink mt-2 cursor-pointer hover:text-primary">
                                        Ver mais{" "}
                                        <BiChevronsRight className="text-md" />
                                    </a>
                                </div>
                            </div>
                            <div>
                                <div className="bg-primary-light rounded-2xl p-3 sm:p-4 relative min-h-[120px] sm:min-h-[140px]">
                                    <div className="fill-accent absolute right-1 top-6 sm:top-8">
                                        <IconLFFormacao
                                            width={50}
                                            height={50}
                                        />
                                    </div>
                                    <p className="text-xs text-primary">
                                        Número de Formandos
                                    </p>
                                    <p className="text-2xl sm:text-3xl font-bold text-primary break-words">
                                        <b>{String(resultados?.marketing?.numeroFormacoes || 2).padStart(2, '0')}</b>
                                    </p>
                                    <a href={`${route("coming-soon")}?feature=${encodeURIComponent("Número de Formandos")}`} className="text-xs flex text-accent-ink mt-2 cursor-pointer hover:text-primary">
                                        Ver mais{" "}
                                        <BiChevronsRight className="text-md" />
                                    </a>
                                </div>
                            </div>
                            <div>
                                <div className="bg-primary-light rounded-2xl p-3 sm:p-4 relative min-h-[120px] sm:min-h-[140px]">
                                    <div className="fill-accent absolute right-1 top-6 sm:top-8">
                                        <IconLFCalendario
                                            width={50}
                                            height={50}
                                        />
                                    </div>
                                    <p className="text-xs text-primary">
                                        Número de Formandos
                                    </p>
                                    <p className="text-2xl sm:text-3xl font-bold text-primary break-words">
                                        <b>{String(resultados?.marketing?.numeroFormacoes || 2).padStart(2, '0')}</b>
                                    </p>
                                    <a href={`${route("coming-soon")}?feature=${encodeURIComponent("Número de Formandos")}`} className="text-xs flex text-accent-ink mt-2 cursor-pointer hover:text-primary">
                                        Ver mais{" "}
                                        <BiChevronsRight className="text-md" />
                                    </a>
                                </div>
                            </div>
                        </div>
                        <div className="pt-6 sm:pt-8 grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-0">
                            <div className="sm:pr-2">
                                <div className="p-3 sm:p-4 bg-white rounded-2xl">
                                    <p className="font-bold uppercase pb-2 text-xs sm:text-sm text-primary">
                                        <b>Última Formação de Consultores</b>
                                    </p>
                                    <div className="grid grid-cols-2 gap-2 sm:gap-0">
                                        <div>
                                            <p className="text-xs break-words">
                                                Número de presenças
                                                <br />
                                                <b>{resultados?.marketing?.ultimaFormacaoConsultores?.presencas || 30}</b>
                                            </p>
                                            <p className="text-xs break-words">
                                                Número de faltas
                                                <br />
                                                <b>{resultados?.marketing?.ultimaFormacaoConsultores?.faltas || 15}</b>
                                            </p>
                                        </div>
                                        <div className="pl-2 sm:pl-4 flex items-center justify-center">
                                            <div className="w-full max-w-[100px] sm:max-w-[120px]">
                                                <Doughnut
                                                    data={{
                                                        datasets: [
                                                            {
                                                                data: [
                                                                    resultados?.marketing?.ultimaFormacaoConsultores?.presencas || 30,
                                                                    resultados?.marketing?.ultimaFormacaoConsultores?.faltas || 15
                                                                ],
                                                                backgroundColor: [
                                                                    "#00a4df",
                                                                    "#ccedf9",
                                                                ],
                                                                borderWidth: 3,
                                                            },
                                                        ],
                                                    }}
                                                    options={{
                                                        responsive: true,
                                                        maintainAspectRatio: true,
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
                            <div className="sm:pl-2">
                                <div className="p-3 sm:p-4 bg-white rounded-2xl">
                                    <p className="font-bold uppercase pb-2 text-xs sm:text-sm text-accent-ink">
                                        <b>Última Formação de Diretores</b>
                                    </p>
                                    <div className="grid grid-cols-2 gap-2 sm:gap-0">
                                        <div>
                                            <p className="text-xs break-words">
                                                Número de presenças
                                                <br />
                                                <b>{resultados?.marketing?.ultimaFormacaoDiretores?.presencas || 30}</b>
                                            </p>
                                            <p className="text-xs break-words">
                                                Número de faltas
                                                <br />
                                                <b>{resultados?.marketing?.ultimaFormacaoDiretores?.faltas || 10}</b>
                                            </p>
                                        </div>
                                        <div className="pl-2 sm:pl-4 flex items-center justify-center">
                                            <div className="w-full max-w-[100px] sm:max-w-[120px]">
                                                <Doughnut
                                                    data={{
                                                        datasets: [
                                                            {
                                                                data: [
                                                                    resultados?.marketing?.ultimaFormacaoDiretores?.presencas || 30,
                                                                    resultados?.marketing?.ultimaFormacaoDiretores?.faltas || 10
                                                                ],
                                                                backgroundColor: [
                                                                    "#fe690a",
                                                                    "#fde5d5",
                                                                ],
                                                                borderWidth: 3,
                                                            },
                                                        ],
                                                    }}
                                                    options={{
                                                        responsive: true,
                                                        maintainAspectRatio: true,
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
                        </div>

                        <div className="pt-6 sm:pt-8">
                            <div className="bg-white p-3 sm:p-4 rounded-2xl relative">
                                <div className="absolute right-0 text-xs top-3 sm:top-4 flex flex-col sm:flex-row gap-1 sm:gap-0">
                                    <span className="text-accent-light flex pr-2 whitespace-nowrap">
                                        <BiSolidBox className="text-xs" />{" "}
                                        Objetivo
                                    </span>
                                    <span className="flex text-accent-ink pr-2 whitespace-nowrap">
                                        <BiSolidBox className="text-xs" />{" "}
                                        Produção
                                    </span>
                                </div>
                                <p className="font-bold uppercase pb-2 text-xs sm:text-sm text-accent-ink pr-24 sm:pr-32">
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
                                        maintainAspectRatio: true,
                                        plugins: {
                                            legend: { display: false },
                                        },
                                        scales: {
                                            x: {
                                                stacked: true,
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
                        <div className="pt-6 sm:pt-8">
                            <div className="bg-white p-3 sm:p-4 rounded-2xl relative">
                                <p className="font-bold uppercase pb-2 text-xs sm:text-sm text-primary text-center">
                                    <b>PERFORMANCE DA ÚLTIMA TURMA</b>
                                </p>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-0">
                                    <div>
                                        <div className="p-2 sm:p-4 relative flex justify-center">
                                            <div className="w-full max-w-[200px] sm:max-w-[250px]">
                                                <Doughnut
                                                    data={{
                                                        datasets: [
                                                            {
                                                                data: [
                                                                    resultados?.marketing?.performanceTurma?.presencas || 30,
                                                                    resultados?.marketing?.performanceTurma?.faltas || 10
                                                                ],
                                                                backgroundColor: [
                                                                    "#00a4df",
                                                                    "#ccedf9",
                                                                ],
                                                                borderWidth: 10,
                                                            },
                                                        ],
                                                    }}
                                                    options={{
                                                        responsive: true,
                                                        maintainAspectRatio: true,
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
                                            <div className="absolute top-1/2 left-1/2 transform -translate-x-1/2 -translate-y-1/2 text-center">
                                                <div className="font-bold text-accent-ink text-2xl sm:text-3xl">
                                                    <b>{resultados?.marketing?.performanceTurma?.percentagem || 85}%</b>
                                                </div>
                                                <div className="text-xs mt-1">
                                                    {resultados?.marketing?.performanceTurma?.classificacao || "Boa pontuação"}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div className="pt-4 sm:pt-12 p-2 sm:p-4 grid grid-cols-2 gap-2 sm:gap-0 text-xs">
                                        <div>
                                            <p className="break-words">Percentagem de Presenças</p>
                                            <p className="text-base sm:text-lg text-primary break-words">
                                                {resultados?.marketing?.performanceTurma?.percentagemPresencas || 85}%
                                            </p>
                                            <br />
                                            <p className="break-words">Classificação Média</p>
                                            <p className="text-base sm:text-lg text-primary break-words">
                                                {resultados?.marketing?.performanceTurma?.classificacaoMedia || 85}%
                                            </p>
                                        </div>
                                        <div>
                                            <p className="break-words">Percentagem de Presenças</p>
                                            <p className="text-base sm:text-lg text-primary break-words">
                                                {resultados?.marketing?.performanceTurma?.percentagemPresencas2 || 85}%
                                            </p>
                                            <br />
                                            <p className="break-words">Classificação Média</p>
                                            <p className="text-base sm:text-lg text-primary break-words">
                                                {resultados?.marketing?.performanceTurma?.classificacaoMedia2 || 85}%
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div className="xl:pl-4 min-w-0">
                        <div className="bg-white p-3 sm:p-4 mb-6 sm:mb-8 rounded-2xl relative">
                            <Calendar />
                        </div>
                        <div className="bg-white p-3 sm:p-4 mb-6 sm:mb-8 rounded-2xl relative">
                            <a href={route("calendar")} className="absolute right-3 sm:right-4 top-3 sm:top-4 flex text-xs cursor-pointer hover:text-accent-ink">
                                ver mais{" "}
                                <FaArrowRight className="ml-1 pt-1 w-2" />
                            </a>
                            <p className="text-sm sm:text-base">
                                <b>Este Mês</b>
                            </p>
                            {(resultados?.marketing?.eventosEsteMes || [
                                {
                                    dia: "14",
                                    title: "Formação de Consultores",
                                    schedule:
                                        "13 a 17 de setembro de 2024 - 18h/22h",
                                },
                                {
                                    dia: "02",
                                    title: "Formação de Diretores",
                                    schedule:
                                        "2 a 7 de setembro de 2024 - 18h/22h",
                                },
                            ]).map((item, index) => (
                                <div key={index} className="flex mt-4 gap-3 sm:gap-4">
                                    <div className="w-12 h-12 sm:w-14 sm:h-14 flex-shrink-0 text-center bg-primary rounded-full flex items-center justify-center font-bold text-white text-xs sm:text-sm">
                                        {item.dia}
                                    </div>
                                    <div className="min-w-0 flex-1">
                                        <p className="text-xs sm:text-sm break-words">
                                            <b>{item.title}</b>
                                            <br />
                                            <small className="text-primary font-bold break-words">
                                                {item.schedule}
                                            </small>
                                        </p>
                                    </div>
                                </div>
                            ))}
                        </div>
                        <div className="bg-white p-3 sm:p-4 mb-6 sm:mb-8 rounded-2xl">
                            {/* Same pinned pair as the Equipa tab — see the
                                note there for why "Submeter" is gone. */}
                            <NavigatePerObjective
                                fixed={["proposal-review", "simulate"]}
                                defaults={["processes", "leads", "at-risk", "calendar"]}
                            />
                        </div>
                    </div>
                </div>
            </section>
        </div>
    );
}
