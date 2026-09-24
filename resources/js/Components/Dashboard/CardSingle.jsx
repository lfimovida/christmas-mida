import InfoTip from "@/Components/InfoTip";

/**
 * @param {string} hint - What the number includes and over which period, shown
 *                        in a ⓘ next to the title (LF-1390: every dashboard
 *                        card explains itself). data-dashboard-card marks the
 *                        card for the tooltip-coverage test.
 */
const CardSingle = ({ title, value, backgroundColor = 'bg-primary-light', textColor = 'text-primary', hint }) => (
    <div
        data-dashboard-card={title}
        className={`${backgroundColor} rounded-2xl p-3 sm:p-4 text-center min-h-[7rem] sm:min-h-[8rem] flex flex-col justify-center w-full overflow-hidden`}
    >
        <h4 className={`${textColor} text-xs sm:text-sm font-semibold mb-2 break-words px-1`}>
            {title}
            {hint && (
                <InfoTip
                    label={`O que conta em "${title}"`}
                    className="ml-1 align-middle text-gray-400 hover:text-accent transition-colors"
                    contentClassName="text-left font-normal"
                >
                    {hint}
                </InfoTip>
            )}
        </h4>
        <p className={`${textColor} text-lg sm:text-xl md:text-2xl lg:text-3xl font-bold break-words px-1 leading-tight`} style={{ wordBreak: 'break-word', overflowWrap: 'anywhere' }}>
            {value}
        </p>
    </div>
);

export default CardSingle;
