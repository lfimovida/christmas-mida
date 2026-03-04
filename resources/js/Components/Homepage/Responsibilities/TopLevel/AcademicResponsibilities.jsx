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

const PDEADS_ROLES = ['CEO', 'OperationsDirector'];

export default function AcademicResponsibilities({ isOpen, userRole }) {
    const showPdeads = !userRole || PDEADS_ROLES.includes(userRole);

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
            {showPdeads && <PdeadsEligibleCard />}
        </ResponsibilityContainer>
    );
}
