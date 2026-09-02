import ResponsibilityContainer from "../../ResponsibilityContainer";
// import ClientsCard from "../../ResponsibilityCards/Clients";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import ProcessManagementCard from "../../ResponsibilityCards/ProcessManagement";
import NationalRankingCard from "../../ResponsibilityCards/NationalRanking";
import CreditSimulatorCard from "../../ResponsibilityCards/CreditSimulator";

export default function CreditManagementResponsibilities({ isOpen }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {<DashboardCard specificRoute="dashboard.credit" />}
            <ProcessManagementCard />
            <NationalRankingCard />
            {/* <ClientsCard /> */}
            <CreditSimulatorCard />
        </ResponsibilityContainer>
    );
}
