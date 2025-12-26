import { CreditCardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function ProcessManagementCard({ ...props }) {
    return <ResponsibilityCard Icon={CreditCardIcon} title="Processos de Crédito" onClick={route("processes")} {...props} />;
}
