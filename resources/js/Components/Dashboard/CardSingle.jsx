
const CardSingle = ({ title, value, backgroundColor = 'bg-lf-light-blue', textColor = 'text-lf-blue' }) => (
    <div
        className={`${backgroundColor} rounded-2xl p-3 sm:p-4 text-center min-h-[7rem] sm:min-h-[8rem] flex flex-col justify-center w-full`}
    >
        <h4 className={`${textColor} text-xs sm:text-sm font-semibold mb-2`}>{title}</h4>
        <p className={`${textColor} text-2xl sm:text-3xl md:text-4xl font-bold`}>{value}</p>
    </div>
);

export default CardSingle;