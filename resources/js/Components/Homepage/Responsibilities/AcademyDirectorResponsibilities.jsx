import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import ClassesCard from "../ResponsibilityCards/Classes";
import AcademyFollowUpCard from "../ResponsibilityCards/AcademyFollowUp";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";
import EvaluateTraineesCard from "../ResponsibilityCards/EvaluateTrainees";

export default function AcademyDirectorResponsibilities() {
    const getTrainingDocumentsTitle = () => (
        <>
            Documentos para<br></br>Formações
        </>
    );

    return (
        <div className="flex flex-col space-y-8">
            <ResponsibilityContainer isOpen>
                <DashboardCard invertColors />
                <ClassesCard invertColors />
                <AcademyFollowUpCard invertColors />
                <DocumentsCard invertColors />
                <CalendarCard invertColors />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen>
                <AcademyCandidatesCard invertColors />
                <EvaluateTraineesCard invertColors />
                <DocumentsCard
                    title={getTrainingDocumentsTitle()}
                    invertColors
                />
                <DocumentsCard title="Diplomas" invertColors />
                <DocumentsCard title="Acompanhamentos" invertColors />
            </ResponsibilityContainer>
        </div>
    );
}
