import { SettingsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function SettingsCard({ ...props }) {
    const getSettingsTitle = () => (
        <>
            Administração<br></br>da Página
        </>
    );
    return (
        <ResponsibilityCard
            Icon={SettingsIcon}
            title={getSettingsTitle()}
            {...props}
        />
    );
}
