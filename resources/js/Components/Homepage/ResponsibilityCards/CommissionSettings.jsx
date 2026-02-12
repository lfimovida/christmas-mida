import { FaCog } from "react-icons/fa";
import ResponsibilityCard from "../ResponsibilityCard";

export default function CommissionSettingsCard({...props}) {
    return (
        <ResponsibilityCard
            Icon={FaCog}
            onClick={route("admin.commission-settings.index")}
            title="Configurações de Comissões"
            {...props}
        />
    );
}
