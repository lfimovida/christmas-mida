import DateRangePicker from "@/Components/Dashboard/DateRangePicker";
import ProductionChart from "@/Components/Dashboard/ProductionChart";
import MonthlyProductionChart from "@/Components/Dashboard/MonthlyProductionChard";
import TopWorkers from "@/Components/Dashboard/TopWorkers";
import NavigatePerObjective from "@/Components/Dashboard/NavigatePerObjective";
import PoliciesStatusCounter from "@/Components/Dashboard/PoliciesStatusCounter";

export default function PersonalDashboard() {
    const currentValueAPI = 20000;
    const maxValueAPI = 20000;
    const percentageAPI = (currentValueAPI / maxValueAPI) * 100;

    const currentValueFunding = 160671;
    const maxValueFunding = 375000;
    const percentageFunding = (currentValueFunding / maxValueFunding) * 100;

    return (
        <div className="py-12 px-20 bg-white rounded-3xl rounded-tr-none flex flex-col">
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

            <div className="mt-10 flex gap-x-20">
                <div className="flex flex-col w-3/5">
                    <div className="flex justify-between items-center">
                        <span className="text-lf-blue font-black text-xl">
                            Apólices
                        </span>
                        <DateRangePicker />
                    </div>
                    <div className="mt-5">
                        <PoliciesStatusCounter />
                    </div>

                    <div className="mt-10">
                        <ProductionChart />
                    </div>

                    <div className="mt-10">
                        <MonthlyProductionChart />
                    </div>
                </div>

                <div className="flex flex-col gap-y-10 w-2/5">
                    <TopWorkers type="Seguros" />
                    <TopWorkers type="Financiamentos" />
                    <NavigatePerObjective />
                </div>
            </div>
        </div>
    );
}
