import { PersonIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function ProcessManagementCard({ ...props }) {
    return <ResponsibilityCard Icon={PersonIcon} title="Processos de Crédito" onClick={route("processes")} {...props} />;
}
