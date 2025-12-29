import { NewsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function NewsManagementCard({ ...props }) {
    return (
        <ResponsibilityCard
            title="Gerir Notícias"
            Icon={NewsIcon}
            onClick={route("news.index")}
            {...props}
        />
    );
}








