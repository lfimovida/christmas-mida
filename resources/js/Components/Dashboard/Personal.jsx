import DateRangePicker from "@/Components/Dashboard/DateRangePicker";
import ProductionChart from "@/Components/Dashboard/ProductionChart";
import MonthlyProductionChart from "@/Components/Dashboard/MonthlyProductionChard";
import TopWorkers from "@/Components/Dashboard/TopWorkers";
import NavigatePerObjective from "@/Components/Dashboard/NavigatePerObjective";
import PoliciesStatusCounter from "@/Components/Dashboard/PoliciesStatusCounter";
import PolicyStatusCounter from "./PolicyStatusCounter";
import { IoIosCheckmarkCircle } from "react-icons/io";
import { MdCancel } from "react-icons/md";
import { TbClockHour9Filled } from "react-icons/tb";
import CardObjective from "./CardObjective";

export default function PersonalDashboard() {
    const currentValueAPI = 16671;
    const maxValueAPI = 34000;
    const percentageAPI = (currentValueAPI / maxValueAPI) * 100;

    const currentValueFunding = 160671;
    const maxValueFunding = 375000;
    const percentageFunding = (currentValueFunding / maxValueFunding) * 100;

    return (
        <div className="py-12 px-12 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <div className="w-full h-full flex flex-col items-center">
                <span className="text-center text-xs">
                    Quanto falta para o desbloqueio da tua carteira?
                </span>
                <div className="mt-5 relative w-full h-10 rounded-full bg-lf-light-blue">
                    <div
                        className="absolute top-0 left-0 h-full"
                        style={{ width: `${percentageAPI}%` }}
                    >
                        <div className="w-full h-full bg-lf-blue opacity-50 rounded-full" />
                        <div className="text-center absolute inset-0 flex justify-center items-center px-4 text-white text-xl font-bold">
                            <span>
                                {currentValueAPI.toLocaleString("de-DE")} API
                            </span>
                        </div>
                    </div>

                    {/* Text inside the progress bar */}
                    <div className="text-center absolute inset-0 flex justify-end items-center px-4 text-white font-bold text-xl">
                        <span className="text-lf-blue">
                            {maxValueAPI.toLocaleString("de-DE")} API
                        </span>
                    </div>
                </div>
            </div>

            <div className="mt-10 w-full h-full flex flex-col items-center">
                <span className="text-center text-xs">Financiamentos</span>
                <div className="mt-5 relative w-full h-10 rounded-full bg-lf-light-blue">
                    <div
                        className="absolute top-0 left-0 h-full"
                        style={{ width: `${percentageFunding}%` }}
                    >
                        <div className="w-full h-full bg-lf-blue opacity-50 rounded-full" />
                        <div className="text-center absolute inset-0 flex justify-center items-center px-4 text-white text-xl font-bold">
                            <span>
                                {currentValueFunding.toLocaleString("de-DE")} API
                            </span>
                        </div>
                    </div>

                    {/* Text inside the progress bar */}
                    <div className="text-center absolute inset-0 flex justify-end items-center px-4 text-white font-bold text-xl">
                        <span className="text-lf-blue">
                            {maxValueFunding.toLocaleString("de-DE")} API
                        </span>
                    </div>
                </div>
            </div>
            <div className="mt-10 flex">
                <div className="flex pr-4 flex-col w-3/5 text-center">
                    <div>
                        <span className="p-2 pl-6 pr-6 rounded-tl-2xl rounded-tr-2xl bg-lf-light-blue text-lf-blue font-bold">SEGUROS</span>
                    </div>
                    <div className="flex justify-between items-center pt-6">
                        <span className="text-lf-blue font-black text-xl">
                            Apólices
                        </span>
                        <DateRangePicker />
                    </div>
                    <div className="mt-5 grid grid-cols-2 gap-x-5">
                        <PolicyStatusCounter
                            status="Aprovadas"
                            numberOfPolicies={8}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Canceladas"
                            numberOfPolicies={0}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                    </div>
                    <div className="flex justify-between items-center pt-6">
                        <span className="text-lf-blue font-black text-xl">
                            Propostas
                        </span>
                        <DateRangePicker />
                    </div>
                    <div className="mt-5 grid grid-cols-2 gap-x-5 mb-8">
                        <PolicyStatusCounter
                            status="Negadas"
                            numberOfPolicies={0}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            numberOfPolicies={12}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    <TopWorkers type="Seguros" />

                    <div className="mt-10">
                        <ProductionChart />
                    </div>

                    <div className="mt-10">
                        <MonthlyProductionChart />
                    </div>
                </div>
                <div className="flex pl-4 flex-col w-3/5 text-center">
                    <div>
                        <span className="p-2 pl-6 pr-6 rounded-tl-2xl rounded-tr-2xl bg-lf-light-blue text-lf-blue font-bold">FINANCIAMENTOS</span>
                    </div>
                    <div className="flex justify-between items-center pt-6">
                        <span className="text-lf-blue font-black text-xl">
                            RGPDs
                        </span>
                        <DateRangePicker />
                    </div>
                    <div className="mt-5 grid grid-cols-3 gap-x-5">
                        <PolicyStatusCounter
                            status="Preenchidos"
                            numberOfPolicies={8}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Obsoletos"
                            numberOfPolicies={0}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            numberOfPolicies={12}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    <div className="flex justify-between items-center pt-6">
                        <span className="text-lf-blue font-black text-xl">
                            Escrituras
                        </span>
                        <DateRangePicker />
                    </div>
                    <div className="mt-5 grid grid-cols-3 gap-x-5 mb-8">
                        <PolicyStatusCounter
                            status="Preenchidos"
                            numberOfPolicies={8}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Obsoletos"
                            numberOfPolicies={0}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            numberOfPolicies={12}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    <TopWorkers type="Financiamentos" />

                    <div className="mt-10">
                        <ProductionChart />
                    </div>

                    <div className="mt-10">
                        <MonthlyProductionChart />
                    </div>
                </div>
            </div>
            <div className="w-full pt-12 h-full flex flex-col items-center">
                <span className="text-lf-blue pb-4 font-black text-xl">
                    Navegar por objectivo
                </span>
                <div className="relative flex items-center bg-lf-light-blue rounded-3xl w-full h-36 pl-5 space-x-4">
                    {/* Mais Button */}
                    <span className="text-sm text-lf-blue">{`<< Mais`}</span>

                    {/* Cards Container */}
                    <div className="flex space-x-2">
                        <CardObjective
                            title="Apoio ao Cliente"
                            textColor={'text-lf-orange'}
                            route={route("homepage")}
                        />
                        <CardObjective
                            title="Propostas"
                            textColor={'text-lf-orange'}
                            route={route("homepage")}
                        />
                        <CardObjective
                            title="Simular"
                            textColor={'text-lf-orange'}
                            route={route("homepage")}
                        />
                        <CardObjective
                            title="Criar User"
                            textColor={'text-lf-orange'}
                            route={route("homepage")}
                        />
                        <CardObjective
                            title="Cancelados"
                            textColor={'text-lf-orange'}
                            route={route("homepage")}
                        />
                        <CardObjective
                            title="Pagamento em Atraso"
                            textColor={'text-lf-orange'}
                            route={route("homepage")}
                        />
                    </div>

                    {/* Submeter Card - Absolute Positioning */}
                    <div className="absolute right-0 transform translate-x-[70px]">
                        <CardObjective backgroundColor="bg-lf-blue" title="Submeter" route={route("homepage")} />
                    </div>
                </div>
            </div>
        </div>
    );
}
