import React from "react";
import {
    IoAtCircle,
    IoCaretUpOutline,
    IoFastFoodOutline,
    IoFlashlight,
    IoStatsChart,
    IoWifi,
} from "react-icons/io5";
import { ChartDuoLine } from "./ChartDuoLine";
import CardObjective from "./CardObjective";
import { FaLightbulb } from "react-icons/fa";
import { IoIosPhonePortrait, IoIosWater } from "react-icons/io";
import { FaHouseChimney } from "react-icons/fa6";
import { TbSteeringWheel } from "react-icons/tb";
import { GiGearHammer } from "react-icons/gi";
import { MdCleaningServices, MdMonitor } from "react-icons/md";
import { BsFillJournalBookmarkFill } from "react-icons/bs";
import IconLFAgua from "../IconLF/IconLFAgua";
import IconLFSalario from "../IconLF/IconLFSalario";
import IconLFInternet from "../IconLF/IconLFInternet";
import IconLFRenda from "../IconLF/IconLFRenda";
import IconLFLuz from "../IconLF/IconLFLuz";
import IconLFComida from "../IconLF/IconLFComida";
import IconLFViagens from "../IconLF/IconLFVIagens";
import IconLFManutencao from "../IconLF/IconLFManutencao";
import IconLFMateriais from "../IconLF/IconLFMateriais";
import IconLFLimpeza from "../IconLF/IconLFLimpeza";
import IconLFTarifarios from "../IconLF/IconLFTarifarios";
import IconLFContabilidade from "../IconLF/IconLFContabilidade";
import IconLFEstadias from "../IconLF/IconLFEstadias";
import IconLFSegurancaSocial from "../IconLF/IconLFSegurancaSocial";
import IconLFIRC from "../IconLF/IconLFIRC";
import IconLFIVA from "../IconLF/IconLFIVA";
import IconLFAutarquicas from "../IconLF/IconLFAutarquicas";
import IconLFCredito from "../IconLF/IconLFCredito";
import IconLFMeta from "../IconLF/IconLFMeta";
import IconLFComissoesConsultores from "../IconLF/IconLFComissoesConsultores";
import IconLFComissoesDiretores from "../IconLF/IconLFComissoesDiretores";
import IconLFAdvogada from "../IconLF/IconLFAdvogada";
import IconLFSeguros from "../IconLF/IconLFSeguros";
import IconLFDiversos from "../IconLF/IconLFDiversos";

