import { RankingIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function NationalRankingCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={RankingIcon}
            title="Ranking Nacional"
            onClick={`${route("coming-soon")}?feature=${encodeURIComponent("Ranking Nacional")}`}
            {...props}
        />
    );
}
