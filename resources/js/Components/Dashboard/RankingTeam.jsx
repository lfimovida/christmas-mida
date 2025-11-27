import Avatar, { genConfig } from "react-nice-avatar";
import TopWorker from "./TopWorker";

export default function RankingTeam({ itens = [] }) {

    return (
        <div className="flex flex-col gap-3 sm:gap-4">
            {itens.map((item, index) => {
                return (
                    <div key={index} className="flex items-center gap-2 sm:gap-3 md:gap-4 min-w-0">
                        <div className="flex-shrink-0">
                            <Avatar className="w-10 h-10 sm:w-12 sm:h-12 md:w-14 md:h-14" {...genConfig()} />
                        </div>
                        <div className="flex-1 min-w-0 flex flex-col sm:flex-row sm:items-center gap-1 sm:gap-2 md:gap-3 overflow-hidden">
                            <div className="text-primary text-xs sm:text-sm font-bold truncate min-w-0">{item.name}</div>
                            <div className="text-primary-light hover:text-primary text-xs sm:text-sm font-bold truncate min-w-0 break-all sm:break-normal">{item.email}</div>
                        </div>
                        <div className="flex-shrink-0 text-primary text-xs sm:text-sm font-bold whitespace-nowrap">{item.percent}</div>
                    </div>
                )
            })}
        </div>
    );
}
