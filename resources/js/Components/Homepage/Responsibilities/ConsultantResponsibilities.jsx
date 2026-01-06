import ResponsibilityContainer from "../ResponsibilityContainer";
import SimulateCard from "../ResponsibilityCards/Simulate";
import SimulationsCard from "../ResponsibilityCards/Simulations";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import CreditCard from "../ResponsibilityCards/Credit";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import MyPostTrainingFollowupCard from "../ResponsibilityCards/MyPostTrainingFollowup";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";
import { isGodMode } from "@/Utils/featureFlags";

export default function ConsultantResponsibilities() {
    return (
        <ResponsibilityContainer isOpen>
            {isGodMode() && <DashboardCard invertColors />}
            <SimulateCard invertColors />
            <SimulationsCard invertColors />
            <EmitProposalsCard invertColors />
            <ReviewProposalsCard invertColors />
            <ProcessManagementCard invertColors />
            <PerformanceEvaluationCard invertColors />
            <DocumentsCard invertColors />
            {isGodMode() && <CalendarCard invertColors />}
            <CreditCard invertColors />
            <MyPostTrainingFollowupCard invertColors />
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} invertColors />
        </ResponsibilityContainer>
    );
}
