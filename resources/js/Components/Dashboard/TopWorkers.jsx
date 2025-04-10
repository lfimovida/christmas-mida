import Avatar, { genConfig } from "react-nice-avatar";
import TopWorker from "./TopWorker";

export default function TopWorkers({ type }) {
    return (
        <div>
            <div className="flex justify-between items-center">
                <span className="text-lf-blue font-black text-xl">
                    Top 3 {type}
                </span>
                <span className="text-xs">{`Ver mais rankings >>`}</span>
            </div>
            <div className="mt-5 flex justify-between">
                <TopWorker
                    Avatar={
                        <img
                            className="w-24 h-24 rounded-full object-cover"
                            src="img/default-avatar.png"
                        />
                    }
                />
                <TopWorker
                    Avatar={
                        <img
                            className="w-24 h-24 rounded-full object-cover"
                            src="img/default-avatar.png"
                        />
                    }
                />
                <TopWorker
                    Avatar={
                        <img
                            className="w-24 h-24 rounded-full object-cover"
                            src="img/default-avatar.png"
                        />
                    }
                />
            </div>
        </div>
    );
}
