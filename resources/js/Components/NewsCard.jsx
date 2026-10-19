import { CiClock1 } from "react-icons/ci";
import { Link } from "@inertiajs/react";

function NewsCard({ news, index = 0 }) {
    // Check if news is new (published within last 3 days)
    // Using UTC dates for consistent calculation across timezones
    const isNew = news.published_at && (() => {
        const now = new Date();
        const publishedAt = new Date(news.published_at);
        // Use UTC timestamps for consistent 3-day comparison
        const nowUtc = Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate());
        const publishedUtc = Date.UTC(publishedAt.getUTCFullYear(), publishedAt.getUTCMonth(), publishedAt.getUTCDate());
        const threeDaysMs = 3 * 24 * 60 * 60 * 1000;
        return (nowUtc - publishedUtc) < threeDaysMs;
    })();

    // Alternate between primary and accent (secondary) colors
    const isPrimary = index % 2 === 0;
    
    const getCardColor = () => {
        return isPrimary ? "bg-primary" : "bg-accent";
    };

    // LF-100369 A1 — no cartão dourado o texto é escuro (branco sobre o
    // dourado dava 1,8:1). Classes escritas por inteiro para o Tailwind as ver.
    const getTextColor = () => {
        return isPrimary ? "text-white" : "text-accent-foreground";
    };

    const getButtonColor = () => {
        return "white";
    };

    // O rótulo dourado sobre o botão branco dava 1,8:1: fica escuro nos dois.
    const getButtonTextColor = () => {
        return "text-primary";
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
                <span
                    className="absolute -top-2 -right-2 bg-red-500 text-white text-xs font-bold px-2 py-0.5 rounded-full shadow-lg z-10"
                    aria-label="Novo"
                    role="status"
                >
                    NOVO
                </span>
            )}
            <div
                className={
                    `flex flex-col items-center justify-center space-y-1 sm:space-y-2 rounded-2xl sm:rounded-2xl p-4 sm:p-5 md:p-6 ${cardColor} ` +
                    CardSizeClasses
                }
            >
            <div
                className={`inline-flex items-center space-x-1 ${textColor}`}
            >
                <CiClock1 className="w-3 h-3 sm:w-4 sm:h-4" />
                <span className={`font-medium text-xs opacity-80`}>
                    {news.time_elapsed === "agora" ? "agora" : `há ${news.time_elapsed}`}
                </span>
            </div>
            <span
                className={`text-center font-black ${textColor} break-words text-xs sm:text-sm md:text-base`}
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
                className={`inline-flex items-center rounded-full ${buttonTextColor} font-bold bg-${buttonColor} uppercase text-xs font-bold px-3 py-1.5 sm:px-4 sm:py-2`}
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
