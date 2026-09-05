import { EmailIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function MarketingConsentsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={EmailIcon}
            title="Consentimentos de Marketing"
            onClick={route("admin.marketing-consents.index")}
            {...props}
        />
    );
}
