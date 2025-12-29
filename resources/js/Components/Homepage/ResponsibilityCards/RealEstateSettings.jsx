import { SettingsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function RealEstateSettingsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={SettingsIcon}
            title="Configurações Imobiliário"
            onClick={route("admin.real-estate.settings")}
            {...props}
        />
    );
}





