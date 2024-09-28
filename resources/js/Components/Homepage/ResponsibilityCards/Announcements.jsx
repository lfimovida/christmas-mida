import { AnnouncementsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function AnnouncementsCard({ ...props }) {
    return (
        <ResponsibilityCard
            title="Anúncios"
            Icon={AnnouncementsIcon}
            {...props}
        />
    );
}
