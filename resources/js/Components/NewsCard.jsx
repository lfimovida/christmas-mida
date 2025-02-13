import { CiClock1 } from "react-icons/ci";
import { BiSolidHeart } from "react-icons/bi";
import { FaRegEye } from "react-icons/fa";

function NewsCard({ news }) {
    const getCardColorForCategory = () => {
        if (news.category_id == 1) {
            return "bg-lf-blue";
        } else if (news.category_id == 2) {
            return "bg-lf-orange";
        } else {
            return "bg-white";
        }
    };

    const getTextColorForCategory = () => {
        if (news.category_id == 3) {
            return "lf-blue";
        } else {
            return "white";
        }
    };

    const getButtonColorForCategory = () => {
        if (news.category_id == 3) {
            return "lf-blue";
        } else {
            return "white";
        }
    };

    const getButtonTextColorForCategory = () => {
        if (news.category_id == 1) {
            return "lf-blue";
        } else if (news.category_id == 2) {
            return "lf-orange";
        } else {
            return "white";
        }
    };

    const cardColor = getCardColorForCategory();
    const textColor = getTextColorForCategory();
    const buttonColor = getButtonColorForCategory();
    const buttonTextColor = getButtonTextColorForCategory();
    const CardSizeClasses = "w-48 h-48";
    const charLimit = 25;

    return (
        <div
            className={
                `flex flex-col items-center justify-center space-y-2 rounded-3xl p-6 ${cardColor} ` +
                CardSizeClasses
            }
        >
            <div
                className={`inline-flex items-center space-x-1 text-${textColor}`}
            >
                <CiClock1 />
                <span className={`font-medium text-xs opacity-50`}>
                    {`
                    há ${news.time_elapsed}`}
                </span>
            </div>
            <span
                className={`text-center font-black text-${textColor} break-words`}
                style={{
                    overflowWrap: "break-word", // Standard for breaking long words
                    wordBreak: "break-word", // Fallback for older browsers
                    wordWrap: "break-word", // Ensures compatibility
                }}
            >
                {news.title.length > charLimit
                    ? `${news.title.slice(0, charLimit)}...`
                    : news.title}
            </span>

            <div
                className={`flex justify-center items-center text-${textColor} opacity-50 space-x-1`}
            >
                <div className="flex flex-col justify-center items-center">
                    <BiSolidHeart />
                    <span className="text-xs">{news.likes}</span>
                </div>
                <div className="flex flex-col justify-center items-center">
                    <FaRegEye />
                    <span className="text-xs">{news.views}</span>
                </div>
            </div>

            <a
                href={news.url}
                target="_blank"
                rel="noopener noreferrer"
                className={`inline-flex items-center rounded-full text-${buttonTextColor} font-bold bg-${buttonColor} uppercase text-xs font-bold px-4 py-2`}
            >
                Novidades
            </a>
        </div>
    );
}

export default NewsCard;
