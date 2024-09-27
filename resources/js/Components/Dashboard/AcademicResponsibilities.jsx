import { PeopleIcon, AcademicHatIcon } from "@/Components/Icons";
import ResponsibilityContainer from "./ResponsibilityContainer";
import ResponsibilitiesCard from "./ResponsibilitiesCard";

export default function AcademicResponsibilities({ isOpen }) {
    const getAcademicTitle = () => (
        <>
            Candidatos<br></br>à Academia
        </>
    );

    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <ResponsibilitiesCard title="Turmas" Icon={PeopleIcon} />
            <ResponsibilitiesCard
                title={getAcademicTitle()}
                Icon={AcademicHatIcon}
            />
        </ResponsibilityContainer>
    );
}
