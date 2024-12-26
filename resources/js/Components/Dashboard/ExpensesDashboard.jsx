import React from "react";
import { IoAtCircle, IoCaretUpOutline, IoFastFoodOutline, IoFlashlight, IoStatsChart, IoWifi } from "react-icons/io5";
import { ChartDuoLine } from "./ChartDuoLine";
import CardObjective from "./CardObjective";
import { FaLightbulb } from "react-icons/fa";
import { IoIosPhonePortrait, IoIosWater } from "react-icons/io";
import { FaHouseChimney } from "react-icons/fa6";
import { TbSteeringWheel } from "react-icons/tb";
import { GiGearHammer } from "react-icons/gi";
import { MdCleaningServices, MdMonitor } from "react-icons/md";
import { BsFillJournalBookmarkFill } from "react-icons/bs";

export default function ExpensesDashboard({ resultados }) {

    const canceladosData = resultados?.dash?.cancelados || [];
    const recuperadosData = resultados?.dash?.recuperados || [];
    const labels = resultados?.dash?.labels || [];


    return (
        <div>
            <section className="py-4 px-10 pt-10 mb-4 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-8">
                <div className="flex justify-between items-center mb-4">
                    <span className="font-black text-xl text-lf-blue">Total de Despesas e Entradas deste Mês</span>
                    <div className="w-40 flex justify-end">
                        <span className="flex text-xs mr-1 text-lf-blue"><IoAtCircle className="mr-1 p-0.5" /> Entradas</span>
                        <span className="flex text-xs mr-1 text-lf-orange"><IoAtCircle className="mr-1 p-0.5" /> Despesas</span>
                    </div>
                </div>
                <div>
                    <ChartDuoLine></ChartDuoLine>
                </div>
            </section>
            <div className="flex">
                <div className={'w-1/2 grid grid-cols-4 content-start'}>
                    {[
                        { text: 'Luz', icon: <FaLightbulb className="text-lf-orange w-full h-8" />, value: 800 },
                        { text: 'Água', icon: <IoIosWater className="text-lf-orange w-full h-8" />, value: 1300 },
                        { text: 'Internet', icon: <IoWifi className="text-lf-orange w-full h-8" />, value: 300 },
                        { text: 'Renda', icon: <FaHouseChimney className="text-lf-orange w-full h-8" />, value: 2300 },
                        { text: 'Comida', icon: <IoFastFoodOutline className="text-lf-orange w-full h-8" />, value: 280 },
                        { text: 'Viagens', icon: <TbSteeringWheel className="text-lf-orange w-full h-8" />, value: 280 },
                        { text: 'Manutenções', icon: <GiGearHammer className="text-lf-orange w-full h-8" />, value: 280 },
                        { text: 'Materiais', icon: <MdMonitor className="text-lf-orange w-full h-8" />, value: 280 },
                        { text: 'Limpeza', icon: <MdCleaningServices className="text-lf-orange w-full h-8" />, value: 80 },
                        { text: 'Tarifários', icon: <IoIosPhonePortrait className="text-lf-orange w-full h-8" />, value: 80 },
                        { text: 'Contabilidade', icon: <IoStatsChart className="text-lf-orange w-full h-8" />, value: 140 },
                        { text: 'Estadias', icon: <BsFillJournalBookmarkFill className="text-lf-orange w-full h-8" />, value: 240 },
                    ].map((item, index) => {
                        return (
                            <div key={index + 1} className="pt-0 pl-0 p-4">
                                <div className="bg-white text-center shadow-md p-2">
                                    <p className="flex justify-center">{item.icon}</p>
                                    <p className="text-xs pt-2">{item.text}</p>
                                    <p className="font-black text-2xl pb-2 text-lf-blue">{item.value}€</p>
                                </div>
                            </div>
                        )
                    })}
                </div>
                <div className={'w-1/2 p-4 bg-white'}>
                    <div className="p-2">
                        <p className="font-black text-xl pb-2 text-lf-blue">Total de Gastos deste Mês</p>
                        <p className="font-black text-4xl pb-2 text-lf-orange">11 568€</p>
                        <p className="text-green-600 pb-2 text-xs pl-4 relative"><IoCaretUpOutline className="absolute left-0" /> 30% vs mês passado</p>
                    </div>
                    <div className="p-2">
                        <p className="font-black text-xl pb-2 text-lf-blue">Total de Entradas deste Mês</p>
                        <p className="font-black text-4xl pb-2 text-lf-orange">11 568€</p>
                        <p className="text-green-600 pb-2 text-xs pl-4 relative"><IoCaretUpOutline className="absolute left-0" /> 30% vs mês passado</p>
                    </div>
                    <div className="p-2">
                        <p className="font-black text-xl pb-2 text-lf-blue">Despesas Mais Caras deste Mês</p>
                        <div className={'grid grid-cols-4'}>
                            {[
                                { text: 'Luz', icon: <FaLightbulb className="text-white w-full h-5" />, value: 800 },
                                { text: 'Água', icon: <IoIosWater className="text-white w-full h-5" />, value: 1300 }
                            ].map((item, index) => {
                                return (
                                    <div key={index + 1} className="pt-0 pl-0 p-4">
                                        <div className="bg-lf-orange text-center text-white shadow-md p-2">
                                            <p className="flex justify-center">{item.icon}</p>
                                            <p className="text-xs pt-2">{item.text}</p>
                                            <p className="font-black text-lg pb-2">{item.value}€</p>
                                        </div>
                                    </div>
                                )
                            })}
                        </div>
                    </div>

                    <div className="p-2">
                        <p className="font-black text-xl pb-2 text-lf-blue">Navegar por objetivo</p>
                    </div>
                    <div className="relative flex items-center bg-lf-light-blue rounded-3xl h-36 pl-5 space-x-4">
                        <span className="text-sm text-lf-blue">{`<< Mais`}</span>
                        <div className="flex space-x-2">
                            <CardObjective title="Calendário" route={route("homepage")} />
                            <CardObjective title="Documentos" route={route("homepage")} />
                            <CardObjective title="Carteiras" route={route("homepage")} />
                            <CardObjective title="Efetuar Pagamentos" route={route("homepage")} />
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
