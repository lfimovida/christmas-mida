import { RankingIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";

export default function NationalRankingCard({ ...props }) {
    // Hidden only when the server says the route refuses (the Coordenador
    // Nacional — NationalCoordinatorBlockedRoutes); open to everyone else.
    if (usePage().props?.routeAccess?.ranking === false) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={RankingIcon}
            title="Ranking Nacional"
            onClick={route("ranking.index")}
            {...props}
        />
    );
}
