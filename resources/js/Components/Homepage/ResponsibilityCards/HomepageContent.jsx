import ResponsibilityCard from "../ResponsibilityCard";
import { FaHome } from "react-icons/fa";

export default function HomepageContentCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={FaHome}
            title="Conteúdo da Homepage"
            onClick={route("admin.homepage-content.index")}
            {...props}
        />
    );
}

