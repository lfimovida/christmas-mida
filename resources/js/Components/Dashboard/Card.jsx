export default function CardBigNumbers({ title, value, clickFunction }) {
    return (
        <div className="bg-lf-light-blue rounded-2xl shadow-md p-3 sm:p-4 text-center w-full h-full">
            <h3 className="text-neutral-800 text-xs font-semibold mb-2 min-h-[3rem] sm:min-h-[3.125rem] flex items-center justify-center">{title}</h3>
            <p className="text-lf-blue text-xl sm:text-2xl font-bold">{value}</p>
            <p onClick={clickFunction} className="text-orange-500 mt-2 cursor-pointer hover:underline text-xs">
                Ver mais &gt;&gt;
            </p>
        </div>
    );
};