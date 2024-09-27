import { CiClock1 } from "react-icons/ci";
import { BiSolidMessageRounded } from "react-icons/bi";
import { BiSolidHeart } from "react-icons/bi";
import { FaRegEye } from "react-icons/fa";

function NewsCard({
    backgroundColor = "lf-blue",
    selected = false,
    news = null,
}) {
    const cardColor = selected ? "bg-white" : `bg-${backgroundColor}`;
    const textColor = selected ? "lf-blue" : "white";
    const buttonColor = selected ? "lf-blue" : "white";
    const buttonTextColor = selected ? "white" : backgroundColor;
    const CardSizeClasses = selected ? "w-44 h-52" : "w-48 h-48";

    return (
        <div
            className={
                `flex flex-col items-center space-y-2 rounded-3xl p-6 ${cardColor} ` +
                CardSizeClasses
            }
        >
            <div
                className={`inline-flex items-center space-x-1 text-${textColor}`}
            >
                <CiClock1 />
                <span className={`font-medium text-xs opacity-50`}>
                    há 3 minutos atrás
                </span>
            </div>
            <span
                className={`text-center font-black text-wrap text-${textColor}`}
            >
                Nova formação desbloqueada
            </span>

            <div
                className={`flex justify-center items-center text-${textColor} opacity-50 space-x-1`}
            >
                <div className="flex flex-col">
                    <BiSolidMessageRounded />
                    <span className="text-xs">2</span>
                </div>
                <div className="flex flex-col">
                    <BiSolidHeart />
                    <span className="text-xs">21</span>
                </div>
                <div className="flex flex-col">
                    <FaRegEye />
                    <span className="text-xs">40</span>
                </div>
            </div>

            <button
                className={`inline-flex items-center rounded-full text-${buttonTextColor} font-bold bg-${buttonColor} uppercase text-xs font-bold px-4 py-2`}
            >
                Novidades
            </button>
        </div>
    );
}

export default NewsCard;
