import TopWorker from "./TopWorker";
import UserAvatar from "../UserAvatar";

export default function TopWorkers({ type, resultados }) {
    // Get top workers data based on type
    const topWorkersData = resultados?.topWorkers?.[type.toLowerCase()] || [];
    
    return (
        <div>
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                <span className="text-primary font-black text-lg sm:text-xl">
                    Top 3 {type}
                    <span className="block text-[11px] font-medium text-gray-400">mês anterior</span>
                </span>
                <a href={route("ranking.index")} className="text-xs cursor-pointer hover:text-accent">{`Ver mais rankings >>`}</a>
            </div>
            <div className="mt-5 flex flex-wrap justify-start gap-2 sm:gap-3 md:gap-4">
                {topWorkersData.length > 0 ? (
                    topWorkersData.slice(0, 3).map((worker, index) => (
                        <TopWorker
                            key={index}
                            name={worker.name || "Nome Apelido"}
                            value={worker.value || 0}
                            Avatar={
                                <UserAvatar
                                    photo={worker.avatar}
                                    name={worker.name}
                                    size="w-14 h-14 sm:w-16 sm:h-16 md:w-20 md:h-20 lg:w-24 lg:h-24"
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
                                />
                            }
                        />
                    ))
                )}
            </div>
        </div>
    );
}
