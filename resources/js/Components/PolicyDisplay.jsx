import EntityDisplay from "./EntityDisplay";

export default function PolicyDisplay({ id, status }) {
    const colorStatus = () => {
        if (status === 1) return "bg-lf-green"; // Aprovadas
        else if (status === 2) return "bg-lf-red"; // Canceladas
        else if (status === 3 || status === 4 || status === 5) return "bg-lf-yellow"; // Pendentes
        else if (status === 6) return "bg-lf-red"; // Rejeitadas
        else return "bg-gray-600";
    };

    return (
        <EntityDisplay id={id} statusColor={colorStatus()} />
    );
}
