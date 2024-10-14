import { BooksIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function EvaluateTraineesCard({ ...props }) {
    const getTitle = () => (
        <>
            Avaliar os<br></br>Formandos
        </>
    );
    return (
        <ResponsibilityCard
            Icon={BooksIcon}
            title={getTitle()}
            {...props}
        ></ResponsibilityCard>
    );
}
