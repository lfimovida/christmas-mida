import ResponsibilityContainer from "../../ResponsibilityContainer";
import DocumentsCard from "../../ResponsibilityCards/Documents";
import SettingsCard from "../../ResponsibilityCards/Settings";
import CalendarCard from "../../ResponsibilityCards/Calendar";
import DocumentsManagementCard from "../../ResponsibilityCards/DocumentsManagement";
import VouchersManagementCard from "../../ResponsibilityCards/VouchersManagement";
import { hasDocumentsManagementAccess } from "@/Utils/permissions";

export default function GeneralResponsibilities({ isOpen, user }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <DocumentsCard />
            {<SettingsCard />}
            {<CalendarCard />}
            {hasDocumentsManagementAccess(user) && <DocumentsManagementCard />}
            {hasDocumentsManagementAccess(user) && <VouchersManagementCard />}
        </ResponsibilityContainer>
    );
}
