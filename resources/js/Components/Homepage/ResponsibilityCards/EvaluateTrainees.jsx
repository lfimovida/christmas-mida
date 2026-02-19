import { BooksIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function EvaluateTraineesCard({ ...props }) {
    const getTitle = () => (
        <>
            Testes de<br></br>Avaliação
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
