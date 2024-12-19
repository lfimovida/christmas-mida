export default function CardBigNumbers({ title, value, clickFunction }) {
    return (
        <div className="bg-lf-light-blue rounded-2xl mr-5 shadow-md p-4 w-1/3 text-center">
            <h3 className="text-lf-blue text-xs font-semibold mb-2" style={{ height: 50 }}>{title}</h3>
            <p className="text-lf-blue text-2xl font-bold">{value}</p>
            <p onClick={clickFunction} className="text-orange-500 mt-2 cursor-pointer hover:underline text-xs">
                Ver mais &gt;&gt;
            </p>
        </div>
    );
};