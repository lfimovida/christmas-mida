import { CustomerSupport } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function CustomerSupportCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={CustomerSupport}
            title="Apoio ao Cliente"
            onClick={props.onClick || `${route("coming-soon")}?feature=${encodeURIComponent("Apoio ao Cliente")}`}
            {...props}
        />
    );
}
