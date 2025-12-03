import { CiClock1 } from "react-icons/ci";
import { BiSolidHeart } from "react-icons/bi";
import { FaRegEye } from "react-icons/fa";
import { Link } from "@inertiajs/react";

function NewsCard({ news }) {
    const getCardColorForCategory = () => {
        if (news.category_id == 1) {
            return "bg-primary";
        } else if (news.category_id == 2) {
            return "bg-accent";
        } else {
            return "bg-white";
        }
    };

    const getTextColorForCategory = () => {
        if (news.category_id == 3) {
            return "primary";
        } else {
            return "white";
        }
    };

    const getButtonColorForCategory = () => {
        if (news.category_id == 3) {
            return "primary";
        } else {
            return "white";
        }
    };

    const getButtonTextColorForCategory = () => {
        if (news.category_id == 1) {
            return "primary";
        } else if (news.category_id == 2) {
            return "accent";
        } else {
            return "white";
        }
    };

    const cardColor = getCardColorForCategory();
    const textColor = getTextColorForCategory();
    const buttonColor = getButtonColorForCategory();
    const buttonTextColor = getButtonTextColorForCategory();
    const CardSizeClasses = "w-40 h-40 sm:w-44 sm:h-44 md:w-48 md:h-48";
    const charLimit = 25;

    const cardContent = (
        <div
            className={
                `flex flex-col items-center justify-center space-y-1 sm:space-y-2 rounded-2xl sm:rounded-3xl p-4 sm:p-5 md:p-6 ${cardColor} ` +
                CardSizeClasses
            }
        >
            <div
                className={`inline-flex items-center space-x-1 text-${textColor}`}
            >
                <CiClock1 className="w-3 h-3 sm:w-4 sm:h-4" />
                <span className={`font-medium text-[10px] sm:text-xs opacity-50`}>
                    há {news.time_elapsed}
                </span>
            </div>
            <span
                className={`text-center font-black text-${textColor} break-words text-xs sm:text-sm md:text-base`}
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
                    <BiSolidHeart className="w-3 h-3 sm:w-4 sm:h-4" />
                    <span className="text-[10px] sm:text-xs">{news.likes}</span>
                </div>
                <div className="flex flex-col justify-center items-center">
                    <FaRegEye className="w-3 h-3 sm:w-4 sm:h-4" />
                    <span className="text-[10px] sm:text-xs">{news.views}</span>
                </div>
            </div>

            <span
                className={`inline-flex items-center rounded-full text-${buttonTextColor} font-bold bg-${buttonColor} uppercase text-[10px] sm:text-xs font-bold px-3 py-1.5 sm:px-4 sm:py-2`}
            >
                Novidades
            </span>
        </div>
    );

    // Make card clickable - all news should have slugs now
    if (news.slug) {
        return (
            <Link 
                href={route("news.show", news.slug)} 
                className="block cursor-pointer"
                onClick={(e) => {
                    // Ensure the link works
                    e.stopPropagation();
                }}
            >
                {cardContent}
            </Link>
        );
    }

    // Fallback for news without slugs (shouldn't happen after migration)
    return cardContent;
}

export default NewsCard;
