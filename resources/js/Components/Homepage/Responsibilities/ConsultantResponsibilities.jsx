import ResponsibilityContainer from "../ResponsibilityContainer";
import SimulateCard from "../ResponsibilityCards/Simulate";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import CreditCard from "../ResponsibilityCards/Credit";

export default function ConsultantResponsibilities() {
    return (
        <div className="flex flex-col space-y-8">
            <ResponsibilityContainer isOpen>
                <SimulateCard invertColors />
                <DashboardCard invertColors />
                <EmitProposalsCard invertColors />
                <PerformanceEvaluationCard invertColors />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen>
                <DocumentsCard invertColors />
                <CalendarCard invertColors />
                <CreditCard invertColors />
            </ResponsibilityContainer>
        </div>
    );
}
