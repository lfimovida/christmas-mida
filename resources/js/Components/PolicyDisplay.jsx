import EntityDisplay from "./EntityDisplay";

export default function PolicyDisplay({ id, status }) {
    const colorStatus = () => {
        if (status === 1) return "bg-success"; // Aprovadas
        else if (status === 2) return "bg-error"; // Canceladas
        else if (status === 3 || status === 4 || status === 5) return "bg-warning"; // Pendentes
        else if (status === 6) return "bg-error"; // Rejeitadas
        else return "bg-neutral-100";
    };

    return (
        <EntityDisplay id={id} statusColor={colorStatus()} />
    );
}
