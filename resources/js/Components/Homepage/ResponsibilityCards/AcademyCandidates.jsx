import { AcademicHatIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function AcademyCandidatesCard({ ...props }) {
    const getAcademicTitle = () => (
        <>
            Candidatos<br></br>à Academia
        </>
    );

    return (
        <ResponsibilityCard
            title={getAcademicTitle()}
            Icon={AcademicHatIcon}
            {...props}
        />
    );
}
