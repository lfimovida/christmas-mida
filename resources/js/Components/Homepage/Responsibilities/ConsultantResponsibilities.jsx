import ResponsibilityContainer from "../ResponsibilityContainer";
import SimulateCard from "../ResponsibilityCards/Simulate";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";

export default function ConsultantResponsibilities() {
    return (
        <ResponsibilityContainer isOpen>
            <SimulateCard invertColors />
            <DashboardCard invertColors/>
            <EmitProposalsCard invertColors/>
            <ReviewProposalsCard invertColors/>
            <DocumentsCard invertColors/>
            <CalendarCard invertColors/>
        </ResponsibilityContainer>
    );
}
