export default function CardBigNumbers({ title, value, clickFunction }) {
    return (
        <div className="bg-primary-light rounded-2xl shadow-md p-3 sm:p-4 text-center w-full h-full">
            <h3 className="text-primary text-xs font-semibold mb-2 min-h-[3rem] sm:min-h-[3.125rem] flex items-center justify-center">{title}</h3>
            <p className="text-primary text-xl sm:text-2xl font-bold">{value}</p>
            {clickFunction ? (
                <p onClick={clickFunction} className="text-accentge-500 mt-2 cursor-pointer hover:underline text-xs">
                    Ver mais &gt;&gt;
                </p>
            ) : (
                <a href={`${route("coming-soon")}?feature=${encodeURIComponent(title)}`} className="text-accentge-500 mt-2 cursor-pointer hover:underline text-xs">
                    Ver mais &gt;&gt;
                </a>
            )}
        </div>
    );
};
