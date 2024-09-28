import ResponsibilityContainer from "../ResponsibilityContainer";
import ClassesCard from "../ResponsibilityCards/ClassesCard";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";

export default function AcademicResponsibilities({ isOpen }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <ClassesCard />
            <AcademyCandidatesCard />
        </ResponsibilityContainer>
    );
}
