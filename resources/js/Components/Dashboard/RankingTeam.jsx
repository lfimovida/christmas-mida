import Avatar, { genConfig } from "react-nice-avatar";
import TopWorker from "./TopWorker";

export default function RankingTeam({ itens = [] }) {

    return (
        <div>
            {itens.map((item, index) => {
                return (
                    <div key={index} className="grid grid-cols-4 mt-4">
                        <div><Avatar className="w-14 h-14" {...genConfig()} /></div>
                        <div className="text-lf-blue pt-4 text-xs font-bold text-left">{item.name}</div>
                        <div className="text-lf-light-blue hover:text-lf-blue pt-4 text-xs font-bold text-center">{item.email}</div>
                        <div className="text-lf-blue pt-4 text-xs font-bold text-end">{item.percent}</div>
                    </div>
                )
            })}
        </div>
    );
}
