import { HiFolder } from "react-icons/hi2";

export default function PolicyDisplay({ id, status }) {
    const colorStatus = () => {
        if (status === 1) return "bg-lf-green"; // Aprovadas
        else if (status === 2) return "bg-lf-red"; // Canceladas
        else if (status === 3 || status === 4 || status === 5) return "bg-lf-yellow"; // Pendentes
        else if (status === 6) return "bg-lf-red"; // Rejeitadas
        else return "bg-gray-600";
    };

    return (
        <div className="relative flex flex-col items-center">
            <HiFolder color="#00A4DF" size="80" />
            <span
                className={
                    "absolute top-1 right-10 w-4 h-4 rounded-full border-2 border-white " +
                    colorStatus()
                }
            ></span>
            <span className="mt-1 text-xs">{"Nº" + id}</span>
        </div>
    );
}
