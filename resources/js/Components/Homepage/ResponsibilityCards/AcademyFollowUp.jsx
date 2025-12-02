import { HandPointIcon } from "@/Components/Icons";

import ResponsibilityCard from "../ResponsibilityCard";

export default function AcademyFollowUpCard({ ...props }) {
    const getTitle = () => (
        <>
            Acompanhamento<br></br>da Academia
        </>
    );

    return (
        <ResponsibilityCard
            title={getTitle()}
            Icon={HandPointIcon}
            onClick={props.onClick || `${route("coming-soon")}?feature=${encodeURIComponent("Acompanhamento da Academia")}`}
            {...props}
        />
    );
}