export default function ExpensesDashboard({ resultados }) {
    const canceladosData = resultados?.dash?.cancelados || [];
    const recuperadosData = resultados?.dash?.recuperados || [];
    const labels = resultados?.dash?.labels || [];
    
    // Get expense items from resultados or use empty array (will need backend support)
    const expenseItems = resultados?.expenses?.items || [];
    
    // Get financial totals
    const totalGastos = resultados?.financial?.totalGastos ?? 0;
    const totalEntradas = resultados?.financial?.totalEntradas ?? 0;
    const variacaoGastos = resultados?.financial?.variacaoGastos ?? 0;
    const variacaoEntradas = resultados?.financial?.variacaoEntradas ?? 0;
    
    // Get most expensive expenses
    const despesasMaisCaras = resultados?.expenses?.maisCaras || [];

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20">
            <section className="py-4 sm:py-6 md:py-8 px-4 sm:px-6 md:px-10 pt-6 sm:pt-8 md:pt-10 mb-4 sm:mb-6 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8">
                <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                    <span className="font-black text-lg sm:text-xl text-lf-blue">
                        Total de Despesas e Entradas deste Mês
                    </span>
                    <div className="w-full sm:w-40 flex justify-start sm:justify-end gap-2 sm:gap-0">
                        <span className="flex text-xs mr-1 text-lf-blue whitespace-nowrap">
                            <IoAtCircle className="mr-1 p-0.5" /> Entradas
                        </span>
                        <span className="flex text-xs mr-1 text-lf-orange whitespace-nowrap">
                            <IoAtCircle className="mr-1 p-0.5" /> Despesas
                        </span>
                    </div>
                </div>
                <div className="w-full min-w-0 overflow-hidden">
                    <ChartDuoLine resultados={resultados}></ChartDuoLine>
                </div>
            </section>
            <div className="flex flex-col xl:flex-row gap-4 sm:gap-6">
                <div
                    className={
                        "w-full xl:w-1/2 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3 sm:gap-4 content-start fill-lf-orange"
                    }
                >
                    {(expenseItems.length > 0 ? expenseItems : []).map((item, index) => {
                        return (
                            <div key={index + 1} className="pt-0 pl-0 p-2 sm:p-4">
                                <div className="bg-white text-center shadow-md p-2 sm:p-3">
                                    <p className="flex justify-center">
                                        {item.icon}
                                    </p>
                                    <p className="text-xs pt-2 break-words">{item.text}</p>
                                    <p className="font-black text-lg sm:text-xl md:text-2xl pb-2 text-lf-blue break-words">
                                        {item.value}€
                                    </p>
                                </div>
                            </div>
                        );
                    })}
                </div>
                <div className={"w-full xl:w-1/2 p-4 sm:p-6 bg-white rounded-2xl"}>
                    <div className="p-2 sm:p-4">
                        <p className="font-black text-lg sm:text-xl pb-2 text-lf-blue">
                            Total de Gastos deste Mês
                        </p>
                        <p className="font-black text-2xl sm:text-3xl md:text-4xl pb-2 text-lf-orange break-words">
                            {totalGastos.toLocaleString("de-DE")}€
                        </p>
                        {variacaoGastos !== 0 && (
                            <p className={`${variacaoGastos > 0 ? 'text-green-600' : 'text-red-600'} pb-2 text-xs pl-4 relative`}>
                                <IoCaretUpOutline className="absolute left-0" /> {Math.abs(variacaoGastos)}%
                                vs mês passado
                            </p>
                        )}
                    </div>
                    <div className="p-2 sm:p-4">
                        <p className="font-black text-lg sm:text-xl pb-2 text-lf-blue">
                            Total de Entradas deste Mês
                        </p>
                        <p className="font-black text-2xl sm:text-3xl md:text-4xl pb-2 text-lf-orange break-words">
                            {totalEntradas.toLocaleString("de-DE")}€
                        </p>
                        {variacaoEntradas !== 0 && (
                            <p className={`${variacaoEntradas > 0 ? 'text-green-600' : 'text-red-600'} pb-2 text-xs pl-4 relative`}>
                                <IoCaretUpOutline className="absolute left-0" /> {Math.abs(variacaoEntradas)}%
                                vs mês passado
                            </p>
                        )}
                    </div>
                    <div className="p-2 sm:p-4">
                        <p className="font-black text-lg sm:text-xl pb-2 text-lf-blue">
                            Despesas Mais Caras deste Mês
                        </p>
                        <div className={"grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-2 sm:gap-4"}>
                            {(despesasMaisCaras.length > 0 ? despesasMaisCaras : []).map((item, index) => {
                                return (
                                    <div
                                        key={index + 1}
                                        className="pt-0 pl-0 p-2 sm:p-4 fill-white"
                                    >
                                        <div className="bg-lf-orange text-center text-white shadow-md p-2 sm:p-3">
                                            <p className="flex justify-center">
                                                {item.icon}
                                            </p>
                                            <p className="text-xs pt-2 break-words">
                                                {item.text}
                                            </p>
                                            <p className="font-black text-base sm:text-lg pb-2 break-words">
                                                {item.value}€
                                            </p>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </div>

                    <div className="p-2 sm:p-4">
                        <p className="font-black text-lg sm:text-xl pb-2 sm:pb-4 text-lf-blue">
                            Navegar por objetivo
                        </p>
                    </div>
                    <div className="bg-lf-light-blue rounded-3xl p-3 sm:p-5">
                        {/* Mobile: Grid layout */}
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
                                title="Carteiras"
                                route={`${route("coming-soon")}?feature=${encodeURIComponent("Carteiras")}`}
                            />
                            <CardObjective
                                title="Efetuar Pagamentos"
                                route={route("payments.internal")}
                            />
                        </div>

                        {/* Desktop: Horizontal scroll layout */}
                        <div className="hidden sm:flex items-center min-h-[7rem]">
                            <span className="text-xs sm:text-sm text-lf-blue whitespace-nowrap flex-shrink-0 mr-4 cursor-pointer hover:text-lf-orange">{`<< Mais`}</span>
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
                                    title="Carteiras"
                                    route={`${route("coming-soon")}?feature=${encodeURIComponent("Carteiras")}`}
                                />
                                <CardObjective
                                    title="Efetuar Pagamentos"
                                    route={route("payments.internal")}
                                />
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
