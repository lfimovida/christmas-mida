import ResponsibilityContainer from "../../ResponsibilityContainer";
// import ClientsCard from "../../ResponsibilityCards/Clients";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import ProcessManagementCard from "../../ResponsibilityCards/ProcessManagement";
import { isGodMode } from "@/Utils/featureFlags";

export default function CreditManagementResponsibilities({ isOpen }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {isGodMode() && <DashboardCard />}
            <ProcessManagementCard />
            {/* <ClientsCard /> */}
        </ResponsibilityContainer>
    );
}
