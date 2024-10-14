import ResponsibilityContainer from "../../ResponsibilityContainer";
import ClassesCard from "../../ResponsibilityCards/Classes";
import AcademyCandidatesCard from "../../ResponsibilityCards/AcademyCandidates";

export default function AcademicResponsibilities({ isOpen }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <ClassesCard />
            <AcademyCandidatesCard />
        </ResponsibilityContainer>
    );
}
