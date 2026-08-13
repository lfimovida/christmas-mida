import { BankIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function BancosMutuantesCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={BankIcon}
            title="Gestão dos Bancos Mutuantes"
            onClick={route("bancos-mutuantes.index")}
            {...props}
        />
    );
}
