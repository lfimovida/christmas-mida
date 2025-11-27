import DateRangePicker from "@/Components/Dashboard/DateRangePicker";
import ProductionChart from "@/Components/Dashboard/ProductionChart";
import MonthlyProductionChart from "@/Components/Dashboard/MonthlyProductionChard";
import TopWorkers from "@/Components/Dashboard/TopWorkers";
import NavigatePerObjective from "@/Components/Dashboard/NavigatePerObjective";
import PoliciesStatusCounter from "@/Components/Dashboard/PoliciesStatusCounter";
import RankingTeam from "./RankingTeam";

export default function TeamDashboard({ resultados }) {
    const currentValueAPI = resultados?.api?.current ?? 0;
    const maxValueAPI = resultados?.api?.max ?? 32000;
    const percentageAPI = maxValueAPI > 0 ? (currentValueAPI / maxValueAPI) * 100 : 0;

    const currentValueFunding = resultados?.funding?.current ?? 0;
    const maxValueFunding = resultados?.funding?.max ?? 375000;
    const percentageFunding = maxValueFunding > 0 ? (currentValueFunding / maxValueFunding) * 100 : 0;

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <div className="w-full h-full flex flex-col items-center">
                <span className="text-center text-xs">
                    Quanto falta para o desbloqueio da tua carteira?
                </span>
                <div className="mt-5 relative w-full h-8 sm:h-10 rounded-full bg-lf-light-blue">
                    <div
                        className="absolute top-0 left-0 h-full"
                        style={{ width: `${percentageAPI}%` }}
                    >
                        <div className="w-full h-full bg-lf-blue opacity-50 rounded-full" />
                        <div className="text-center absolute inset-0 flex justify-center items-center px-2 sm:px-4 text-white text-sm sm:text-lg md:text-xl font-bold">
                            <span className="truncate">
                                {currentValueAPI.toLocaleString("de-DE")} API
                            </span>
                        </div>
                    </div>

                    {/* Text inside the progress bar */}
                    <div className="text-center absolute inset-0 flex justify-end items-center px-2 sm:px-4 text-white font-bold text-sm sm:text-lg md:text-xl">
                        <span className="text-lf-blue truncate">
                            {maxValueAPI.toLocaleString("de-DE")} API
                        </span>
                    </div>
                </div>
            </div>

            <div className="mt-6 sm:mt-8 md:mt-10 w-full h-full flex flex-col items-center">
                <span className="text-center text-xs">Financiamentos</span>
                <div className="mt-5 relative w-full h-8 sm:h-10 rounded-full bg-lf-light-blue">
                    <div
                        className="absolute top-0 left-0 h-full"
                        style={{ width: `${percentageFunding}%` }}
                    >
                        <div className="w-full h-full bg-lf-blue opacity-50 rounded-full" />
                        <div className="text-center absolute inset-0 flex justify-center items-center px-2 sm:px-4 text-white text-sm sm:text-lg md:text-xl font-bold">
                            <span className="truncate">
                                {currentValueFunding.toLocaleString("de-DE")} API
                            </span>
                        </div>
                    </div>

                    {/* Text inside the progress bar */}
                    <div className="text-center absolute inset-0 flex justify-end items-center px-2 sm:px-4 text-white font-bold text-sm sm:text-lg md:text-xl">
                        <span className="text-lf-blue truncate">
                            {maxValueFunding.toLocaleString("de-DE")} API
                        </span>
                    </div>
                </div>
            </div>

            <div className="mt-6 sm:mt-8 md:mt-10 flex flex-col lg:flex-row gap-6 sm:gap-8 lg:gap-x-20">
                <div className="flex flex-col w-full lg:w-3/5 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                        <span className="text-lf-blue font-black text-lg sm:text-xl">
                            Apólices
                        </span>
                        <DateRangePicker />
                    </div>
                    <div className="mt-5">
                        <PoliciesStatusCounter resultados={resultados} />
                    </div>

                    <div className="mt-6 sm:mt-8 md:mt-10">
                        <ProductionChart inputData={resultados?.production?.yearly || []} />
                    </div>

                    <div className="mt-6 sm:mt-8 md:mt-10">
                        <MonthlyProductionChart inputData={resultados?.production?.monthly || []} />
                    </div>
                </div>

                <div className="flex flex-col gap-y-6 sm:gap-y-8 md:gap-y-10 w-full lg:w-2/5 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                        <span className="text-lf-blue font-black text-lg sm:text-xl">
                            Ranking das equipes
                        </span>
                        <DateRangePicker />
                    </div>
                    <RankingTeam itens={resultados?.team?.ranking || []} />
                    <NavigatePerObjective />
                </div>
            </div>
        </div>
    );
}
