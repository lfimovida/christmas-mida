import { CiClock1 } from "react-icons/ci";
import { Link } from "@inertiajs/react";

function NewsCard({ news, index = 0 }) {
    // Check if news is new (published within last 3 days)
    const isNew = news.published_at &&
        (new Date() - new Date(news.published_at)) < 3 * 24 * 60 * 60 * 1000;

    // Alternate between primary and accent (secondary) colors
    const isPrimary = index % 2 === 0;
    
    const getCardColor = () => {
        return isPrimary ? "bg-primary" : "bg-accent";
    };

    const getTextColor = () => {
        return "white";
    };

    const getButtonColor = () => {
        return "white";
    };

    const getButtonTextColor = () => {
        return isPrimary ? "primary" : "accent";
    };

    const cardColor = getCardColor();
    const textColor = getTextColor();
    const buttonColor = getButtonColor();
    const buttonTextColor = getButtonTextColor();
    const CardSizeClasses = "w-40 h-40 sm:w-44 sm:h-44 md:w-48 md:h-48";
    const charLimit = 25;

    const cardContent = (
        <div className="relative">
            {isNew && (
                <span className="absolute -top-2 -right-2 bg-red-500 text-white text-[10px] font-bold px-2 py-0.5 rounded-full shadow-md z-10">
                    NOVO
                </span>
            )}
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

            <span
                className={`inline-flex items-center rounded-full text-${buttonTextColor} font-bold bg-${buttonColor} uppercase text-[10px] sm:text-xs font-bold px-3 py-1.5 sm:px-4 sm:py-2`}
            >
                Novidades
            </span>
            </div>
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
