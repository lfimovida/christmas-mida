import { DashboardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function RealEstateAnalyticsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={DashboardIcon}
            title="Estatísticas Imobiliário"
            onClick={route("admin.real-estate.analytics")}
            {...props}
        />
    );
}

