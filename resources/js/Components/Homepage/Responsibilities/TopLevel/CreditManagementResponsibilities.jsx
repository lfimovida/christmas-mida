import ResponsibilityContainer from "../../ResponsibilityContainer";
import ClientsCard from "../../ResponsibilityCards/Clients";
import DashboardCard from "../../ResponsibilityCards/Dashboard";

export default function CreditManagementResponsibilities({ isOpen }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <DashboardCard />
            <ClientsCard />
        </ResponsibilityContainer>
    );
}
