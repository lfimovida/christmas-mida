import Avatar, { genConfig } from "react-nice-avatar";
import TopWorker from "./TopWorker";

export default function TopWorkers({ type }) {
    return (
        <div>
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                <span className="text-primary font-black text-lg sm:text-xl">
                    Top 3 {type}
                </span>
                <span className="text-xs">{`Ver mais rankings >>`}</span>
            </div>
            <div className="mt-5 flex flex-wrap justify-start gap-2 sm:gap-3 md:gap-4">
                <TopWorker
                    Avatar={
                        <img
                            className="w-14 h-14 sm:w-16 sm:h-16 md:w-20 md:h-20 lg:w-24 lg:h-24 rounded-full object-cover"
                            src="img/default-avatar.png"
                        />
                    }
                />
                <TopWorker
                    Avatar={
                        <img
                            className="w-14 h-14 sm:w-16 sm:h-16 md:w-20 md:h-20 lg:w-24 lg:h-24 rounded-full object-cover"
                            src="img/default-avatar.png"
                        />
                    }
                />
                <TopWorker
                    Avatar={
                        <img
                            className="w-14 h-14 sm:w-16 sm:h-16 md:w-20 md:h-20 lg:w-24 lg:h-24 rounded-full object-cover"
                            src="img/default-avatar.png"
                        />
                    }
                />
            </div>
        </div>
    );
}
