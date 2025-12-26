import HomepageLayout from "@/Layouts/HomepageLayout";
import ResponsibilityContainer from "@/Components/Homepage/ResponsibilityContainer";
import DashboardCard from "@/Components/Homepage/ResponsibilityCards/Dashboard";
import CustomerSupportCard from "@/Components/Homepage/ResponsibilityCards/CustomerSupport";
import ReviewProposalsCard from "@/Components/Homepage/ResponsibilityCards/ReviewProposals";
import ContractsCard from "@/Components/Homepage/ResponsibilityCards/Contracts";
import DelayedPaymentsCard from "@/Components/Homepage/ResponsibilityCards/DelayedPayments";
import DocumentsCard from "@/Components/Homepage/ResponsibilityCards/Documents";
import CalendarCard from "@/Components/Homepage/ResponsibilityCards/Calendar";
import DocumentsManagementCard from "@/Components/Homepage/ResponsibilityCards/DocumentsManagement";
import VouchersManagementCard from "@/Components/Homepage/ResponsibilityCards/VouchersManagement";
import { hasDocumentsManagementAccess } from "@/Utils/permissions";
import { isGodMode } from "@/Utils/featureFlags";

export default function AdministrativeCoordinatorHomepage({ auth, userRole }) {
    const getAdministrationDashboardTile = () => (
        <>
            Dashboard<br></br>Administrativa
        </>
    );

    return (
        <HomepageLayout auth={auth}>
            <section className="mt-10 py-10 flex flex-col items-center bg-white rounded-3xl">
                <span className="text-xs font-normal text-accent">
                    Não percas tempo
                </span>
                <span className="mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary">
                    Navega aqui
                </span>

                <div className="mt-10">
                    <ResponsibilityContainer isOpen>
                        {isGodMode() && <DashboardCard
                            title={getAdministrationDashboardTile()}
                            specificRoute="dashboard.analyse"
                            invertColors
                        />}
                        {isGodMode() && <CustomerSupportCard invertColors />}
                        <ReviewProposalsCard invertColors />
                        {isGodMode() && <ContractsCard invertColors />}
                        {isGodMode() && <DelayedPaymentsCard invertColors />}
                        <DocumentsCard invertColors />
                        {isGodMode() && <CalendarCard invertColors />}
                        {hasDocumentsManagementAccess(auth.user) && <DocumentsManagementCard invertColors />}
                        {hasDocumentsManagementAccess(auth.user) && <VouchersManagementCard invertColors />}
                    </ResponsibilityContainer>
                </div>
            </section>
        </HomepageLayout>
    );
}
