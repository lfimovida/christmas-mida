import InfoTip from "@/Components/InfoTip";

/**
 * @param {string} hint - What the number includes and over which period, shown
 *                        in a ⓘ next to the title (LF-1390: every dashboard
 *                        card explains itself). data-dashboard-card marks the
 *                        card for the tooltip-coverage test.
 */
const CardSingle = ({ title, value, backgroundColor = 'bg-primary-light', textColor = 'text-primary', hint, onClick }) => (
    <div
        data-dashboard-card={title}
        onClick={onClick}
        role={onClick ? 'button' : undefined}
        tabIndex={onClick ? 0 : undefined}
        onKeyDown={onClick ? (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onClick(e); } } : undefined}
        className={`${backgroundColor} rounded-2xl p-3 sm:p-4 text-center min-h-[7rem] sm:min-h-[8rem] flex flex-col justify-center w-full overflow-hidden ${onClick ? 'cursor-pointer transition hover:shadow-lg hover:-translate-y-0.5 focus:outline-none focus:ring-2 focus:ring-accent/50' : ''}`}
    >
        <h4 className={`${textColor} text-xs sm:text-sm font-semibold mb-2 break-words px-1`}>
            {title}
            {hint && (
                <InfoTip
                    label={`O que conta em "${title}"`}
                    className="ml-1 align-middle text-neutral-600 hover:text-accent-ink transition-colors"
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
