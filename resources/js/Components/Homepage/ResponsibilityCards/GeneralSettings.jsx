import ResponsibilityCard from "../ResponsibilityCard";
import { FaCog } from "react-icons/fa";

export default function GeneralSettingsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={FaCog}
            title="Configurações Gerais"
            onClick={route("admin.general-settings.index")}
            {...props}
        />
    );
}

