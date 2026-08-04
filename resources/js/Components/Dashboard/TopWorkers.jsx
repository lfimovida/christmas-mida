import TopWorker from "./TopWorker";
import UserAvatar from "../UserAvatar";

export default function TopWorkers({ type, resultados }) {
    // Get top workers data based on type
    const topWorkersData = resultados?.topWorkers?.[type.toLowerCase()] || [];
    // Insurance production is measured in API, funding production in euros.
    const isFunding = type === "Financiamentos";
    const unit = isFunding ? "€" : "API";

    // These blocks show the PREVIOUS month, so "Ver mais rankings" has to open
    // the ranking on that same month and sector — otherwise the user lands on
    // the current month (often still empty) and on the wrong sector tab.
    const now = new Date();
    const previousMonth = now.getMonth() === 0 ? 12 : now.getMonth();
    const previousMonthYear = now.getMonth() === 0 ? now.getFullYear() - 1 : now.getFullYear();

    // Which peer group the viewer is being compared against — depends on their
    // role, since this tab is shared by consultants, DE, DDJ and top roles.
    const scopeLabel = resultados?.topWorkers?.scope_label;
    const rankingTab = resultados?.topWorkers?.ranking_tab;

    const rankingUrl = route("ranking.index", {
        sector: isFunding ? "fundings" : "insurances",
        month: previousMonth,
        year: previousMonthYear,
        ...(rankingTab ? { tab: rankingTab } : {}),
    });

    return (
        <div>
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                <span className="text-primary font-black text-lg sm:text-xl">
                    Top 3 {type}
                    <span className="block text-[11px] font-medium text-gray-400">
                        {scopeLabel ? `${scopeLabel} · mês anterior` : "mês anterior"}
                    </span>
                </span>
                <a href={rankingUrl} className="text-xs cursor-pointer hover:text-accent">{`Ver mais rankings >>`}</a>
            </div>
            <div className="mt-5 flex flex-wrap justify-start gap-2 sm:gap-3 md:gap-4">
                {topWorkersData.length > 0 ? (
                    topWorkersData.slice(0, 3).map((worker, index) => (
                        <TopWorker
                            key={index}
                            name={worker.name || "Nome Apelido"}
                            value={worker.value || 0}
                            unit={unit}
                            Avatar={
                                <UserAvatar
                                    photo={worker.avatar}
                                    name={worker.name}
                                    size="w-14 h-14 sm:w-16 sm:h-16 md:w-20 md:h-20 lg:w-24 lg:h-24"
                                    textClass="text-lg sm:text-xl md:text-2xl"
                                />
                            }
                        />
                    ))
                ) : (
                    // Show placeholder if no data available
                    Array.from({ length: 3 }).map((_, index) => (
                        <TopWorker
                            key={index}
                            Avatar={
                                <UserAvatar
                                    photo={null}
                                    name=""
                                    size="w-14 h-14 sm:w-16 sm:h-16 md:w-20 md:h-20 lg:w-24 lg:h-24"
                                    textClass="text-lg sm:text-xl md:text-2xl"
                                />
                            }
                        />
                    ))
                )}
            </div>
        </div>
    );
}
