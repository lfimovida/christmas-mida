import ResponsibilityCard from "../ResponsibilityCard";
import { FaEdit } from "react-icons/fa";

export default function HomepageContentCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={FaEdit}
            title="Conteúdo da Homepage"
            onClick={route("admin.homepage-content.index")}
            {...props}
        />
    );
}

