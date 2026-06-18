import ResponsibilityContainer from "../../ResponsibilityContainer";
// import ClientsCard from "../../ResponsibilityCards/Clients";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import ProcessManagementCard from "../../ResponsibilityCards/ProcessManagement";

export default function CreditManagementResponsibilities({ isOpen }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {<DashboardCard specificRoute="dashboard.credit" />}
            <ProcessManagementCard />
            {/* <ClientsCard /> */}
        </ResponsibilityContainer>
    );
}
