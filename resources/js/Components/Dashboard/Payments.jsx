import React from "react";
import CardObjective from "@/Components/Dashboard/CardObjective";
import { IoCaretDownOutline, IoCaretUpOutline } from "react-icons/io5";
import RankingTeam from "./RankingTeam";
import CampanhaSelect from "./CampanhaSelect";
import PolicyStatusCounter from "./PolicyStatusCounter";
import { IoIosCheckmarkCircle } from "react-icons/io";
import { MdCancel } from "react-icons/md";
import { TbClockHour9Filled } from "react-icons/tb";
import WeeklyDoughnutChart from "../WeeklyDoughnutChart";
import { Doughnut } from "react-chartjs-2";

export default function PaymentsDashboard({ resultados }) {
    // Get payment totals
    const totalGastos = resultados?.payments?.totalGastos ?? 0;
    const ultimoMes = resultados?.payments?.ultimoMes ?? 0;
    const objetivoMensal = resultados?.payments?.objetivoMensal ?? 0;
    const variacaoGastos = resultados?.payments?.variacaoGastos ?? 0;
    const variacaoUltimoMes = resultados?.payments?.variacaoUltimoMes ?? 0;
    const variacaoObjetivo = resultados?.payments?.variacaoObjetivo ?? 0;
    
    // Get policy counts
    const pagamentosGrupoInterno = resultados?.payments?.grupoInterno || {};
    const pagamentosComissoes = resultados?.payments?.comissoes || {};
    const pagamentosCarteiras = resultados?.payments?.carteiras || {};
    
    // Get profit/loss data
    const lucros = resultados?.payments?.lucros || {
        labels: [],
        values: [],
        valueMax: 0,
        colors: {
            titleColor: "#222",
            primary: "#00a4df",
            secondary: "#F9F9F9",
            red: "#FF0000",
        },
    };
    
    // Get ranking data
    const vouchersEntregues = resultados?.payments?.vouchersEntregues || [];

    return (
        <section className="flex flex-col xl:flex-row gap-4 sm:gap-6">
            <div
                className={
                    "w-full xl:w-1/4 justify-between flex flex-col text-center xl:pr-4 gap-4 sm:gap-6"
                }
            >
                <div className={"bg-white p-4 sm:p-6"}>
                    <p className="text-primary text-base sm:text-lg font-bold">
                        <b>Total de Gastos</b>
                    </p>
                    <p className="text-black text-base sm:text-lg m-2 break-words">{totalGastos.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}€</p>
                    {variacaoGastos !== 0 && (
                        <p className={`${variacaoGastos > 0 ? 'text-green-600' : 'text-red-600'} text-xs`}>
                            <IoCaretUpOutline className="inline" /> {Math.abs(variacaoGastos)}% vs mês
                            passado
                        </p>
                    )}
                </div>
                <div className={"bg-white p-4 sm:p-6"}>
                    <p className="text-primary text-base sm:text-lg font-bold">
                        <b>Último mês</b>
                    </p>
                    <p className="text-black text-base sm:text-lg m-2 break-words">{ultimoMes.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}€</p>
                    {variacaoUltimoMes !== 0 && (
                        <p className={`${variacaoUltimoMes > 0 ? 'text-green-600' : 'text-red-600'} text-xs`}>
                            {variacaoUltimoMes > 0 ? <IoCaretUpOutline className="inline" /> : <IoCaretDownOutline className="inline" />} {Math.abs(variacaoUltimoMes)}% vs mês
                            passado
                        </p>
                    )}
                </div>
                <div className={"bg-white p-4 sm:p-6"}>
                    <p className="text-primary text-base sm:text-lg font-bold">
                        <b>Objetivo Mensal</b>
                    </p>
                    <p className="text-black text-base sm:text-lg m-2 break-words">{objetivoMensal.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}€</p>
                    {variacaoObjetivo !== 0 && (
                        <p className={`${variacaoObjetivo > 0 ? 'text-green-600' : 'text-red-600'} text-xs`}>
                            <IoCaretUpOutline className="inline" /> {Math.abs(variacaoObjetivo)}% vs mês
                            passado
                        </p>
                    )}
                </div>
            </div>
            <div className={"w-full xl:w-3/4 bg-white p-4 sm:p-6"}>
                <div className="flex flex-col xl:flex-row gap-6 sm:gap-8">
                    <div className={"w-full xl:w-1/2 xl:pr-4"}>
                        <div className="text-primary font-black text-lg sm:text-xl">
                            Pagamentos Grupo Interno
                        </div>
                        <div className="mt-5 mb-6 sm:mb-8 grid grid-cols-1 sm:grid-cols-3 gap-3 sm:gap-x-5">
                            <PolicyStatusCounter
                                status="Aprovadas"
                                numberOfPolicies={pagamentosGrupoInterno.aprovadas ?? 0}
                                plusHyperLinkRoute={route("payments.internal")}
                                Icon={
                                    <IoIosCheckmarkCircle
                                        size="20"
                                        color="#39B54A"
                                    />
                                }
                            />
                            <PolicyStatusCounter
                                status="Em falta"
                                numberOfPolicies={pagamentosGrupoInterno.emFalta ?? 0}
                                plusHyperLinkRoute={route("payments.internal")}
                                Icon={<MdCancel size="20" color="#FF0000" />}
                            />
                            <PolicyStatusCounter
                                status="Pendentes"
                                numberOfPolicies={pagamentosGrupoInterno.pendentes ?? 0}
                                plusHyperLinkRoute={route("payments.internal")}
                                Icon={
                                    <TbClockHour9Filled
                                        size="20"
                                        color="#FCEE21"
                                    />
                                }
                            />
                        </div>
                        <div className="text-primary font-black text-lg sm:text-xl">
                            Pagamentos de Comissões
                        </div>
                        <div className="mt-5 mb-6 sm:mb-8 grid grid-cols-1 sm:grid-cols-3 gap-3 sm:gap-x-5">
                            <PolicyStatusCounter
                                status="Aprovadas"
                                numberOfPolicies={pagamentosComissoes.aprovadas ?? 0}
                                plusHyperLinkRoute={route("commissions.financial")}
                                Icon={
                                    <IoIosCheckmarkCircle
                                        size="20"
                                        color="#39B54A"
                                    />
                                }
                            />
                            <PolicyStatusCounter
                                status="Em falta"
                                numberOfPolicies={pagamentosComissoes.emFalta ?? 0}
                                plusHyperLinkRoute={route("commissions.financial")}
                                Icon={<MdCancel size="20" color="#FF0000" />}
                            />
                            <PolicyStatusCounter
                                status="Pendentes"
                                numberOfPolicies={pagamentosComissoes.pendentes ?? 0}
                                plusHyperLinkRoute={route("commissions.financial")}
                                Icon={
                                    <TbClockHour9Filled
                                        size="20"
                                        color="#FCEE21"
                                    />
                                }
                            />
                        </div>
                        <div className="text-primary font-black text-lg sm:text-xl">
                            Pagamentos de Carteiras
                        </div>
                        <div className="mt-5 mb-6 sm:mb-8 grid grid-cols-1 sm:grid-cols-3 gap-3 sm:gap-x-5">
                            <PolicyStatusCounter
                                status="Aprovadas"
                                numberOfPolicies={pagamentosCarteiras.aprovadas ?? 0}
                                plusHyperLinkRoute={route("policies")}
                                Icon={
                                    <IoIosCheckmarkCircle
                                        size="20"
                                        color="#39B54A"
                                    />
                                }
                            />
                            <PolicyStatusCounter
                                status="Em falta"
                                numberOfPolicies={pagamentosCarteiras.emFalta ?? 0}
                                plusHyperLinkRoute={route("policies")}
                                Icon={<MdCancel size="20" color="#FF0000" />}
                            />
                            <PolicyStatusCounter
                                status="Pendentes"
                                numberOfPolicies={pagamentosCarteiras.pendentes ?? 0}
                                plusHyperLinkRoute={route("policies")}
                                Icon={
                                    <TbClockHour9Filled
                                        size="20"
                                        color="#FCEE21"
                                    />
                                }
                            />
                        </div>
                    </div>
                    <div className={"w-full xl:w-1/2 xl:pl-4"}>
                        <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                            <span className="text-primary font-black text-lg sm:text-xl">
                                Vouchers Entregues
                            </span>
                            <CampanhaSelect />
                        </div>
                        <div
                            className="h-56 sm:h-64 mt-4 pr-2 overflow-y-scroll"
                            style={{
                                scrollbarColor: "rgb(0 164 223) #FFF",
                                scrollbarWidth: "thin",
                            }}
                        >
                            <RankingTeam
                                itens={vouchersEntregues.length > 0 ? vouchersEntregues : []}
                            />
                        </div>

                        <div className="text-primary mb-4 mt-4 font-black text-lg sm:text-xl">
                            Lucros e Prejuízos
                        </div>
                        <div className="flex flex-wrap sm:flex-nowrap justify-center sm:justify-around gap-4 sm:gap-2">
                            {lucros.values && lucros.values.length > 0 ? lucros.values.map((value, index) => (
                                <div
                                    key={index}
                                    className="text-center flex-shrink-0 min-w-[70px] sm:min-w-[80px] max-w-[90px] sm:max-w-[100px]"
                                >
                                    <p className="mb-2 text-xs whitespace-nowrap">
                                        {lucros.labels[index]}
                                    </p>
                                    <div className="relative w-full aspect-square max-w-[80px] sm:max-w-[90px] mx-auto">
                                        <Doughnut
                                            data={{
                                                datasets: [
                                                    {
                                                        data: [
                                                            value,
                                                            value - lucros.valueMax,
                                                        ],
                                                        backgroundColor: [
                                                            value > 0
                                                                ? lucros.colors
                                                                      .primary
                                                                : lucros.colors.red,
                                                            lucros.colors.secondary,
                                                        ],
                                                        borderWidth: 0,
                                                    },
                                                ],
                                            }}
                                            options={{
                                                cutout: "80%",
                                                plugins: {
                                                    tooltip: { enabled: false },
                                                    legend: { display: false },
                                                },
                                                maintainAspectRatio: true,
                                                responsive: true,
                                            }}
                                        />
                                        <div className="absolute inset-0 flex items-center justify-center">
                                            <span className="text-xs sm:text-sm font-bold" style={{
                                                color:
                                                    value > 0
                                                        ? lucros.colors.primary
                                                        : lucros.colors.red,
                                            }}>
                                                {(value > 9 ? "+" : "-") + value}
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            )) : null}
                        </div>
                    </div>
                </div>
                {/* Navegar por Objetivo */}
                {/* TODO: Commented out for now - will be re-enabled in the future */}
                {/* <div className="w-full pt-4 sm:pt-6">
                    <div className="text-primary mb-4 sm:mb-6 font-black text-lg sm:text-xl">
                        Navegar por objetivo
                    </div>
                    <div className="bg-primary-light rounded-3xl p-3 sm:p-5">
                        <div className="grid grid-cols-2 sm:hidden gap-2">
                            <CardObjective
                                title="Calendário"
                                route={route("calendar")}
                            />
                            <CardObjective
                                title="Documentos"
                                route={route("documents")}
                            />
                            <CardObjective
                                title="Pagamentos"
                                route={route("dashboard.payments")}
                            />
                            <CardObjective
                                title="Vouchers"
                                route={`${route("coming-soon")}?feature=${encodeURIComponent("Vouchers")}`}
                            />
                            <CardObjective
                                title="Carteiras"
                                route={`${route("coming-soon")}?feature=${encodeURIComponent("Carteiras")}`}
                            />
                            <CardObjective
                                title="Avaliar"
                                route={route("performance.analysis.personal")}
                            />
                            <CardObjective
                                title="Efetuar Pagamentos"
                                route={route("payments.internal")}
                            />
                        </div>

                        <div className="hidden sm:flex items-center min-h-[7rem]">
                            <span className="text-xs sm:text-sm text-primary whitespace-nowrap flex-shrink-0 mr-4 cursor-pointer hover:text-accent">{`<< Mais`}</span>
                            <div className="flex space-x-2 overflow-x-auto flex-1">
                                <CardObjective
                                    title="Calendário"
                                    route={route("calendar")}
                                />
                                <CardObjective
                                    title="Documentos"
                                    route={route("documents")}
                                />
                                <CardObjective
                                    title="Pagamentos"
                                    route={route("dashboard.payments")}
                                />
                                <CardObjective
                                    title="Vouchers"
                                    route={`${route("coming-soon")}?feature=${encodeURIComponent("Vouchers")}`}
                                />
                                <CardObjective
                                    title="Carteiras"
                                    route={`${route("coming-soon")}?feature=${encodeURIComponent("Carteiras")}`}
                                />
                                <CardObjective
                                    title="Avaliar"
                                    route={route("performance.analysis.personal")}
                                />
                                <CardObjective
                                    title="Efetuar Pagamentos"
                                    route={route("payments.internal")}
                                />
                            </div>
                        </div>
                    </div>
                </div> */}
            </div>
        </section>
    );
}
