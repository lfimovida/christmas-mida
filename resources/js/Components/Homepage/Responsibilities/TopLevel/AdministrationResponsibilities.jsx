import ResponsibilityContainer from "../../ResponsibilityContainer";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import CustomerSupportCard from "../../ResponsibilityCards/CustomerSupport";
import ReviewProposalsCard from "../../ResponsibilityCards/ReviewProposals";
import ContractsCard from "../../ResponsibilityCards/Contracts";
import EmailSettingsCard from "../../ResponsibilityCards/EmailSettings";

export default function AdministrationResponsibilities({ isOpen, user }) {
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
            {user?.roles?.some(role => {
                const roleName = typeof role === 'string' ? role : role?.name;
                return roleName === 'CEO' || roleName === 'SuperAdmin';
            }) && <EmailSettingsCard />}
        </ResponsibilityContainer>
    );
}
