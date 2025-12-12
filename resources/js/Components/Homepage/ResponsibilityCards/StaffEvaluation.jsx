import { HandPointIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function StaffEvaluationCard({ ...props }) {
    const getTitle = () => (
        <>
            Avaliação<br></br>dos Internos
        </>
    );
    return (
        <ResponsibilityCard
            Icon={HandPointIcon}
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : `${route("coming-soon")}?feature=${encodeURIComponent("Avaliação dos Internos")}`
            }
            title={getTitle()}
            {...props}
        />
    );
}
