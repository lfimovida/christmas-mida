import Avatar, { genConfig } from "react-nice-avatar";
import TopWorker from "./TopWorker";

export default function TopWorkers({ type, resultados }) {
    // Get top workers data based on type
    const topWorkersData = resultados?.topWorkers?.[type.toLowerCase()] || [];
    
    return (
        <div>
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                <span className="text-lf-blue font-black text-lg sm:text-xl">
                    Top 3 {type}
                </span>
                <a href={`${route("coming-soon")}?feature=${encodeURIComponent(`Rankings ${type}`)}`} className="text-xs cursor-pointer hover:text-lf-orange">{`Ver mais rankings >>`}</a>
            </div>
            <div className="mt-5 flex flex-wrap justify-start gap-2 sm:gap-3 md:gap-4">
                {topWorkersData.length > 0 ? (
                    topWorkersData.slice(0, 3).map((worker, index) => (
                        <TopWorker
                            key={index}
                            name={worker.name || "Nome Apelido"}
                            value={worker.value || 0}
                            Avatar={
                                <img
                                    className="w-14 h-14 sm:w-16 sm:h-16 md:w-20 md:h-20 lg:w-24 lg:h-24 rounded-full object-cover"
                                    src={worker.avatar || "img/default-avatar.png"}
                                    alt={worker.name || "Worker"}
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
                                <img
                                    className="w-14 h-14 sm:w-16 sm:h-16 md:w-20 md:h-20 lg:w-24 lg:h-24 rounded-full object-cover"
                                    src="img/default-avatar.png"
                                    alt="Placeholder"
                                />
                            }
                        />
                    ))
                )}
            </div>
        </div>
    );
}
