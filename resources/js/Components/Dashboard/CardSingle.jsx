
const CardSingle = ({ title, value, backgroundColor = 'bg-primary-light', textColor = 'text-primary' }) => (
    <div
        className={`${backgroundColor} rounded-2xl p-3 sm:p-4 text-center min-h-[7rem] sm:min-h-[8rem] flex flex-col justify-center w-full overflow-hidden`}
    >
        <h4 className={`${textColor} text-xs sm:text-sm font-semibold mb-2 break-words px-1`}>{title}</h4>
        <p className={`${textColor} text-lg sm:text-xl md:text-2xl lg:text-3xl font-bold break-words px-1 leading-tight`} style={{ wordBreak: 'break-word', overflowWrap: 'anywhere' }}>
            {value}
        </p>
    </div>
);

export default CardSingle;