import ResponsibilityContainer from "./ResponsibilityContainer";
import ResponsibilitiesCard from "./ResponsibilitiesCard";
import { DocumentsIcon, SettingsIcon, CalendarIcon } from "@/Components/Icons";

export default function GeneralResponsibilities({ isOpen }) {
    const getSettingsTitle = () => (
        <>
            Administração<br></br>da Página
        </>
    );
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <ResponsibilitiesCard
                Icon={DocumentsIcon}
                title="Documentos"
            ></ResponsibilitiesCard>
            <ResponsibilitiesCard
                Icon={SettingsIcon}
                title={getSettingsTitle()}
            ></ResponsibilitiesCard>
            <ResponsibilitiesCard
                Icon={CalendarIcon}
                title="Calendário"
            ></ResponsibilitiesCard>
        </ResponsibilityContainer>
    );
}
