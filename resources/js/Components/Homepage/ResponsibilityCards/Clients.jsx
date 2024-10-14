import { PersonIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function ClientsCard({ ...props }) {
    return <ResponsibilityCard Icon={PersonIcon} title="Clientes" {...props} />;
}
