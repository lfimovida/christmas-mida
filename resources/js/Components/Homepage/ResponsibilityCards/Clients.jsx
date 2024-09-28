import { PeopleIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function ClientsCard({ ...props }) {
    return <ResponsibilityCard Icon={PeopleIcon} title="Clientes" {...props} />;
}
