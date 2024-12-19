
const CardSingle = ({ title, value, backgroundColor = 'bg-lf-light-blue', textColor = 'text-lf-blue' }) => (
    <div
        className={`${backgroundColor} rounded-2xl p-4 w-[30%] text-center h-32 flex flex-col justify-center`}
    >
        <h4 className={`${textColor} text-sm font-semibold mb-2`}>{title}</h4>
        <p className={`${textColor} text-4xl font-bold`}>{value}</p>
    </div>
);

export default CardSingle;