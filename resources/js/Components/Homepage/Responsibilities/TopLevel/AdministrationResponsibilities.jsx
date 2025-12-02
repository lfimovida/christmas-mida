import ResponsibilityContainer from "../../ResponsibilityContainer";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import CustomerSupportCard from "../../ResponsibilityCards/CustomerSupport";
import ReviewProposalsCard from "../../ResponsibilityCards/ReviewProposals";
import ContractsCard from "../../ResponsibilityCards/Contracts";

export default function AdministrationResponsibilities({ isOpen }) {
    const getAdministrationDashboardTile = () => (
        <>
            Dashboard<br></br>Administrativa
        </>
    );
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <DashboardCard
                title={getAdministrationDashboardTile()}
                specificRoute="dashboard.analyse"
            />
            <CustomerSupportCard />
            <ReviewProposalsCard />
            <ContractsCard />
        </ResponsibilityContainer>
    );
}
