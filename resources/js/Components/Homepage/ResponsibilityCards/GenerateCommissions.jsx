import { FaCoins } from "react-icons/fa";
import ResponsibilityCard from "../ResponsibilityCard";

export default function GenerateCommissionsCard({...props}) {
    return (
        <ResponsibilityCard
            Icon={FaCoins}
            onClick={route("commissions.generate")}
            title="Gerar comissões"
            {...props}
        />
    );
}
