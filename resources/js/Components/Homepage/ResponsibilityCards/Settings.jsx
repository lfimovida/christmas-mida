import { SettingsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
//import { route } from "ziggy-js";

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
            onClick={route("coming-soon")}
            {...props}
        />
    );
}
