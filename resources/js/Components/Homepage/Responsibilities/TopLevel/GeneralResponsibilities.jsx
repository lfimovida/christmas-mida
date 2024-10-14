import ResponsibilityContainer from "../../ResponsibilityContainer";
import DocumentsCard from "../../ResponsibilityCards/Documents";
import SettingsCard from "../../ResponsibilityCards/Settings";
import CalendarCard from "../../ResponsibilityCards/Calendar";

export default function GeneralResponsibilities({ isOpen }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <DocumentsCard />
            <SettingsCard />
            <CalendarCard />
        </ResponsibilityContainer>
    );
}
