import ResponsibilityContainer from "../../ResponsibilityContainer";
// import ClientsCard from "../../ResponsibilityCards/Clients";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import ProcessManagementCard from "../../ResponsibilityCards/ProcessManagement";
import NationalRankingCard from "../../ResponsibilityCards/NationalRanking";
import CreditSimulatorCard from "../../ResponsibilityCards/CreditSimulator";
import BancosMutuantesCard from "../../ResponsibilityCards/BancosMutuantes";
import EmitFundingCard from "../../ResponsibilityCards/EmitFunding";
import EquipaCard from "../../ResponsibilityCards/Equipa";
import { isCEO } from "@/Utils/permissions";

export default function CreditManagementResponsibilities({ isOpen, user }) {
    // LF-100241 — the CEO sees every area: the credit roles' own entries
    // (banks, funding wizard, team) are on the CEO's credit area too.
    const showCreditRoleCards = isCEO(user);

    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {<DashboardCard specificRoute="dashboard.credit" />}
            <ProcessManagementCard />
            {showCreditRoleCards && <BancosMutuantesCard />}
            {showCreditRoleCards && <EmitFundingCard />}
            {showCreditRoleCards && <EquipaCard />}
            <NationalRankingCard />
            {/* <ClientsCard /> */}
            <CreditSimulatorCard />
        </ResponsibilityContainer>
    );
}
