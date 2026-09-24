import ResponsibilityContainer from "../../ResponsibilityContainer";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import ClassesCard from "../../ResponsibilityCards/Classes";
import AcademyCandidatesCard from "../../ResponsibilityCards/AcademyCandidates";
import AcademyFollowUpCard from "../../ResponsibilityCards/AcademyFollowUp";
import EvaluateTraineesCard from "../../ResponsibilityCards/EvaluateTrainees";
import DocumentsCard from "../../ResponsibilityCards/Documents";
import CalendarCard from "../../ResponsibilityCards/Calendar";
import ModulesCard from "../../ResponsibilityCards/Modules";
import PdeadsEligibleCard from "../../ResponsibilityCards/PdeadsEligible";
import TraineeQuestionsCard from "../../ResponsibilityCards/TraineeQuestions";
import { isCEO } from "@/Utils/permissions";

export default function AcademicResponsibilities({ isOpen, user }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {<DashboardCard specificRoute="academy.dashboard" />}
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} />
            <ClassesCard onClick={route("academy.classes.index")} />
            <AcademyFollowUpCard onClick={route("academy.trainees.index")} />
            <EvaluateTraineesCard onClick={route("academy.quizzes.index")} />
            <DocumentsCard onClick={route("academy.documents.index")} title="Documentos" />
            <CalendarCard onClick={route("academy.schedule.index")} />
            {<ModulesCard onClick={route("academy.modules.index")} />}
            {/* LF-100338 — o cartão segue o `role:` da rota (routeAccess.pdeadsEligible).
                A lista local que estava aqui nunca era lida: esta área não recebe
                userRole, e o cartão aparecia a todos. */}
            <PdeadsEligibleCard />
            {/* LF-100241 — the CEO sees every area, so also the page the
                Academy Director and Trainers answer trainees' questions on. */}
            {isCEO(user) && <TraineeQuestionsCard />}
        </ResponsibilityContainer>
    );
}
