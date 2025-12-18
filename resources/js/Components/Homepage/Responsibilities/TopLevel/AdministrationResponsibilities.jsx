import ResponsibilityContainer from "../../ResponsibilityContainer";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import CustomerSupportCard from "../../ResponsibilityCards/CustomerSupport";
import ReviewProposalsCard from "../../ResponsibilityCards/ReviewProposals";
import ContractsCard from "../../ResponsibilityCards/Contracts";
import EmailSettingsCard from "../../ResponsibilityCards/EmailSettings";
import GeneralSettingsCard from "../../ResponsibilityCards/GeneralSettings";

export default function AdministrationResponsibilities({ isOpen, user }) {
    const getAdministrationDashboardTile = () => (
        <>
            Dashboard<br></br>Administrativa
        </>
    );
    
    const isCEO = user?.roles?.some(role => {
        const roleName = typeof role === 'string' ? role : role?.name;
        return roleName === 'CEO' || roleName === 'SuperAdmin';
    });
    
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <DashboardCard
                title={getAdministrationDashboardTile()}
                specificRoute="dashboard.analyse"
            />
            <CustomerSupportCard />
            <ReviewProposalsCard />
            <ContractsCard />
            {isCEO && <EmailSettingsCard />}
            {isCEO && <GeneralSettingsCard />}
        </ResponsibilityContainer>
    );
}
