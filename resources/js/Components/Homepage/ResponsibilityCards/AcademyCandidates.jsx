import { AcademicHatIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function AcademyCandidatesCard({ ...props }) {
    const getTitle = () => (
        <>
            Candidatos<br></br>à Academia
        </>
    );

    return (
        <ResponsibilityCard
            title={getTitle()}
            Icon={AcademicHatIcon}
            {...props}
        />
    );
}
